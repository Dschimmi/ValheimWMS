<?php

declare(strict_types=1);

namespace ValheimWms\Service;

use DomainException;
use ValheimWms\Core\Database;
use ValheimWms\Model\BookingType;
use ValheimWms\Model\Chest;
use ValheimWms\Model\Item;
use ValheimWms\Repository\BookingRepository;
use ValheimWms\Repository\ChestRepository;
use ValheimWms\Repository\ItemRepository;

/**
 * Zentrale Buchungs- und Kontoführungs-Logik (Single Point of Write nach ADR-0001).
 *
 * Aktualisiert die persistierte Saldentabelle `chest_stocks` und protokolliert
 * jede Bewegung atomar im unveränderlichen Buchungsjournal (`bookings`, `booking_entries`).
 */
final class InventoryService
{
    private const MAX_QUANTITY = 1_000_000_000;

    public function __construct(
        private readonly Database $db,
        private readonly BookingRepository $bookingRepository,
        private readonly ChestRepository $chestRepository,
        private readonly ItemRepository $itemRepository
    ) {
    }

    /**
     * Liest den aktuellen Bestand eines einzelnen Items in einem Lagerplatz (O(1) über PK).
     */
    public function getCurrentStock(int $chestId, int $itemId): int
    {
        $qty = $this->db->fetchColumn(
            'SELECT `quantity`
             FROM `chest_stocks`
             WHERE `chest_id` = :chest_id AND `item_id` = :item_id',
            [
                'chest_id' => $chestId,
                'item_id'  => $itemId,
            ]
        );

        return $qty === false ? 0 : max(0, (int) $qty);
    }

    /**
     * Verbucht einen expliziten Zugang (+X) auf einen aktiven Lagerplatz.
     *
     * @throws DomainException Bei ungültigen Eingaben oder inaktiven Stammdaten.
     */
    public function bookReceipt(
        int $chestId,
        int $itemId,
        int $quantity,
        ?string $referenceNote = null
    ): int {
        $this->assertPositiveQuantity($quantity);

        /** @var int $bookingId */
        $bookingId = $this->db->transaction(function () use ($chestId, $itemId, $quantity, $referenceNote): int {
            $chest = $this->assertActiveChest($chestId);
            $item = $this->assertActiveItem($itemId);

            $currentQty = $this->lockOrInitStockRow($chest->id, $item->id);
            $newQty = $currentQty + $quantity;

            if ($newQty > self::MAX_QUANTITY) {
                throw new DomainException(
                    sprintf(
                        'Der maximale Lagerbestand (%s Stk.) für "%s" in "%s" würde überschritten.',
                        number_format(self::MAX_QUANTITY, 0, ',', '.'),
                        $item->name,
                        $chest->name
                    )
                );
            }

            $this->updateStockQuantity($chest->id, $item->id, $newQty, false);

            $bookingId = $this->bookingRepository->insertBookingHeader(BookingType::ZUGANG, $referenceNote);
            $this->bookingRepository->insertBookingEntry($bookingId, $chest->id, $item->id, $quantity);

            return $bookingId;
        });

        return $bookingId;
    }

    /**
     * Verbucht einen expliziten Abgang (-X) von einem aktiven Lagerplatz mit Bestandsprüfung.
     *
     * @throws DomainException Bei Unterdeckung, ungültiger Menge oder inaktiven Stammdaten.
     */
    public function bookIssue(
        int $chestId,
        int $itemId,
        int $quantity,
        ?string $referenceNote = null
    ): int {
        $this->assertPositiveQuantity($quantity);

        /** @var int $bookingId */
        $bookingId = $this->db->transaction(function () use ($chestId, $itemId, $quantity, $referenceNote): int {
            $chest = $this->assertActiveChest($chestId);
            $item = $this->assertActiveItem($itemId);

            $currentQty = $this->lockOrInitStockRow($chest->id, $item->id);
            if ($currentQty < $quantity) {
                throw new DomainException(
                    sprintf(
                        'Nicht genügend Bestand für "%s" in Lagerplatz "%s" (verfügbar: %s Stk., angefordert: %s Stk.).',
                        $item->name,
                        $chest->name,
                        number_format($currentQty, 0, ',', '.'),
                        number_format($quantity, 0, ',', '.')
                    )
                );
            }

            $this->updateStockQuantity($chest->id, $item->id, $currentQty - $quantity, false);

            $bookingId = $this->bookingRepository->insertBookingHeader(BookingType::ABGANG, $referenceNote);
            $this->bookingRepository->insertBookingEntry($bookingId, $chest->id, $item->id, -$quantity);

            return $bookingId;
        });

        return $bookingId;
    }

    /**
     * Verbucht eine atomare Umbuchung (-X von Quelle, +X auf Ziel) unter einer gemeinsamen Belegnummer.
     *
     * @throws DomainException Bei identischem Quell-/Ziellagerplatz, Unterdeckung oder inaktiven Stammdaten.
     */
    public function bookTransfer(
        int $fromChestId,
        int $toChestId,
        int $itemId,
        int $quantity,
        ?string $referenceNote = null
    ): int {
        $this->assertPositiveQuantity($quantity);

        if ($fromChestId === $toChestId) {
            throw new DomainException('Quell- und Ziellagerplatz dürfen für eine Umbuchung nicht identisch sein.');
        }

        /** @var int $bookingId */
        $bookingId = $this->db->transaction(
            function () use ($fromChestId, $toChestId, $itemId, $quantity, $referenceNote): int {
                $fromChest = $this->assertActiveChest($fromChestId);
                $toChest = $this->assertActiveChest($toChestId);
                $item = $this->assertActiveItem($itemId);

                // Deadlock-freie Lock-Reihenfolge (immer aufsteigend nach chest_id)
                $chestIdsInOrder = [$fromChest->id, $toChest->id];
                sort($chestIdsInOrder, SORT_NUMERIC);

                $lockedStocks = [];
                foreach ($chestIdsInOrder as $lockChestId) {
                    $lockedStocks[$lockChestId] = $this->lockOrInitStockRow($lockChestId, $item->id);
                }

                $fromQty = $lockedStocks[$fromChest->id];
                $toQty = $lockedStocks[$toChest->id];

                if ($fromQty < $quantity) {
                    throw new DomainException(
                        sprintf(
                            'Nicht genügend Bestand für "%s" im Quell-Lagerplatz "%s" (verfügbar: %s Stk., angefordert: %s Stk.).',
                            $item->name,
                            $fromChest->name,
                            number_format($fromQty, 0, ',', '.'),
                            number_format($quantity, 0, ',', '.')
                        )
                    );
                }

                if (($toQty + $quantity) > self::MAX_QUANTITY) {
                    throw new DomainException(
                        sprintf(
                            'Der maximale Lagerbestand (%s Stk.) im Ziel-Lagerplatz "%s" würde überschritten.',
                            number_format(self::MAX_QUANTITY, 0, ',', '.'),
                            $toChest->name
                        )
                    );
                }

                $this->updateStockQuantity($fromChest->id, $item->id, $fromQty - $quantity, false);
                $this->updateStockQuantity($toChest->id, $item->id, $toQty + $quantity, false);

                $bookingId = $this->bookingRepository->insertBookingHeader(BookingType::UMBUCHUNG, $referenceNote);
                $this->bookingRepository->insertBookingEntry($bookingId, $fromChest->id, $item->id, -$quantity);
                $this->bookingRepository->insertBookingEntry($bookingId, $toChest->id, $item->id, $quantity);

                return $bookingId;
            }
        );

        return $bookingId;
    }

    /**
     * Verbucht eine Kisten-Inventur (Soll-Ist-Abgleich) atomar in einem gemeinsamen Beleg.
     *
     * Schreibt für jede gezählte Position das berechnete Delta inklusive `expected_qty` und
     * `counted_qty` (auch bei Delta 0 als Zählbestätigung) und aktualisiert `last_inventory_at`.
     *
     * @param array<int, int> $countedByItemId Zuordnung `item_id => gezaehlter_ist_bestand (>= 0)`
     * @return array{
     *     bookingId: int,
     *     chestName: string,
     *     positionsCount: int,
     *     changedCount: int,
     *     netDelta: int
     * }
     *
     * @throws DomainException Bei leerer Positionsliste, negativen Ist-Mengen oder inaktiven Stammdaten.
     */
    public function bookInventory(
        int $chestId,
        array $countedByItemId,
        ?string $referenceNote = null
    ): array {
        if ($countedByItemId === []) {
            throw new DomainException('Es wurden keine Inventurpositionen zum Verbuchen angegeben.');
        }

        // Eingaben validieren und Deadlock-sicher nach item_id aufsteigend sortieren
        $normalized = [];
        foreach ($countedByItemId as $itemId => $countedQty) {
            if ($itemId <= 0) {
                throw new DomainException('Ungültige Item-ID in der Inventurliste.');
            }
            if ($countedQty < 0 || $countedQty > self::MAX_QUANTITY) {
                throw new DomainException(
                    sprintf(
                        'Gezählter Ist-Bestand muss zwischen 0 und %s liegen.',
                        number_format(self::MAX_QUANTITY, 0, ',', '.')
                    )
                );
            }
            $normalized[$itemId] = $countedQty;
        }
        ksort($normalized, SORT_NUMERIC);

        /** @var array{
         *     bookingId: int,
         *     chestName: string,
         *     positionsCount: int,
         *     changedCount: int,
         *     netDelta: int
         * } $summary
         */
        $summary = $this->db->transaction(function () use ($chestId, $normalized, $referenceNote): array {
            $chest = $this->assertActiveChest($chestId);

            // Alle referenzierten Items vorab auf Existenz & Aktiv-Status prüfen
            foreach (array_keys($normalized) as $itemId) {
                $this->assertActiveItem($itemId);
            }

            $bookingId = $this->bookingRepository->insertBookingHeader(BookingType::INVENTUR, $referenceNote);

            $positionsCount = 0;
            $changedCount = 0;
            $netDelta = 0;

            foreach ($normalized as $itemId => $countedQty) {
                $expectedQty = $this->lockOrInitStockRow($chest->id, $itemId);
                $delta = $countedQty - $expectedQty;

                $this->updateStockQuantity($chest->id, $itemId, $countedQty, true);
                $this->bookingRepository->insertBookingEntry(
                    bookingId: $bookingId,
                    chestId: $chest->id,
                    itemId: $itemId,
                    quantityDelta: $delta,
                    expectedQty: $expectedQty,
                    countedQty: $countedQty
                );

                $positionsCount++;
                if ($delta !== 0) {
                    $changedCount++;
                }
                $netDelta += $delta;
            }

            return [
                'bookingId'      => $bookingId,
                'chestName'      => $chest->name,
                'positionsCount' => $positionsCount,
                'changedCount'   => $changedCount,
                'netDelta'       => $netDelta,
            ];
        });

        return $summary;
    }

    /**
     * Stellt atomar sicher, dass die Zeile `(chest_id, item_id)` existiert, sperrt sie per `FOR UPDATE`
     * und liefert den aktuellen Buchbestand.
     */
    private function lockOrInitStockRow(int $chestId, int $itemId): int
    {
        $this->db->execute(
            'INSERT IGNORE INTO `chest_stocks` (`chest_id`, `item_id`, `quantity`)
             VALUES (:chest_id, :item_id, 0)',
            [
                'chest_id' => $chestId,
                'item_id'  => $itemId,
            ]
        );

        $qty = $this->db->fetchColumn(
            'SELECT `quantity`
             FROM `chest_stocks`
             WHERE `chest_id` = :chest_id AND `item_id` = :item_id
             FOR UPDATE',
            [
                'chest_id' => $chestId,
                'item_id'  => $itemId,
            ]
        );

        return $qty === false ? 0 : max(0, (int) $qty);
    }

    /**
     * Aktualisiert den gesperrten Bestand in `chest_stocks` (optional inkl. `last_inventory_at = NOW()`).
     */
    private function updateStockQuantity(
        int $chestId,
        int $itemId,
        int $newQuantity,
        bool $markInventoryTimestamp
    ): void {
        $sql = $markInventoryTimestamp
            ? 'UPDATE `chest_stocks`
               SET `quantity` = :quantity, `last_inventory_at` = NOW()
               WHERE `chest_id` = :chest_id AND `item_id` = :item_id'
            : 'UPDATE `chest_stocks`
               SET `quantity` = :quantity
               WHERE `chest_id` = :chest_id AND `item_id` = :item_id';

        $this->db->execute($sql, [
            'chest_id' => $chestId,
            'item_id'  => $itemId,
            'quantity' => max(0, $newQuantity),
        ]);
    }

    private function assertPositiveQuantity(int $quantity): void
    {
        if ($quantity <= 0) {
            throw new DomainException('Die Buchungsmenge muss eine ganze Zahl größer als 0 sein.');
        }

        if ($quantity > self::MAX_QUANTITY) {
            throw new DomainException(
                sprintf('Die Buchungsmenge darf maximal %s betragen.', number_format(self::MAX_QUANTITY, 0, ',', '.'))
            );
        }
    }

    private function assertActiveChest(int $chestId): Chest
    {
        if ($chestId <= 0) {
            throw new DomainException('Bitte wähle einen gültigen Lagerplatz aus.');
        }

        $chest = $this->chestRepository->findById($chestId);
        if ($chest === null) {
            throw new DomainException('Der ausgewählte Lagerplatz existiert nicht.');
        }

        if (!$chest->isActive) {
            throw new DomainException(
                sprintf('Der Lagerplatz "%s" ist deaktiviert und kann nicht bebucht werden.', $chest->name)
            );
        }

        return $chest;
    }

    private function assertActiveItem(int $itemId): Item
    {
        if ($itemId <= 0) {
            throw new DomainException('Bitte wähle ein gültiges Item aus.');
        }

        $item = $this->itemRepository->findById($itemId, false);
        if ($item === null) {
            throw new DomainException('Das ausgewählte Item existiert nicht.');
        }

        if (!$item->isActive) {
            throw new DomainException(
                sprintf('Das Item "%s" ist deaktiviert und kann nicht bebucht werden.', $item->name)
            );
        }

        return $item;
    }
}