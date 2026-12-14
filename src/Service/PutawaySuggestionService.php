<?php

declare(strict_types=1);

namespace ValheimWms\Service;

use ValheimWms\Core\Database;
use ValheimWms\Model\Chest;
use ValheimWms\Repository\ChestRepository;

/**
 * Berechnet kapazitäts-, Stack- und Policy-bewusste Einlagerungsvorschläge (Put-Away, ADR-0006).
 *
 * Regeln:
 * - Volle Kisten (`maxFitQty === 0`) werden nicht vorgeschlagen.
 * - Reguläre Lagerplätze (`isPreferredPutawayTarget()`) werden bis `items.max_stock` aufgefüllt:
 *   Prio 1: gleiches Item -> Prio 2: gleiche Kategorie -> Prio 3: komplett leere Kisten.
 * - Überschüsse oberhalb von `max_stock` werden an Entsorgungslager (`isDisposalTarget()`, z. B. Vernichter)
 *   vorgeschlagen – ebenfalls strikt begrenzt auf `maxFitQty`.
 * - Verbleibende Restmengen werden explizit gemeldet (`unplacedRegularQty`, `unplacedDisposalQty`).
 */
final class PutawaySuggestionService
{
    private const MAX_REGULAR_SUGGESTIONS = 5;
    private const MAX_DISPOSAL_SUGGESTIONS = 2;

    public function __construct(
        private readonly Database $db,
        private readonly ChestRepository $chestRepository
    ) {
    }

    /**
     * Berechnet den vollständigen Einlagerungsplan für alle übergebenen Items einer Quellkiste.
     *
     * @param int $sourceChestId Quell-Lagerplatz (wird aus Zielvorschlägen und `regularStockBefore` ausgeschlossen)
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
     *     regularToPlace: int,
     *     disposalToPlace: int,
     *     unplacedRegularQty: int,
     *     unplacedDisposalQty: int,
     *     suggestions: list<array{
     *         chestId: int,
     *         chestName: string,
     *         chestLocation: ?string,
     *         storageTypeLabel: string,
     *         storageTypeBadge: string,
     *         matchType: 'same_item'|'same_group'|'same_category'|'empty_chest'|'disposal',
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
            if ($chest->storageType->isDisposalTarget()) {
                $disposalChests[] = $chest;
            }
        }

        // 2. max_stock für alle betroffenen Items in 1 Query laden
        $itemIds = [];
        foreach ($sourceItems as $src) {
            $itemIds[] = $src['itemId'];
        }
        $maxStockByItem = $this->loadItemMaxStocks($itemIds);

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
        /** @var array<int, int> $regularStockElsewhere `itemId => sum in countsTowardStockLimits()-Kisten` */
        $regularStockElsewhere = [];
        /** @var array<string, array<int, int>> $categoryChestCounts `category => [chestId => positions]` */
        $categoryChestCounts = [];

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

            if ($chest->storageType->countsTowardStockLimits()) {
                $regularStockElsewhere[$itemId] = ($regularStockElsewhere[$itemId] ?? 0) + $qty;
            }

            if ($chest->storageType->isPreferredPutawayTarget()) {
                $categoryChestCounts[$category][$chestId] = ($categoryChestCounts[$category][$chestId] ?? 0) + 1;
            }
        }

        // Komplett leere bevorzugte Standardkisten einmalig nach Standort & Name (Natural Sort) sortieren
        $emptyPreferredChests = [];
        foreach ($preferredChests as $chest) {
            if ($chest->usedSlots === 0 && $chest->totalUnits === 0 && $chest->freeSlots() > 0) {
                $emptyPreferredChests[] = $chest;
            }
        }
        usort(
            $emptyPreferredChests,
            static fn (Chest $a, Chest $b): int =>
                strnatcasecmp($a->location ?? "\xFF", $b->location ?? "\xFF")
                ?: strnatcasecmp($a->name, $b->name)
        );

        $planByItem = [];

        foreach ($sourceItems as $src) {
            $itemId = $src['itemId'];
            $category = $src['itemCategory'];
            $stackSize = max(1, $src['stackSize']);
            $sourceQty = max(1, $src['quantity']);

            $maxStock = $maxStockByItem[$itemId] ?? null;
            $regularBefore = $regularStockElsewhere[$itemId] ?? 0;

            if ($maxStock !== null) {
                $roomUntilMax = max(0, $maxStock - $regularBefore);
                $regularToPlace = min($sourceQty, $roomUntilMax);
                $disposalToPlace = $sourceQty - $regularToPlace;
            } else {
                $regularToPlace = $sourceQty;
                $disposalToPlace = 0;
            }

            $suggestions = [];
            /** @var array<int, true> $usedChestIds */
            $usedChestIds = [];

            // --- A) Reguläre Einlagerung bis max_stock (Prio 1 -> Prio 2 -> Prio 3) ---
            $remainingRegular = $regularToPlace;
            $regularCount = 0;

            if ($remainingRegular > 0) {
                // Prio 1: Bevorzugte Kisten mit demselben Item und maxFitQty > 0
                $prio1 = [];
                foreach ($itemStockInChest[$itemId] ?? [] as $chestId => $targetQty) {
                    $chest = $otherChests[$chestId];
                    if (!$chest->storageType->isPreferredPutawayTarget()) {
                        continue;
                    }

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
                    if ($remainingRegular <= 0 || $regularCount >= self::MAX_REGULAR_SUGGESTIONS) {
                        break;
                    }
                    $chest = $cand['chest'];
                    $take = min($remainingRegular, $cand['maxFit']);
                    $remainingRegular -= $take;
                    $usedChestIds[$chest->id] = true;
                    $regularCount++;

                    $suggestions[] = $this->buildSuggestionRow(
                        chest: $chest,
                        matchType: 'same_item',
                        targetCurrentQty: $cand['targetQty'],
                        maxFitQty: $cand['maxFit'],
                        defaultTransferQty: $take
                    );
                }

                // Prio 1b: Geschwisterkisten derselben Namensgruppe (z. B. "Material 1-1..6-4"), auch wenn leer
                if ($remainingRegular > 0 && $regularCount < self::MAX_REGULAR_SUGGESTIONS) {
                    /** @var array<string, true> $siblingGroupKeys */
                    $siblingGroupKeys = [];
                    foreach (array_keys($itemStockInChest[$itemId] ?? []) as $existingChestId) {
                        $existingChest = $otherChests[$existingChestId] ?? null;
                        if ($existingChest === null || !$existingChest->storageType->isPreferredPutawayTarget()) {
                            continue;
                        }
                        $prefix = $this->extractGroupPrefix($existingChest->name);
                        if ($prefix !== '') {
                            $locKey = mb_strtolower($existingChest->location ?? '', 'UTF-8');
                            $siblingGroupKeys[$locKey . '|' . $prefix] = true;
                        }
                    }

                    if ($siblingGroupKeys !== []) {
                        $prio1b = [];
                        foreach ($preferredChests as $candidateChest) {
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
                            if ($remainingRegular <= 0 || $regularCount >= self::MAX_REGULAR_SUGGESTIONS) {
                                break;
                            }
                            $chest = $cand['chest'];
                            $take = min($remainingRegular, $cand['maxFit']);
                            $remainingRegular -= $take;
                            $usedChestIds[$chest->id] = true;
                            $regularCount++;

                            $suggestions[] = $this->buildSuggestionRow(
                                chest: $chest,
                                matchType: 'same_group',
                                targetCurrentQty: $cand['targetQty'],
                                maxFitQty: $cand['maxFit'],
                                defaultTransferQty: $take
                            );
                        }
                    }
                }

                // Prio 2: Bevorzugte Kisten mit gleicher Kategorie und maxFitQty > 0
                if ($remainingRegular > 0 && $regularCount < self::MAX_REGULAR_SUGGESTIONS) {
                    $prio2 = [];
                    foreach ($categoryChestCounts[$category] ?? [] as $chestId => $catPositions) {
                        if (isset($usedChestIds[$chestId])) {
                            continue;
                        }
                        $chest = $otherChests[$chestId];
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
                        if ($remainingRegular <= 0 || $regularCount >= self::MAX_REGULAR_SUGGESTIONS) {
                            break;
                        }
                        $chest = $cand['chest'];
                        $take = min($remainingRegular, $cand['maxFit']);
                        $remainingRegular -= $take;
                        $usedChestIds[$chest->id] = true;
                        $regularCount++;

                        $suggestions[] = $this->buildSuggestionRow(
                            chest: $chest,
                            matchType: 'same_category',
                            targetCurrentQty: $cand['targetQty'],
                            maxFitQty: $cand['maxFit'],
                            defaultTransferQty: $take
                        );
                    }
                }

                // Prio 3: Komplett leere aktive Standardkisten für verbleibende Restmenge
                if ($remainingRegular > 0 && $regularCount < self::MAX_REGULAR_SUGGESTIONS) {
                    foreach ($emptyPreferredChests as $emptyChest) {
                        if ($remainingRegular <= 0 || $regularCount >= self::MAX_REGULAR_SUGGESTIONS) {
                            break;
                        }
                        if (isset($usedChestIds[$emptyChest->id])) {
                            continue;
                        }

                        $maxFit = $this->calculateMaxFitQty($emptyChest, 0, $stackSize);
                        if ($maxFit <= 0) {
                            continue;
                        }

                        $take = min($remainingRegular, $maxFit);
                        $remainingRegular -= $take;
                        $usedChestIds[$emptyChest->id] = true;
                        $regularCount++;

                        $suggestions[] = $this->buildSuggestionRow(
                            chest: $emptyChest,
                            matchType: 'empty_chest',
                            targetCurrentQty: 0,
                            maxFitQty: $maxFit,
                            defaultTransferQty: $take
                        );
                    }
                }
            }

            // --- B) Entsorgung für Überschussmengen > max_stock (`isDisposalTarget()`) ---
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
                'maxStock'            => $maxStock,
                'regularStockBefore'  => $regularBefore,
                'regularToPlace'      => $regularToPlace,
                'disposalToPlace'     => $disposalToPlace,
                'unplacedRegularQty'  => $remainingRegular,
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
     * Lädt `max_stock` für alle angegebenen Item-IDs in einer einzigen Batch-Query.
     *
     * @param list<int> $itemIds
     * @return array<int, ?int>
     */
    private function loadItemMaxStocks(array $itemIds): array
    {
        $uniqueIds = array_values(array_unique(array_filter($itemIds, static fn (int $id): bool => $id > 0)));
        if ($uniqueIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($uniqueIds), '?'));
        $rows = $this->db->fetchAll(
            'SELECT `id`, `max_stock` FROM `items` WHERE `id` IN (' . $placeholders . ')',
            $uniqueIds
        );

        $map = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $map[$id] = $row['max_stock'] !== null ? max(0, (int) $row['max_stock']) : null;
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
     * @param 'same_item'|'same_group'|'same_category'|'empty_chest'|'disposal' $matchType
     * @return array{
     *     chestId: int,
     *     chestName: string,
     *     chestLocation: ?string,
     *     storageTypeLabel: string,
     *     storageTypeBadge: string,
     *     matchType: 'same_item'|'same_group'|'same_category'|'empty_chest'|'disposal',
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