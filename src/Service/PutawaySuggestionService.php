<?php

declare(strict_types=1);

namespace ValheimWms\Service;

use ValheimWms\Core\Database;
use ValheimWms\Model\Chest;
use ValheimWms\Repository\ChestRepository;

/**
 * Ermittelt N+1-frei Einlagerungsvorschläge (Put-Away) für erfasste Items einer Quellkiste.
 *
 * Priorität 1: Andere aktive Lagerplätze, in denen dasselbe Item bereits liegt
 *              (Plätze mit freien Slots zuerst, danach größter Bestand).
 * Priorität 2: Falls das Item noch nirgendwo anders liegt – andere aktive Lagerplätze
 *              mit Items derselben Kategorie und freien Slots.
 */
final class PutawaySuggestionService
{
    private const MAX_SUGGESTIONS_PER_ITEM = 3;

    public function __construct(
        private readonly Database $db,
        private readonly ChestRepository $chestRepository
    ) {
    }

    /**
     * Berechnet Einlagerungsvorschläge für alle übergebenen Items einer Quellkiste.
     *
     * @param int $sourceChestId Quell-Lagerplatz (wird aus Zielvorschlägen ausgeschlossen)
     * @param list<array{
     *     itemId: int,
     *     itemName: string,
     *     itemCategory: string,
     *     categoryLabel: string,
     *     stackSize: int,
     *     quantity: int
     * }> $sourceItems
     * @return array<int, list<array{
     *     chestId: int,
     *     chestName: string,
     *     chestLocation: ?string,
     *     matchType: 'same_item'|'same_category',
     *     targetCurrentQty: int,
     *     defaultTransferQty: int,
     *     defaultTargetAfter: int,
     *     usedSlots: int,
     *     slotCapacity: int,
     *     freeSlots: int
     * }>> Zuordnung `itemId => Liste der Zielvorschläge`
     */
    public function suggestForChest(int $sourceChestId, array $sourceItems): array
    {
        if ($sourceItems === []) {
            return [];
        }

        // 1. Alle anderen aktiven Lagerplätze inkl. Slot-Belegung einmalig laden
        /** @var array<int, Chest> $targetChests */
        $targetChests = [];
        foreach ($this->chestRepository->findAll(false) as $chest) {
            if ($chest->id !== $sourceChestId) {
                $targetChests[$chest->id] = $chest;
            }
        }

        if ($targetChests === []) {
            $empty = [];
            foreach ($sourceItems as $item) {
                $empty[$item['itemId']] = [];
            }
            return $empty;
        }

        // 2. Alle positiven Bestände in anderen aktiven Kisten in 1 Query laden
        $stockRows = $this->db->fetchAll(
            'SELECT `chest_id`, `item_id`, `item_category`, `stock_qty`
             FROM `v_chest_stock`
             WHERE `chest_is_active` = 1
               AND `chest_id` <> :source_chest_id',
            ['source_chest_id' => $sourceChestId]
        );

        /** @var array<int, array<int, int>> $sameItemByChest `itemId => [chestId => stockQty]` */
        $sameItemByChest = [];
        /** @var array<string, array<int, int>> $categoryChestCounts `category => [chestId => itemPositionsInCategory]` */
        $categoryChestCounts = [];

        foreach ($stockRows as $row) {
            $chestId = (int) $row['chest_id'];
            if (!isset($targetChests[$chestId])) {
                continue;
            }

            $itemId = (int) $row['item_id'];
            $category = (string) $row['item_category'];
            $qty = max(0, (int) $row['stock_qty']);
            if ($qty <= 0) {
                continue;
            }

            $sameItemByChest[$itemId][$chestId] = $qty;
            $categoryChestCounts[$category][$chestId] = ($categoryChestCounts[$category][$chestId] ?? 0) + 1;
        }

        $suggestionsByItem = [];

        foreach ($sourceItems as $sourceItem) {
            $itemId = $sourceItem['itemId'];
            $category = $sourceItem['itemCategory'];
            $sourceQty = max(1, $sourceItem['quantity']);

            $candidates = [];

            // Priorität 1: Andere aktive Kisten, die genau dieses Item bereits enthalten
            if (isset($sameItemByChest[$itemId])) {
                foreach ($sameItemByChest[$itemId] as $chestId => $currentTargetQty) {
                    $chest = $targetChests[$chestId];
                    $freeSlots = max(0, $chest->slotCapacity - $chest->usedSlots);

                    $candidates[] = [
                        'chestId'            => $chest->id,
                        'chestName'          => $chest->name,
                        'chestLocation'      => $chest->location,
                        'matchType'          => 'same_item',
                        'targetCurrentQty'   => $currentTargetQty,
                        'defaultTransferQty' => $sourceQty,
                        'defaultTargetAfter' => $currentTargetQty + $sourceQty,
                        'usedSlots'          => $chest->usedSlots,
                        'slotCapacity'       => $chest->slotCapacity,
                        'freeSlots'          => $freeSlots,
                        '_sortPrimary'       => $freeSlots > 0 ? 0 : 1,
                        '_sortSecondary'     => -$currentTargetQty,
                    ];
                }

                usort(
                    $candidates,
                    static fn (array $a, array $b): int =>
                        ($a['_sortPrimary'] <=> $b['_sortPrimary'])
                        ?: ($a['_sortSecondary'] <=> $b['_sortSecondary'])
                        ?: strnatcasecmp($a['chestName'], $b['chestName'])
                );
            }

            // Priorität 2: Falls nirgendwo anders vorhanden -> Kisten derselben Kategorie mit freien Slots
            if ($candidates === [] && isset($categoryChestCounts[$category])) {
                foreach ($categoryChestCounts[$category] as $chestId => $catItemCount) {
                    $chest = $targetChests[$chestId];
                    $freeSlots = max(0, $chest->slotCapacity - $chest->usedSlots);
                    if ($freeSlots <= 0) {
                        continue;
                    }

                    $candidates[] = [
                        'chestId'            => $chest->id,
                        'chestName'          => $chest->name,
                        'chestLocation'      => $chest->location,
                        'matchType'          => 'same_category',
                        'targetCurrentQty'   => 0,
                        'defaultTransferQty' => $sourceQty,
                        'defaultTargetAfter' => $sourceQty,
                        'usedSlots'          => $chest->usedSlots,
                        'slotCapacity'       => $chest->slotCapacity,
                        'freeSlots'          => $freeSlots,
                        '_sortPrimary'       => -$catItemCount,
                        '_sortSecondary'     => -$freeSlots,
                    ];
                }

                usort(
                    $candidates,
                    static fn (array $a, array $b): int =>
                        ($a['_sortPrimary'] <=> $b['_sortPrimary'])
                        ?: ($a['_sortSecondary'] <=> $b['_sortSecondary'])
                        ?: strnatcasecmp($a['chestName'], $b['chestName'])
                );
            }

            // Interne Sortierschlüssel entfernen und auf Top N begrenzen
            $cleanList = [];
            foreach (array_slice($candidates, 0, self::MAX_SUGGESTIONS_PER_ITEM) as $entry) {
                unset($entry['_sortPrimary'], $entry['_sortSecondary']);
                $cleanList[] = $entry;
            }

            $suggestionsByItem[$itemId] = $cleanList;
        }

        return $suggestionsByItem;
    }
}