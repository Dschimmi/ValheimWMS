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
     * Verbucht eine atomare Umbuchung (Quelle -> Ziel) und gleicht optional in derselben
     * Transaktion den gezählten Ist-Bestand der Zielkiste nach Umbuchung per `INVENTUR`-Beleg ab.
     *
     * @return array{
     *     transferBookingId: int,
     *     inventoryBookingId: ?int,
     *     fromChestName: string,
     *     toChestName: string,
     *     itemName: string,
     *     transferredQty: int,
     *     expectedTargetAfter: int,
     *     finalTargetQty: int,
     *     targetDelta: int
     * }
     *
     * @throws DomainException Bei identischen Kisten, Unterdeckung, ungültigen Mengen oder inaktiven Stammdaten.
     */
    public function bookTransferWithTargetCount(
        int $fromChestId,
        int $toChestId,
        int $itemId,
        int $transferQty,
        ?int $targetFinalQty = null,
        ?string $referenceNote = null
    ): array {
        $this->assertPositiveQuantity($transferQty);

        if ($fromChestId === $toChestId) {
            throw new DomainException('Quell- und Ziellagerplatz dürfen für eine Umbuchung nicht identisch sein.');
        }

        if ($targetFinalQty !== null && ($targetFinalQty < 0 || $targetFinalQty > self::MAX_QUANTITY)) {
            throw new DomainException(
                sprintf(
                    'Der Zielbestand nach Umbuchung muss zwischen 0 und %s liegen.',
                    number_format(self::MAX_QUANTITY, 0, ',', '.')
                )
            );
        }

        /** @var array{
         *     transferBookingId: int,
         *     inventoryBookingId: ?int,
         *     fromChestName: string,
         *     toChestName: string,
         *     itemName: string,
         *     transferredQty: int,
         *     expectedTargetAfter: int,
         *     finalTargetQty: int,
         *     targetDelta: int
         * } $result
         */
        $result = $this->db->transaction(
            function () use ($fromChestId, $toChestId, $itemId, $transferQty, $targetFinalQty, $referenceNote): array {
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

                if ($fromQty < $transferQty) {
                    throw new DomainException(
                        sprintf(
                            'Nicht genügend Bestand für "%s" im Quell-Lagerplatz "%s" (verfügbar: %s Stk., angefordert: %s Stk.).',
                            $item->name,
                            $fromChest->name,
                            number_format($fromQty, 0, ',', '.'),
                            number_format($transferQty, 0, ',', '.')
                        )
                    );
                }

                $expectedTargetAfter = $toQty + $transferQty;
                if ($expectedTargetAfter > self::MAX_QUANTITY) {
                    throw new DomainException(
                        sprintf(
                            'Der maximale Lagerbestand (%s Stk.) im Ziel-Lagerplatz "%s" würde überschritten.',
                            number_format(self::MAX_QUANTITY, 0, ',', '.'),
                            $toChest->name
                        )
                    );
                }

                $finalTargetQty = $targetFinalQty ?? $expectedTargetAfter;
                $targetDelta = $finalTargetQty - $expectedTargetAfter;

                // Saldentabelle aktualisieren (Zielkiste erhält Inventur-Zeitstempel bei physischer Prüfung)
                $this->updateStockQuantity($fromChest->id, $item->id, $fromQty - $transferQty, false);
                $this->updateStockQuantity($toChest->id, $item->id, $finalTargetQty, $targetFinalQty !== null);

                // 1. Regulärer Umbuchungsbeleg
                $transferBookingId = $this->bookingRepository->insertBookingHeader(
                    BookingType::UMBUCHUNG,
                    $referenceNote
                );
                $this->bookingRepository->insertBookingEntry($transferBookingId, $fromChest->id, $item->id, -$transferQty);
                $this->bookingRepository->insertBookingEntry($transferBookingId, $toChest->id, $item->id, $transferQty);

                // 2. Optionale Zielkisten-Inventurkorrektur (nur wenn Ist vom erwarteten Soll danach abweicht)
                $inventoryBookingId = null;
                if ($targetDelta !== 0) {
                    $corrNote = sprintf(
                        'Zielkisten-Korrektur beim Einlagern (Beleg #%d)',
                        $transferBookingId
                    );
                    $inventoryBookingId = $this->bookingRepository->insertBookingHeader(
                        BookingType::INVENTUR,
                        $corrNote
                    );
                    $this->bookingRepository->insertBookingEntry(
                        bookingId: $inventoryBookingId,
                        chestId: $toChest->id,
                        itemId: $item->id,
                        quantityDelta: $targetDelta,
                        expectedQty: $expectedTargetAfter,
                        countedQty: $finalTargetQty
                    );
                }

                return [
                    'transferBookingId'   => $transferBookingId,
                    'inventoryBookingId'  => $inventoryBookingId,
                    'fromChestName'       => $fromChest->name,
                    'toChestName'         => $toChest->name,
                    'itemName'            => $item->name,
                    'transferredQty'      => $transferQty,
                    'expectedTargetAfter' => $expectedTargetAfter,
                    'finalTargetQty'      => $finalTargetQty,
                    'targetDelta'         => $targetDelta,
                ];
            }
        );

        return $result;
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
     * Verbucht den Zutatenverbrauch einer Herstellung atomar als einen gemeinsamen `CRAFTING`-Beleg (ADR-0003).
     *
     * Sperrt alle betroffenen `(chest_id, item_id)`-Zeilen in deterministisch aufsteigender Reihenfolge
     * per `SELECT ... FOR UPDATE` und prüft alle Kistenbestände vollständig vor dem ersten Schreibzugriff.
     *
     * @param list<array{chestId: int, itemId: int, quantity: int}> $deductions
     *
     * @throws DomainException Bei leerer Entnahmeliste, Unterdeckung oder inaktiven Stammdaten.
     */
    public function bookCraftingConsumption(array $deductions, ?string $referenceNote = null): int
    {
        if ($deductions === []) {
            throw new DomainException('Es wurden keine Zutaten-Entnahmen zum Verbuchen angegeben.');
        }

        // Identische (chestId, itemId)-Paare zusammenführen und Mengen validieren
        /** @var array<string, array{chestId: int, itemId: int, quantity: int}> $merged */
        $merged = [];
        foreach ($deductions as $line) {
            $chestId = $line['chestId'];
            $itemId = $line['itemId'];
            $quantity = $line['quantity'];

            if ($chestId <= 0 || $itemId <= 0) {
                throw new DomainException('Ungültige Lagerplatz- oder Item-ID in der Crafting-Entnahme.');
            }

            $this->assertPositiveQuantity($quantity);

            $key = $chestId . ':' . $itemId;
            if (!isset($merged[$key])) {
                $merged[$key] = [
                    'chestId'  => $chestId,
                    'itemId'   => $itemId,
                    'quantity' => $quantity,
                ];
            } else {
                $sum = $merged[$key]['quantity'] + $quantity;
                $this->assertPositiveQuantity($sum);
                $merged[$key]['quantity'] = $sum;
            }
        }

        // Deadlock-sichere Lock-Reihenfolge: aufsteigend nach (chestId, itemId)
        $normalized = array_values($merged);
        usort(
            $normalized,
            static fn (array $a, array $b): int =>
                ($a['chestId'] <=> $b['chestId']) ?: ($a['itemId'] <=> $b['itemId'])
        );

        /** @var int $bookingId */
        $bookingId = $this->db->transaction(function () use ($normalized, $referenceNote): int {
            /** @var array<int, Chest> $chestsById */
            $chestsById = [];
            /** @var array<int, Item> $itemsById */
            $itemsById = [];

            foreach ($normalized as $line) {
                if (!isset($chestsById[$line['chestId']])) {
                    $chestsById[$line['chestId']] = $this->assertActiveChest($line['chestId']);
                }
                if (!isset($itemsById[$line['itemId']])) {
                    $itemsById[$line['itemId']] = $this->assertActiveItem($line['itemId']);
                }
            }

            // Alle Zeilen sperren und Bestände vollständig prüfen, bevor geschrieben wird
            /** @var list<array{chestId: int, itemId: int, quantity: int, newQty: int}> $plannedUpdates */
            $plannedUpdates = [];
            foreach ($normalized as $line) {
                $chest = $chestsById[$line['chestId']];
                $item = $itemsById[$line['itemId']];
                $currentQty = $this->lockOrInitStockRow($chest->id, $item->id);

                if ($currentQty < $line['quantity']) {
                    throw new DomainException(
                        sprintf(
                            'Nicht genügend Bestand für "%s" in Lagerplatz "%s" (verfügbar: %s Stk., angefordert: %s Stk.).',
                            $item->name,
                            $chest->name,
                            number_format($currentQty, 0, ',', '.'),
                            number_format($line['quantity'], 0, ',', '.')
                        )
                    );
                }

                $plannedUpdates[] = [
                    'chestId'  => $chest->id,
                    'itemId'   => $item->id,
                    'quantity' => $line['quantity'],
                    'newQty'   => $currentQty - $line['quantity'],
                ];
            }

            $bookingId = $this->bookingRepository->insertBookingHeader(BookingType::CRAFTING, $referenceNote);

            foreach ($plannedUpdates as $update) {
                $this->updateStockQuantity($update['chestId'], $update['itemId'], $update['newQty'], false);
                $this->bookingRepository->insertBookingEntry(
                    bookingId: $bookingId,
                    chestId: $update['chestId'],
                    itemId: $update['itemId'],
                    quantityDelta: -$update['quantity']
                );
            }

            return $bookingId;
        });

        return $bookingId;
    }

    /**
     * Korrigiert einen Erfassungsfehler direkt in einer Kiste (z. B. in der Einlagerungsliste, ADR-0006):
     * - Gleiches Item (`oldItemId === newItemId`): setzt den Bestand per `INVENTUR` auf `newQuantity` (inkl. `0`).
     * - Item-Wechsel (`oldItemId !== newItemId`): setzt `oldItemId` atomar auf `0` und addiert `newQuantity`
     *   auf den aktuellen Bestand von `newItemId` in derselben Kiste (1 gemeinsamer `INVENTUR`-Beleg).
     *
     * @return array{
     *     bookingId: int,
     *     chestName: string,
     *     oldItemName: string,
     *     newItemName: string,
     *     replaced: bool,
     *     finalNewQty: int
     * }
     *
     * @throws DomainException Bei negativen Mengen, Overflow oder inaktiven Stammdaten.
     */
    public function replaceOrAdjustRapidItem(
        int $chestId,
        int $oldItemId,
        int $newItemId,
        int $newQuantity,
        ?string $referenceNote = null
    ): array {
        if ($newQuantity < 0 || $newQuantity > self::MAX_QUANTITY) {
            throw new DomainException(
                sprintf(
                    'Die korrigierte Menge muss zwischen 0 und %s liegen.',
                    number_format(self::MAX_QUANTITY, 0, ',', '.')
                )
            );
        }

        /** @var array{
         *     bookingId: int,
         *     chestName: string,
         *     oldItemName: string,
         *     newItemName: string,
         *     replaced: bool,
         *     finalNewQty: int
         * } $summary
         */
        $summary = $this->db->transaction(
            function () use ($chestId, $oldItemId, $newItemId, $newQuantity, $referenceNote): array {
                $chest = $this->assertActiveChest($chestId);
                $oldItem = $this->assertActiveItem($oldItemId);
                $isReplacement = $oldItemId !== $newItemId;
                $newItem = $isReplacement ? $this->assertActiveItem($newItemId) : $oldItem;

                if (!$isReplacement) {
                    $expectedQty = $this->lockOrInitStockRow($chest->id, $oldItem->id);
                    $delta = $newQuantity - $expectedQty;

                    $this->updateStockQuantity($chest->id, $oldItem->id, $newQuantity, true);

                    $note = ($referenceNote !== null && trim($referenceNote) !== '')
                        ? trim($referenceNote)
                        : ($newQuantity === 0
                            ? sprintf('Erfassungsfehler entfernt: „%s“ auf 0', $oldItem->name)
                            : sprintf('Erfassungsmenge korrigiert: „%s“', $oldItem->name));

                    $bookingId = $this->bookingRepository->insertBookingHeader(
                        BookingType::INVENTUR,
                        mb_substr($note, 0, 255, 'UTF-8')
                    );
                    $this->bookingRepository->insertBookingEntry(
                        bookingId: $bookingId,
                        chestId: $chest->id,
                        itemId: $oldItem->id,
                        quantityDelta: $delta,
                        expectedQty: $expectedQty,
                        countedQty: $newQuantity
                    );

                    return [
                        'bookingId'   => $bookingId,
                        'chestName'   => $chest->name,
                        'oldItemName' => $oldItem->name,
                        'newItemName' => $oldItem->name,
                        'replaced'    => false,
                        'finalNewQty' => $newQuantity,
                    ];
                }

                // Deadlock-sichere Lock-Reihenfolge: aufsteigend nach item_id
                $lockItemIds = [$oldItem->id, $newItem->id];
                sort($lockItemIds, SORT_NUMERIC);

                $lockedQty = [];
                foreach ($lockItemIds as $lockItemId) {
                    $lockedQty[$lockItemId] = $this->lockOrInitStockRow($chest->id, $lockItemId);
                }

                $oldExpected = $lockedQty[$oldItem->id];
                $newExpected = $lockedQty[$newItem->id];
                $targetNewQty = $newExpected + $newQuantity;

                if ($targetNewQty > self::MAX_QUANTITY) {
                    throw new DomainException(
                        sprintf(
                            'Der maximale Lagerbestand (%s Stk.) für „%s“ in „%s“ würde überschritten.',
                            number_format(self::MAX_QUANTITY, 0, ',', '.'),
                            $newItem->name,
                            $chest->name
                        )
                    );
                }

                $this->updateStockQuantity($chest->id, $oldItem->id, 0, true);
                $this->updateStockQuantity($chest->id, $newItem->id, $targetNewQty, true);

                $note = ($referenceNote !== null && trim($referenceNote) !== '')
                    ? trim($referenceNote)
                    : sprintf('Erfassungsfehler korrigiert: „%s“ → „%s“', $oldItem->name, $newItem->name);

                $bookingId = $this->bookingRepository->insertBookingHeader(
                    BookingType::INVENTUR,
                    mb_substr($note, 0, 255, 'UTF-8')
                );

                $this->bookingRepository->insertBookingEntry(
                    bookingId: $bookingId,
                    chestId: $chest->id,
                    itemId: $oldItem->id,
                    quantityDelta: -$oldExpected,
                    expectedQty: $oldExpected,
                    countedQty: 0
                );

                if ($newQuantity > 0 || $newExpected === 0) {
                    $this->bookingRepository->insertBookingEntry(
                        bookingId: $bookingId,
                        chestId: $chest->id,
                        itemId: $newItem->id,
                        quantityDelta: $targetNewQty - $newExpected,
                        expectedQty: $newExpected,
                        countedQty: $targetNewQty
                    );
                }

                return [
                    'bookingId'   => $bookingId,
                    'chestName'   => $chest->name,
                    'oldItemName' => $oldItem->name,
                    'newItemName' => $newItem->name,
                    'replaced'    => true,
                    'finalNewQty' => $targetNewQty,
                ];
            }
        );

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