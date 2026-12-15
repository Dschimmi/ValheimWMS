<?php

declare(strict_types=1);

namespace ValheimWms\Service;

use ValheimWms\Core\Database;
use ValheimWms\Model\Chest;
use ValheimWms\Model\StorageType\ReserveStorageType;
use ValheimWms\Model\StorageType\StandardStorageType;
use ValheimWms\Repository\ChestRepository;

/**
 * Berechnet kapazitäts-, Stack-, Limit- und Policy-bewusste Einlagerungsvorschläge (ADR-0006 & ADR-0007).
 *
 * Kaskade:
 *  1. Standardlager (`isPreferredPutawayTarget()`, 0) bis `max_stock(0)`
 *  2. Nachschublager (`isReserveTarget()`, 4) bis `max_stock(4)` (wenn Limit gesetzt oder Item dort vorhanden)
 *  3. Vernichter (`isDisposalTarget()`, 1) für verbleibenden Überschuss
 *
 * Hinweis: `max_stock` begrenzt ausschließlich den automatischen Vorschlag (`defaultTransferQty`);
 * manuelle Umbuchungen (inkl. alternativer Zielkisten) bleiben bis `maxFitQty` frei möglich.
 */
final class PutawaySuggestionService
{
    private const MAX_REGULAR_SUGGESTIONS = 5;
    private const MAX_RESERVE_SUGGESTIONS = 3;
    private const MAX_DISPOSAL_SUGGESTIONS = 2;

    public function __construct(
        private readonly Database $db,
        private readonly ChestRepository $chestRepository
    ) {
    }

    /**
     * Berechnet den vollständigen Einlagerungsplan für alle übergebenen Items einer Quellkiste.
     *
     * @param int $sourceChestId Quell-Lagerplatz (wird aus Zielvorschlägen & Bestandsbasis ausgeschlossen)
     * @param list<array{
     *     itemId: int,
     *     itemName: string,
     *     itemCategory: string,
     *     categoryLabel: string,
     *     stackSize: int,
     *     quantity: int
     * }> $sourceItems
     * @return array<int, array{
     *     maxStock: ?int,
     *     regularStockBefore: int,
     *     reserveMaxStock: ?int,
     *     reserveStockBefore: int,
     *     regularToPlace: int,
     *     reserveToPlace: int,
     *     disposalToPlace: int,
     *     unplacedRegularQty: int,
     *     unplacedReserveQty: int,
     *     unplacedDisposalQty: int,
     *     suggestions: list<array{
     *         chestId: int,
     *         chestName: string,
     *         chestLocation: ?string,
     *         storageTypeLabel: string,
     *         storageTypeBadge: string,
     *         matchType: 'same_item'|'same_group'|'same_category'|'empty_chest'|'reserve'|'disposal',
     *         targetCurrentQty: int,
     *         maxFitQty: int,
     *         defaultTransferQty: int,
     *         defaultTargetAfter: int,
     *         usedSlots: int,
     *         slotCapacity: int,
     *         freeSlots: int
     *     }>
     * }>
     */
    public function suggestForChest(int $sourceChestId, array $sourceItems): array
    {
        if ($sourceItems === []) {
            return [];
        }

        // 1. Alle anderen aktiven Lagerplätze einmalig laden & nach Policy gruppieren
        /** @var array<int, Chest> $otherChests */
        $otherChests = [];
        /** @var list<Chest> $preferredChests */
        $preferredChests = [];
        /** @var list<Chest> $reserveChests */
        $reserveChests = [];
        /** @var list<Chest> $disposalChests */
        $disposalChests = [];

        foreach ($this->chestRepository->findAll(false) as $chest) {
            if ($chest->id === $sourceChestId) {
                continue;
            }

            $otherChests[$chest->id] = $chest;
            if ($chest->storageType->isPreferredPutawayTarget()) {
                $preferredChests[] = $chest;
            }
            if ($chest->storageType->isReserveTarget()) {
                $reserveChests[] = $chest;
            }
            if ($chest->storageType->isDisposalTarget()) {
                $disposalChests[] = $chest;
            }
        }

        // 2. Typbasierte Max-Limits für alle betroffenen Items laden
        $itemIds = [];
        foreach ($sourceItems as $src) {
            $itemIds[] = $src['itemId'];
        }
        $limitsByItem = $this->loadItemMaxLimits($itemIds);

        // 3. Alle positiven Bestände in anderen aktiven Kisten in 1 Query laden
        $stockRows = $this->db->fetchAll(
            'SELECT `chest_id`, `item_id`, `item_category`, `stock_qty`
             FROM `v_chest_stock`
             WHERE `chest_is_active` = 1
               AND `chest_id` <> :source_chest_id',
            ['source_chest_id' => $sourceChestId]
        );

        /** @var array<int, array<int, int>> $itemStockInChest `itemId => [chestId => stockQty]` */
        $itemStockInChest = [];
        /** @var array<int, int> $stdStockElsewhere `itemId => sum in Standardlager (0)` */
        $stdStockElsewhere = [];
        /** @var array<int, int> $resStockElsewhere `itemId => sum in Nachschublager (4)` */
        $resStockElsewhere = [];
        /** @var array<string, array<int, int>> $prefCategoryCounts */
        $prefCategoryCounts = [];
        /** @var array<string, array<int, int>> $resCategoryCounts */
        $resCategoryCounts = [];

        foreach ($stockRows as $row) {
            $chestId = (int) $row['chest_id'];
            if (!isset($otherChests[$chestId])) {
                continue;
            }

            $chest = $otherChests[$chestId];
            $itemId = (int) $row['item_id'];
            $category = (string) $row['item_category'];
            $qty = max(0, (int) $row['stock_qty']);
            if ($qty <= 0) {
                continue;
            }

            $itemStockInChest[$itemId][$chestId] = $qty;

            if ($chest->storageType->isPreferredPutawayTarget()) {
                $stdStockElsewhere[$itemId] = ($stdStockElsewhere[$itemId] ?? 0) + $qty;
                $prefCategoryCounts[$category][$chestId] = ($prefCategoryCounts[$category][$chestId] ?? 0) + 1;
            } elseif ($chest->storageType->isReserveTarget()) {
                $resStockElsewhere[$itemId] = ($resStockElsewhere[$itemId] ?? 0) + $qty;
                $resCategoryCounts[$category][$chestId] = ($resCategoryCounts[$category][$chestId] ?? 0) + 1;
            }
        }

        $emptyPreferredChests = $this->collectSortedEmptyChests($preferredChests);
        $emptyReserveChests = $this->collectSortedEmptyChests($reserveChests);

        $planByItem = [];

        foreach ($sourceItems as $src) {
            $itemId = $src['itemId'];
            $category = $src['itemCategory'];
            $stackSize = max(1, $src['stackSize']);
            $sourceQty = max(1, $src['quantity']);

            $stdMaxStock = $limitsByItem[$itemId]['standardMax'] ?? null;
            $resMaxStock = $limitsByItem[$itemId]['reserveMax'] ?? null;
            $stdBefore = $stdStockElsewhere[$itemId] ?? 0;
            $resBefore = $resStockElsewhere[$itemId] ?? 0;

            // --- Stufe 1: Standardlager (0) immer zuerst ---
            if ($stdMaxStock !== null) {
                $roomStd = max(0, $stdMaxStock - $stdBefore);
                $regularToPlace = min($sourceQty, $roomStd);
            } else {
                $regularToPlace = $sourceQty;
            }

            $afterStdLimit = $sourceQty - $regularToPlace;

            // --- Stufe 2: Nachschublager (4) für Überschuss oberhalb Standard-Max ---
            $itemExistsInReserve = $resBefore > 0;
            $reserveToPlace = 0;

            if ($afterStdLimit > 0 && $reserveChests !== []) {
                if ($resMaxStock !== null) {
                    $roomRes = max(0, $resMaxStock - $resBefore);
                    $reserveToPlace = min($afterStdLimit, $roomRes);
                } elseif ($itemExistsInReserve) {
                    $reserveToPlace = $afterStdLimit;
                }
            }

            // --- Stufe 3: Vernichter (1) für verbleibenden Überschuss ---
            $disposalToPlace = max(0, $afterStdLimit - $reserveToPlace);

            $suggestions = [];
            /** @var array<int, true> $usedChestIds */
            $usedChestIds = [];

            // Stufe 1 allokieren
            $remainingRegular = $regularToPlace;
            if ($remainingRegular > 0) {
                $allocatedStd = $this->allocateAcrossPool(
                    itemId: $itemId,
                    category: $category,
                    stackSize: $stackSize,
                    targetQtyToPlace: $remainingRegular,
                    maxSuggestions: self::MAX_REGULAR_SUGGESTIONS,
                    poolChests: $preferredChests,
                    emptyPoolChests: $emptyPreferredChests,
                    categoryCounts: $prefCategoryCounts,
                    otherChests: $otherChests,
                    itemStockInChest: $itemStockInChest,
                    usedChestIds: $usedChestIds,
                    allowEmptyFallback: true,
                    forceMatchType: null
                );
                $remainingRegular = $allocatedStd['remaining'];
                foreach ($allocatedStd['rows'] as $row) {
                    $suggestions[] = $row;
                }
            }

            // Stufe 2 allokieren (Nachschublager: leere Nachschubkisten nur, wenn Reserve-Max gesetzt ist)
            $remainingReserve = $reserveToPlace;
            if ($remainingReserve > 0) {
                $allocatedRes = $this->allocateAcrossPool(
                    itemId: $itemId,
                    category: $category,
                    stackSize: $stackSize,
                    targetQtyToPlace: $remainingReserve,
                    maxSuggestions: self::MAX_RESERVE_SUGGESTIONS,
                    poolChests: $reserveChests,
                    emptyPoolChests: $emptyReserveChests,
                    categoryCounts: $resCategoryCounts,
                    otherChests: $otherChests,
                    itemStockInChest: $itemStockInChest,
                    usedChestIds: $usedChestIds,
                    allowEmptyFallback: $resMaxStock !== null,
                    forceMatchType: 'reserve'
                );
                $remainingReserve = $allocatedRes['remaining'];
                foreach ($allocatedRes['rows'] as $row) {
                    $suggestions[] = $row;
                }
            }

            // Stufe 3 allokieren (Vernichter)
            $remainingDisposal = $disposalToPlace;
            $disposalCount = 0;

            if ($remainingDisposal > 0 && $disposalChests !== []) {
                $disposalCandidates = [];
                foreach ($disposalChests as $dispChest) {
                    if (isset($usedChestIds[$dispChest->id])) {
                        continue;
                    }
                    $targetQty = $itemStockInChest[$itemId][$dispChest->id] ?? 0;
                    $maxFit = $this->calculateMaxFitQty($dispChest, $targetQty, $stackSize);
                    if ($maxFit <= 0) {
                        continue;
                    }

                    $disposalCandidates[] = [
                        'chest'     => $dispChest,
                        'targetQty' => $targetQty,
                        'maxFit'    => $maxFit,
                    ];
                }

                usort(
                    $disposalCandidates,
                    static fn (array $a, array $b): int =>
                        ($b['targetQty'] <=> $a['targetQty'])
                        ?: ($b['maxFit'] <=> $a['maxFit'])
                        ?: strnatcasecmp($a['chest']->name, $b['chest']->name)
                );

                foreach ($disposalCandidates as $cand) {
                    if ($remainingDisposal <= 0 || $disposalCount >= self::MAX_DISPOSAL_SUGGESTIONS) {
                        break;
                    }
                    $chest = $cand['chest'];
                    $take = min($remainingDisposal, $cand['maxFit']);
                    $remainingDisposal -= $take;
                    $usedChestIds[$chest->id] = true;
                    $disposalCount++;

                    $suggestions[] = $this->buildSuggestionRow(
                        chest: $chest,
                        matchType: 'disposal',
                        targetCurrentQty: $cand['targetQty'],
                        maxFitQty: $cand['maxFit'],
                        defaultTransferQty: $take
                    );
                }
            }

            $planByItem[$itemId] = [
                'maxStock'            => $stdMaxStock,
                'regularStockBefore'  => $stdBefore,
                'reserveMaxStock'     => $resMaxStock,
                'reserveStockBefore'  => $resBefore,
                'regularToPlace'      => $regularToPlace,
                'reserveToPlace'      => $reserveToPlace,
                'disposalToPlace'     => $disposalToPlace,
                'unplacedRegularQty'  => $remainingRegular,
                'unplacedReserveQty'  => $remainingReserve,
                'unplacedDisposalQty' => $remainingDisposal,
                'suggestions'         => $suggestions,
            ];
        }

        return $planByItem;
    }

    /**
     * Berechnet die exakt noch aufnehmbare Stückzahl eines Items in einer Zielkiste:
     * Restplatz im angebrochenen Stack + (freie Slots × Stackgröße).
     */
    public function calculateMaxFitQty(Chest $chest, int $targetCurrentQty, int $stackSize): int
    {
        $safeStack = max(1, $stackSize);
        $freeSlots = $chest->freeSlots();

        $partialStackSpace = ($targetCurrentQty > 0 && ($targetCurrentQty % $safeStack) !== 0)
            ? ($safeStack - ($targetCurrentQty % $safeStack))
            : 0;

        return $partialStackSpace + ($freeSlots * $safeStack);
    }

    /**
     * Verteilt eine Zielmenge nach Prio 1 (gleiches Item) -> Prio 1b (Kistengruppe)
     * -> Prio 2 (gleiche Kategorie) -> Prio 3 (leere Kisten) auf einen Kisten-Pool.
     *
     * @param list<Chest>                      $poolChests
     * @param list<Chest>                      $emptyPoolChests
     * @param array<string, array<int, int>>   $categoryCounts
     * @param array<int, Chest>                $otherChests
     * @param array<int, array<int, int>>      $itemStockInChest
     * @param array<int, true>                 $usedChestIds
     * @param 'reserve'|null                   $forceMatchType
     * @return array{remaining: int, rows: list<array<string, mixed>>}
     */
    private function allocateAcrossPool(
        int $itemId,
        string $category,
        int $stackSize,
        int $targetQtyToPlace,
        int $maxSuggestions,
        array $poolChests,
        array $emptyPoolChests,
        array $categoryCounts,
        array $otherChests,
        array $itemStockInChest,
        array &$usedChestIds,
        bool $allowEmptyFallback,
        ?string $forceMatchType
    ): array {
        $remaining = $targetQtyToPlace;
        $count = 0;
        $rows = [];

        /** @var array<int, Chest> $poolById */
        $poolById = [];
        foreach ($poolChests as $pChest) {
            $poolById[$pChest->id] = $pChest;
        }

        // Prio 1: Kisten im Pool mit demselben Item
        $prio1 = [];
        foreach ($itemStockInChest[$itemId] ?? [] as $chestId => $targetQty) {
            if (!isset($poolById[$chestId]) || isset($usedChestIds[$chestId])) {
                continue;
            }
            $chest = $poolById[$chestId];
            $maxFit = $this->calculateMaxFitQty($chest, $targetQty, $stackSize);
            if ($maxFit <= 0) {
                continue;
            }

            $prio1[] = [
                'chest'     => $chest,
                'targetQty' => $targetQty,
                'maxFit'    => $maxFit,
            ];
        }

        usort(
            $prio1,
            static fn (array $a, array $b): int =>
                ($b['targetQty'] <=> $a['targetQty'])
                ?: ($b['maxFit'] <=> $a['maxFit'])
                ?: strnatcasecmp($a['chest']->name, $b['chest']->name)
        );

        foreach ($prio1 as $cand) {
            if ($remaining <= 0 || $count >= $maxSuggestions) {
                break;
            }
            $chest = $cand['chest'];
            $take = min($remaining, $cand['maxFit']);
            $remaining -= $take;
            $usedChestIds[$chest->id] = true;
            $count++;

            $rows[] = $this->buildSuggestionRow(
                chest: $chest,
                matchType: $forceMatchType ?? 'same_item',
                targetCurrentQty: $cand['targetQty'],
                maxFitQty: $cand['maxFit'],
                defaultTransferQty: $take
            );
        }

        // Prio 1b: Geschwisterkisten derselben Namensgruppe im Pool
        if ($remaining > 0 && $count < $maxSuggestions) {
            /** @var array<string, true> $siblingGroupKeys */
            $siblingGroupKeys = [];
            foreach (array_keys($itemStockInChest[$itemId] ?? []) as $existingChestId) {
                if (!isset($poolById[$existingChestId])) {
                    continue;
                }
                $existingChest = $poolById[$existingChestId];
                $prefix = $this->extractGroupPrefix($existingChest->name);
                if ($prefix !== '') {
                    $locKey = mb_strtolower($existingChest->location ?? '', 'UTF-8');
                    $siblingGroupKeys[$locKey . '|' . $prefix] = true;
                }
            }

            if ($siblingGroupKeys !== []) {
                $prio1b = [];
                foreach ($poolChests as $candidateChest) {
                    if (isset($usedChestIds[$candidateChest->id])) {
                        continue;
                    }

                    $candPrefix = $this->extractGroupPrefix($candidateChest->name);
                    $candLocKey = mb_strtolower($candidateChest->location ?? '', 'UTF-8');
                    if (!isset($siblingGroupKeys[$candLocKey . '|' . $candPrefix])) {
                        continue;
                    }

                    $targetQty = $itemStockInChest[$itemId][$candidateChest->id] ?? 0;
                    $maxFit = $this->calculateMaxFitQty($candidateChest, $targetQty, $stackSize);
                    if ($maxFit <= 0) {
                        continue;
                    }

                    $prio1b[] = [
                        'chest'     => $candidateChest,
                        'targetQty' => $targetQty,
                        'maxFit'    => $maxFit,
                        'isEmpty'   => ($candidateChest->usedSlots === 0 && $candidateChest->totalUnits === 0) ? 0 : 1,
                    ];
                }

                usort(
                    $prio1b,
                    static fn (array $a, array $b): int =>
                        ($a['isEmpty'] <=> $b['isEmpty'])
                        ?: strnatcasecmp($a['chest']->name, $b['chest']->name)
                );

                foreach ($prio1b as $cand) {
                    if ($remaining <= 0 || $count >= $maxSuggestions) {
                        break;
                    }
                    $chest = $cand['chest'];
                    $take = min($remaining, $cand['maxFit']);
                    $remaining -= $take;
                    $usedChestIds[$chest->id] = true;
                    $count++;

                    $rows[] = $this->buildSuggestionRow(
                        chest: $chest,
                        matchType: $forceMatchType ?? 'same_group',
                        targetCurrentQty: $cand['targetQty'],
                        maxFitQty: $cand['maxFit'],
                        defaultTransferQty: $take
                    );
                }
            }
        }

        // Prio 2: Kisten im Pool mit gleicher Kategorie
        if ($remaining > 0 && $count < $maxSuggestions) {
            $prio2 = [];
            foreach ($categoryCounts[$category] ?? [] as $chestId => $catPositions) {
                if (isset($usedChestIds[$chestId]) || !isset($poolById[$chestId])) {
                    continue;
                }
                $chest = $poolById[$chestId];
                $targetQty = $itemStockInChest[$itemId][$chestId] ?? 0;
                $maxFit = $this->calculateMaxFitQty($chest, $targetQty, $stackSize);
                if ($maxFit <= 0) {
                    continue;
                }

                $prio2[] = [
                    'chest'        => $chest,
                    'targetQty'    => $targetQty,
                    'maxFit'       => $maxFit,
                    'catPositions' => $catPositions,
                ];
            }

            usort(
                $prio2,
                static fn (array $a, array $b): int =>
                    ($b['catPositions'] <=> $a['catPositions'])
                    ?: ($b['maxFit'] <=> $a['maxFit'])
                    ?: strnatcasecmp($a['chest']->name, $b['chest']->name)
            );

            foreach ($prio2 as $cand) {
                if ($remaining <= 0 || $count >= $maxSuggestions) {
                    break;
                }
                $chest = $cand['chest'];
                $take = min($remaining, $cand['maxFit']);
                $remaining -= $take;
                $usedChestIds[$chest->id] = true;
                $count++;

                $rows[] = $this->buildSuggestionRow(
                    chest: $chest,
                    matchType: $forceMatchType ?? 'same_category',
                    targetCurrentQty: $cand['targetQty'],
                    maxFitQty: $cand['maxFit'],
                    defaultTransferQty: $take
                );
            }
        }

        // Prio 3: Komplett leere aktive Kisten im Pool (nach Standort & Name sortiert)
        if ($allowEmptyFallback && $remaining > 0 && $count < $maxSuggestions) {
            foreach ($emptyPoolChests as $emptyChest) {
                if ($remaining <= 0 || $count >= $maxSuggestions) {
                    break;
                }
                if (isset($usedChestIds[$emptyChest->id])) {
                    continue;
                }

                $maxFit = $this->calculateMaxFitQty($emptyChest, 0, $stackSize);
                if ($maxFit <= 0) {
                    continue;
                }

                $take = min($remaining, $maxFit);
                $remaining -= $take;
                $usedChestIds[$emptyChest->id] = true;
                $count++;

                $rows[] = $this->buildSuggestionRow(
                    chest: $emptyChest,
                    matchType: $forceMatchType ?? 'empty_chest',
                    targetCurrentQty: 0,
                    maxFitQty: $maxFit,
                    defaultTransferQty: $take
                );
            }
        }

        return [
            'remaining' => $remaining,
            'rows'      => $rows,
        ];
    }

    /**
     * @param list<Chest> $chests
     * @return list<Chest>
     */
    private function collectSortedEmptyChests(array $chests): array
    {
        $empty = [];
        foreach ($chests as $chest) {
            if ($chest->usedSlots === 0 && $chest->totalUnits === 0 && $chest->freeSlots() > 0) {
                $empty[] = $chest;
            }
        }

        usort(
            $empty,
            static fn (Chest $a, Chest $b): int =>
                strnatcasecmp($a->location ?? "\xFF", $b->location ?? "\xFF")
                ?: strnatcasecmp($a->name, $b->name)
        );

        return $empty;
    }

    /**
     * Lädt `max_stock` für Standardlager (0) und Nachschublager (4) in je 1 Batch-Query.
     *
     * @param list<int> $itemIds
     * @return array<int, array{standardMax: ?int, reserveMax: ?int}>
     */
    private function loadItemMaxLimits(array $itemIds): array
    {
        $uniqueIds = array_values(array_unique(array_filter($itemIds, static fn (int $id): bool => $id > 0)));
        if ($uniqueIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($uniqueIds), '?'));
        $map = [];

        $itemRows = $this->db->fetchAll(
            'SELECT `id`, `max_stock` FROM `items` WHERE `id` IN (' . $placeholders . ')',
            $uniqueIds
        );
        foreach ($itemRows as $row) {
            $id = (int) $row['id'];
            $map[$id] = [
                'standardMax' => $row['max_stock'] !== null ? max(0, (int) $row['max_stock']) : null,
                'reserveMax'  => null,
            ];
        }

        $limitRows = $this->db->fetchAll(
            'SELECT `item_id`, `storage_type`, `max_stock`
             FROM `item_storage_limits`
             WHERE `item_id` IN (' . $placeholders . ')
               AND `storage_type` IN (' . StandardStorageType::ID . ', ' . ReserveStorageType::ID . ')',
            $uniqueIds
        );
        foreach ($limitRows as $row) {
            $id = (int) $row['item_id'];
            $typeId = (int) $row['storage_type'];
            $maxVal = $row['max_stock'] !== null ? max(0, (int) $row['max_stock']) : null;

            if ($typeId === StandardStorageType::ID && $maxVal !== null) {
                $map[$id]['standardMax'] = $maxVal;
            } elseif ($typeId === ReserveStorageType::ID) {
                $map[$id]['reserveMax'] = $maxVal;
            }
        }

        return $map;
    }

    /**
     * Extrahiert den gemeinsamen Gruppennamen aus Lagerplatznamen (z. B. "Material 3-2" -> "material").
     */
    private function extractGroupPrefix(string $chestName): string
    {
        $stripped = preg_replace('/[\s\-_]+\d+(?:[\-.\s]\d+)*$/u', '', trim($chestName)) ?? '';

        return mb_strtolower(trim($stripped), 'UTF-8');
    }

    /**
     * @param 'same_item'|'same_group'|'same_category'|'empty_chest'|'reserve'|'disposal' $matchType
     * @return array{
     *     chestId: int,
     *     chestName: string,
     *     chestLocation: ?string,
     *     storageTypeLabel: string,
     *     storageTypeBadge: string,
     *     matchType: 'same_item'|'same_group'|'same_category'|'empty_chest'|'reserve'|'disposal',
     *     targetCurrentQty: int,
     *     maxFitQty: int,
     *     defaultTransferQty: int,
     *     defaultTargetAfter: int,
     *     usedSlots: int,
     *     slotCapacity: int,
     *     freeSlots: int
     * }
     */
    private function buildSuggestionRow(
        Chest $chest,
        string $matchType,
        int $targetCurrentQty,
        int $maxFitQty,
        int $defaultTransferQty
    ): array {
        return [
            'chestId'            => $chest->id,
            'chestName'          => $chest->name,
            'chestLocation'      => $chest->location,
            'storageTypeLabel'   => $chest->storageType->label(),
            'storageTypeBadge'   => $chest->storageType->badgeClass(),
            'matchType'          => $matchType,
            'targetCurrentQty'   => $targetCurrentQty,
            'maxFitQty'          => $maxFitQty,
            'defaultTransferQty' => $defaultTransferQty,
            'defaultTargetAfter' => $targetCurrentQty + $defaultTransferQty,
            'usedSlots'          => $chest->usedSlots,
            'slotCapacity'       => $chest->slotCapacity,
            'freeSlots'          => $chest->freeSlots(),
        ];
    }
}