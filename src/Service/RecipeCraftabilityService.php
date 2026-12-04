<?php

declare(strict_types=1);

namespace ValheimWms\Service;

use ValheimWms\Model\Recipe;

/**
 * Performante In-Memory-Stücklistenauflösung (Multi-Level BOM) für Valheim WMS.
 *
 * Berechnet ohne zusätzliche Datenbankabfragen für beliebig tiefe Rezeptketten:
 * - direkt herstellbare Stückzahl (aus vorhandenem Lagerbestand),
 * - mit Vorstufen herstellbare Stückzahl (via virtuellem Rohstoff-Pool + Binärsuche),
 * - Detailstatus je Zutat ('ok' | 'craftable' | 'missing') inkl. Vorstufen-Rezept.
 */
final class RecipeCraftabilityService
{
    private const MAX_DEPTH = 10;
    private const MAX_SEARCH_CAP = 100_000;

    /**
     * Analysiert eine Liste von Ziel-Rezepten auf Basis des vollständigen aktiven Rezept-Graphen.
     *
     * @param list<Recipe>      $allActiveRecipes Vollständiger Graph aller aktiven Rezepte (inkl. Zutaten/Beständen)
     * @param list<Recipe>|null $targetRecipes    Zu bewertende Rezepte (null = identisch zu $allActiveRecipes)
     * @return array<int, array{
     *     directMax: int,
     *     withPrecursorsMax: int,
     *     status: 'direct'|'precursor'|'missing'|'inactive',
     *     ingredients: array<int, array{
     *         status: 'ok'|'craftable'|'missing',
     *         directQty: int,
     *         missingDirectQty: int,
     *         craftableQty: int,
     *         producerRecipeId: ?int,
     *         producerRecipeName: ?string
     *     }>
     * }>
     */
    public function analyze(array $allActiveRecipes, ?array $targetRecipes = null): array
    {
        $targets = $targetRecipes ?? $allActiveRecipes;
        if ($targets === []) {
            return [];
        }

        /** @var array<int, int> $baseStock */
        $baseStock = [];
        /** @var array<int, list<Recipe>> $producersByOutput */
        $producersByOutput = [];

        foreach ($allActiveRecipes as $recipe) {
            if (!$recipe->isActive) {
                continue;
            }

            foreach ($recipe->ingredients as $ing) {
                if (!isset($baseStock[$ing->itemId])) {
                    $baseStock[$ing->itemId] = $ing->availableQty;
                }
            }

            if ($recipe->outputItemId !== null && $recipe->ingredients !== []) {
                $producersByOutput[$recipe->outputItemId][] = $recipe;
            }
        }

        // Auch Bestände aus Zielrezepten erfassen (z. B. falls ein inaktives Rezept angezeigt wird)
        foreach ($targets as $recipe) {
            foreach ($recipe->ingredients as $ing) {
                if (!isset($baseStock[$ing->itemId])) {
                    $baseStock[$ing->itemId] = $ing->availableQty;
                }
            }
        }

        // Memoization-Cache pro Item für die Zutat-Chip-Bewertung (einmal je Item im Request)
        /** @var array<int, array{craftableQty: int, producerRecipeId: ?int, producerRecipeName: ?string}> $itemCraftCache */
        $itemCraftCache = [];

        $results = [];

        foreach ($targets as $recipe) {
            if (!$recipe->isActive) {
                $results[$recipe->id] = [
                    'directMax'         => 0,
                    'withPrecursorsMax' => 0,
                    'status'            => 'inactive',
                    'ingredients'       => $this->evaluateIngredients(
                        $recipe,
                        $baseStock,
                        $producersByOutput,
                        $itemCraftCache
                    ),
                ];
                continue;
            }

            $directMax = $recipe->maxCraftable();
            $withPrecursorsMax = $this->computeMaxBatchesWithPrecursors(
                $recipe,
                $directMax,
                $baseStock,
                $producersByOutput
            );

            $status = match (true) {
                $directMax > 0         => 'direct',
                $withPrecursorsMax > 0 => 'precursor',
                default                => 'missing',
            };

            $results[$recipe->id] = [
                'directMax'         => $directMax,
                'withPrecursorsMax' => $withPrecursorsMax,
                'status'            => $status,
                'ingredients'       => $this->evaluateIngredients(
                    $recipe,
                    $baseStock,
                    $producersByOutput,
                    $itemCraftCache
                ),
            ];
        }

        return $results;
    }

    /**
     * Bewertet jede einzelne Zutat eines Rezepts für 1× Herstellung ('ok' | 'craftable' | 'missing').
     *
     * @param array<int, int>                                                                           $baseStock
     * @param array<int, list<Recipe>>                                                                  $producersByOutput
     * @param array<int, array{craftableQty: int, producerRecipeId: ?int, producerRecipeName: ?string}> $itemCraftCache
     * @return array<int, array{
     *     status: 'ok'|'craftable'|'missing',
     *     directQty: int,
     *     missingDirectQty: int,
     *     craftableQty: int,
     *     producerRecipeId: ?int,
     *     producerRecipeName: ?string
     * }>
     */
    private function evaluateIngredients(
        Recipe $recipe,
        array $baseStock,
        array $producersByOutput,
        array &$itemCraftCache
    ): array {
        $evaluated = [];

        foreach ($recipe->ingredients as $ing) {
            $directQty = $ing->availableQty;
            $missingDirect = max(0, $ing->requiredQty - $directQty);

            if ($ing->itemIsActive && $missingDirect === 0) {
                $evaluated[$ing->itemId] = [
                    'status'             => 'ok',
                    'directQty'          => $directQty,
                    'missingDirectQty'   => 0,
                    'craftableQty'       => 0,
                    'producerRecipeId'   => null,
                    'producerRecipeName' => null,
                ];
                continue;
            }

            if (!$ing->itemIsActive) {
                $evaluated[$ing->itemId] = [
                    'status'             => 'missing',
                    'directQty'          => $directQty,
                    'missingDirectQty'   => $missingDirect,
                    'craftableQty'       => 0,
                    'producerRecipeId'   => null,
                    'producerRecipeName' => null,
                ];
                continue;
            }

            $craftInfo = $this->getItemCraftability(
                $ing->itemId,
                $baseStock,
                $producersByOutput,
                $itemCraftCache
            );

            $canSatisfyViaPrecursor = $craftInfo['craftableQty'] >= $missingDirect;

            $evaluated[$ing->itemId] = [
                'status'             => $canSatisfyViaPrecursor ? 'craftable' : 'missing',
                'directQty'          => $directQty,
                'missingDirectQty'   => $missingDirect,
                'craftableQty'       => $craftInfo['craftableQty'],
                'producerRecipeId'   => $craftInfo['producerRecipeId'],
                'producerRecipeName' => $craftInfo['producerRecipeName'],
            ];
        }

        return $evaluated;
    }

    /**
     * Ermittelt per Memoization, wie viele zusätzliche Einheiten eines Items über Vorstufen herstellbar sind.
     *
     * @param array<int, int>                                                                           $baseStock
     * @param array<int, list<Recipe>>                                                                  $producersByOutput
     * @param array<int, array{craftableQty: int, producerRecipeId: ?int, producerRecipeName: ?string}> $cache
     * @return array{craftableQty: int, producerRecipeId: ?int, producerRecipeName: ?string}
     */
    private function getItemCraftability(
        int $itemId,
        array $baseStock,
        array $producersByOutput,
        array &$cache
    ): array {
        if (isset($cache[$itemId])) {
            return $cache[$itemId];
        }

        $producers = $producersByOutput[$itemId] ?? [];
        if ($producers === []) {
            $cache[$itemId] = [
                'craftableQty'       => 0,
                'producerRecipeId'   => null,
                'producerRecipeName' => null,
            ];
            return $cache[$itemId];
        }

        $bestQty = 0;
        $bestProducerId = null;
        $bestProducerName = null;

        // Prüfe für jedes Produzenten-Rezept, wie viele Einheiten dieses Items damit herstellbar sind
        foreach ($producers as $producer) {
            $batches = $this->computeMaxBatchesWithPrecursors(
                $producer,
                $producer->maxCraftable(),
                $baseStock,
                $producersByOutput
            );

            $producedUnits = $batches * $producer->outputQuantity;
            if ($producedUnits > $bestQty) {
                $bestQty = $producedUnits;
                $bestProducerId = $producer->id;
                $bestProducerName = $producer->name;
            }
        }

        $cache[$itemId] = [
            'craftableQty'       => $bestQty,
            'producerRecipeId'   => $bestProducerId,
            'producerRecipeName' => $bestProducerName,
        ];

        return $cache[$itemId];
    }

    /**
     * Berechnet per exponentieller Binärsuche (O(log N)) die maximale Herstellungszahl inkl. Vorstufen.
     *
     * @param array<int, int>          $baseStock
     * @param array<int, list<Recipe>> $producersByOutput
     */
    private function computeMaxBatchesWithPrecursors(
        Recipe $recipe,
        int $directMax,
        array $baseStock,
        array $producersByOutput
    ): int {
        if (!$recipe->isActive || $recipe->ingredients === []) {
            return 0;
        }

        // Schneller Abbruch: Wenn keine einzige Zutat überhaupt ein Produzenten-Rezept hat,
        // kann die Vorstufen-Auflösung den Direktbestand niemals übersteigen.
        if (!$this->hasAnyPrecursorRecipe($recipe, $producersByOutput)) {
            return $directMax;
        }

        $low = $directMax;

        // Prüfen, ob mindestens (directMax + 1) herstellbar ist
        if (!$this->canCraftBatches($recipe, $low + 1, $baseStock, $producersByOutput)) {
            return $low;
        }

        // Exponentielle Suche für obere Schranke
        $step = 1;
        $high = $low + $step;
        while ($high < self::MAX_SEARCH_CAP && $this->canCraftBatches($recipe, $high, $baseStock, $producersByOutput)) {
            $low = $high;
            $step *= 2;
            $high = min(self::MAX_SEARCH_CAP, $low + $step);
        }

        if ($high === self::MAX_SEARCH_CAP && $this->canCraftBatches($recipe, $high, $baseStock, $producersByOutput)) {
            return self::MAX_SEARCH_CAP;
        }

        // Binäre Suche im Intervall ($low, $high)
        while ($low + 1 < $high) {
            $mid = $low + intdiv($high - $low, 2);
            if ($this->canCraftBatches($recipe, $mid, $baseStock, $producersByOutput)) {
                $low = $mid;
            } else {
                $high = $mid;
            }
        }

        return $low;
    }

    /**
     * Prüft, ob mindestens eine Zutat des Rezepts theoretisch durch ein aktives Rezept herstellbar ist.
     *
     * @param array<int, list<Recipe>> $producersByOutput
     */
    private function hasAnyPrecursorRecipe(Recipe $recipe, array $producersByOutput): bool
    {
        foreach ($recipe->ingredients as $ing) {
            if (isset($producersByOutput[$ing->itemId])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Simuliert atomar gegen einen virtuellen Rohstoff-Pool, ob `N` Herstellungen machbar sind.
     *
     * @param array<int, int>          $baseStock
     * @param array<int, list<Recipe>> $producersByOutput
     */
    private function canCraftBatches(
        Recipe $recipe,
        int $batches,
        array $baseStock,
        array $producersByOutput
    ): bool {
        if ($batches <= 0 || !$recipe->isActive || $recipe->ingredients === []) {
            return false;
        }

        $virtualStock = $baseStock;
        /** @var array<int, true> $visitingItems */
        $visitingItems = [];

        if ($recipe->outputItemId !== null) {
            $visitingItems[$recipe->outputItemId] = true;
        }

        foreach ($recipe->ingredients as $ing) {
            if (!$ing->itemIsActive) {
                return false;
            }

            $needed = $ing->requiredQty * $batches;
            if (!$this->reserveItem($ing->itemId, $needed, $virtualStock, $producersByOutput, $visitingItems, 0)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Reserviert `$neededQty` eines Items aus `$virtualStock` oder rekursiv über Vorstufen-Rezepte.
     *
     * @param array<int, int>          $virtualStock
     * @param array<int, list<Recipe>> $producersByOutput
     * @param array<int, true>         $visitingItems
     */
    private function reserveItem(
        int $itemId,
        int $neededQty,
        array &$virtualStock,
        array $producersByOutput,
        array $visitingItems,
        int $depth
    ): bool {
        $available = $virtualStock[$itemId] ?? 0;
        $takeDirect = min($available, $neededQty);
        $virtualStock[$itemId] = $available - $takeDirect;
        $missing = $neededQty - $takeDirect;

        if ($missing === 0) {
            return true;
        }

        if ($depth >= self::MAX_DEPTH || isset($visitingItems[$itemId])) {
            return false;
        }

        $producers = $producersByOutput[$itemId] ?? [];
        if ($producers === []) {
            return false;
        }

        $nextVisiting = $visitingItems;
        $nextVisiting[$itemId] = true;

        foreach ($producers as $producer) {
            if (!$producer->isActive || $producer->ingredients === []) {
                continue;
            }

            $outputPerBatch = max(1, $producer->outputQuantity);
            $batchesNeeded = intdiv($missing + $outputPerBatch - 1, $outputPerBatch);

            $branchStock = $virtualStock;
            $allIngredientsOk = true;

            foreach ($producer->ingredients as $subIng) {
                if (!$subIng->itemIsActive) {
                    $allIngredientsOk = false;
                    break;
                }

                $subNeeded = $subIng->requiredQty * $batchesNeeded;
                if (
                    !$this->reserveItem(
                        $subIng->itemId,
                        $subNeeded,
                        $branchStock,
                        $producersByOutput,
                        $nextVisiting,
                        $depth + 1
                    )
                ) {
                    $allIngredientsOk = false;
                    break;
                }
            }

            if ($allIngredientsOk) {
                $surplus = ($batchesNeeded * $outputPerBatch) - $missing;
                if ($surplus > 0) {
                    $branchStock[$itemId] = ($branchStock[$itemId] ?? 0) + $surplus;
                }

                $virtualStock = $branchStock;
                return true;
            }
        }

        return false;
    }
}