<?php

declare(strict_types=1);

namespace ValheimWms\Service;

use DomainException;
use ValheimWms\Model\Recipe;
use ValheimWms\Repository\RecipeRepository;

/**
 * Fachlogik für Crafting-Entnahmepläne („Kleinster Bestand zuerst“)
 * und atomare Zutaten-Ausbuchungen gemäß ADR-0003.
 */
final class CraftingService
{
    private const MAX_BATCHES = 100_000;

    public function __construct(
        private readonly RecipeRepository $recipeRepository,
        private readonly InventoryService $inventoryService
    ) {
    }

    /**
     * Erstellt den automatischen Entnahmeplan für ein Rezept und `N` Herstellungen
     * nach der Strategie „Kleinster Bestand zuerst“ (ADR-0003).
     *
     * Enthält alle aktiven Lagerplätze je Zutat (auch solche mit `suggestedQty = 0`),
     * damit der Benutzer die Verteilung im UI bei Bedarf manuell anpassen kann.
     *
     * @return list<array{
     *     itemId: int,
     *     itemName: string,
     *     itemCategory: string,
     *     itemIsActive: bool,
     *     perBatchQty: int,
     *     requiredTotal: int,
     *     availableTotal: int,
     *     missingQty: int,
     *     satisfied: bool,
     *     allocations: list<array{
     *         chestId: int,
     *         chestName: string,
     *         availableQty: int,
     *         suggestedQty: int
     *     }>
     * }>
     */
    public function buildConsumptionPlan(Recipe $recipe, int $batches = 1): array
    {
        $safeBatches = max(1, $batches);
        $plan = [];

        foreach ($recipe->ingredients as $ingredient) {
            $requiredTotal = $ingredient->requiredForBatches($safeBatches);
            $remaining = $requiredTotal;
            $allocations = [];

            // $ingredient->locations ist bereits nach ADR-0003 sortiert (kleinster Bestand zuerst)
            foreach ($ingredient->locations as $loc) {
                $take = min($remaining, $loc['quantity']);
                $remaining -= $take;

                $allocations[] = [
                    'chestId'      => $loc['chestId'],
                    'chestName'    => $loc['chestName'],
                    'availableQty' => $loc['quantity'],
                    'suggestedQty' => $take,
                ];
            }

            $plan[] = [
                'itemId'         => $ingredient->itemId,
                'itemName'       => $ingredient->itemName,
                'itemCategory'   => $ingredient->itemCategory->label(),
                'itemIsActive'   => $ingredient->itemIsActive,
                'perBatchQty'    => $ingredient->requiredQty,
                'requiredTotal'  => $requiredTotal,
                'availableTotal' => $ingredient->availableQty,
                'missingQty'     => max(0, $remaining),
                'satisfied'      => $ingredient->itemIsActive && $remaining === 0,
                'allocations'    => $allocations,
            ];
        }

        return $plan;
    }

    /**
     * Validiert und verbucht den Zutatenverbrauch für `N` Herstellungen eines Rezepts
     * als einen einzigen atomaren `CRAFTING`-Beleg (ohne automatische Output-Zubuchung).
     *
     * @param array<int, array<int, int>>|null $customAllocations Optional `item_id => [chest_id => qty (>= 0)]`
     * @return array{
     *     bookingId: int,
     *     recipeName: string,
     *     batches: int,
     *     deductionLines: int,
     *     totalUnits: int
     * }
     *
     * @throws DomainException Bei inaktivem Rezept, Unterdeckung oder abweichender Entnahmesumme.
     */
    public function consumeForRecipe(
        int $recipeId,
        int $batches,
        ?array $customAllocations = null,
        ?string $userNote = null
    ): array {
        if ($batches < 1 || $batches > self::MAX_BATCHES) {
            throw new DomainException(
                sprintf('Die Herstellungsanzahl muss zwischen 1 und %s liegen.', number_format(self::MAX_BATCHES, 0, ',', '.'))
            );
        }

        $recipe = $this->recipeRepository->findById($recipeId, true);
        if ($recipe === null) {
            throw new DomainException('Das angeforderte Rezept wurde nicht gefunden.');
        }

        if (!$recipe->isActive) {
            throw new DomainException(
                sprintf('Das Rezept "%s" ist deaktiviert und kann nicht hergestellt werden.', $recipe->name)
            );
        }

        if ($recipe->ingredients === []) {
            throw new DomainException(
                sprintf('Für das Rezept "%s" sind keine Zutaten hinterlegt.', $recipe->name)
            );
        }

        $maxCraftable = $recipe->maxCraftable();
        if ($batches > $maxCraftable) {
            throw new DomainException(
                sprintf(
                    'Nicht genügend Zutaten für %s× "%s" (aktuell maximal %s× herstellbar).',
                    number_format($batches, 0, ',', '.'),
                    $recipe->name,
                    number_format($maxCraftable, 0, ',', '.')
                )
            );
        }

        $deductions = $customAllocations === null
            ? $this->extractDefaultDeductions($recipe, $batches)
            : $this->validateCustomDeductions($recipe, $batches, $customAllocations);

        $referenceNote = $this->buildReferenceNote($recipe->name, $batches, $userNote);
        $bookingId = $this->inventoryService->bookCraftingConsumption($deductions, $referenceNote);

        $totalUnits = 0;
        foreach ($deductions as $line) {
            $totalUnits += $line['quantity'];
        }

        return [
            'bookingId'      => $bookingId,
            'recipeName'     => $recipe->name,
            'batches'        => $batches,
            'deductionLines' => count($deductions),
            'totalUnits'     => $totalUnits,
        ];
    }

    /**
     * Erzeugt die Entnahmeliste direkt aus dem automatischen ADR-0003-Plan.
     *
     * @return list<array{chestId: int, itemId: int, quantity: int}>
     */
    private function extractDefaultDeductions(Recipe $recipe, int $batches): array
    {
        $plan = $this->buildConsumptionPlan($recipe, $batches);
        $deductions = [];

        foreach ($plan as $ingredientPlan) {
            if (!$ingredientPlan['satisfied']) {
                throw new DomainException(
                    sprintf('Für "%s" reicht der verfügbare Bestand nicht aus.', $ingredientPlan['itemName'])
                );
            }

            foreach ($ingredientPlan['allocations'] as $alloc) {
                if ($alloc['suggestedQty'] > 0) {
                    $deductions[] = [
                        'chestId'  => $alloc['chestId'],
                        'itemId'   => $ingredientPlan['itemId'],
                        'quantity' => $alloc['suggestedQty'],
                    ];
                }
            }
        }

        return $deductions;
    }

    /**
     * Prüft benutzerdefinierte Kisten-Entnahmen exakt gegen die Rezeptzutaten und Bedarfe.
     *
     * @param array<int, array<int, int>> $customAllocations
     * @return list<array{chestId: int, itemId: int, quantity: int}>
     */
    private function validateCustomDeductions(
        Recipe $recipe,
        int $batches,
        array $customAllocations
    ): array {
        /** @var array<int, true> $allowedItemIds */
        $allowedItemIds = [];
        foreach ($recipe->ingredients as $ingredient) {
            $allowedItemIds[$ingredient->itemId] = true;
        }

        foreach (array_keys($customAllocations) as $submittedItemId) {
            if (!isset($allowedItemIds[$submittedItemId])) {
                throw new DomainException('Die Entnahmeliste enthält ein Item, das nicht zu diesem Rezept gehört.');
            }
        }

        $deductions = [];

        foreach ($recipe->ingredients as $ingredient) {
            $requiredTotal = $ingredient->requiredForBatches($batches);
            $chestMap = $customAllocations[$ingredient->itemId] ?? [];
            $allocatedSum = 0;

            foreach ($chestMap as $chestId => $qty) {
                if ($chestId <= 0) {
                    throw new DomainException('Ungültige Lagerplatz-ID in der Entnahmeliste.');
                }

                if ($qty < 0) {
                    throw new DomainException(
                        sprintf('Negative Entnahmemenge für "%s" ist nicht zulässig.', $ingredient->itemName)
                    );
                }

                if ($qty > 0) {
                    $allocatedSum += $qty;
                    $deductions[] = [
                        'chestId'  => $chestId,
                        'itemId'   => $ingredient->itemId,
                        'quantity' => $qty,
                    ];
                }
            }

            if ($allocatedSum !== $requiredTotal) {
                throw new DomainException(
                    sprintf(
                        'Die Entnahmesumme für "%s" beträgt %s Stk., benötigt werden aber exakt %s Stk. (für %s× Herstellung).',
                        $ingredient->itemName,
                        number_format($allocatedSum, 0, ',', '.'),
                        number_format($requiredTotal, 0, ',', '.'),
                        number_format($batches, 0, ',', '.')
                    )
                );
            }
        }

        return $deductions;
    }

    private function buildReferenceNote(string $recipeName, int $batches, ?string $userNote): string
    {
        $base = sprintf(
            'Crafting: %s× %s',
            number_format($batches, 0, ',', '.'),
            $recipeName
        );

        $trimmedNote = $userNote !== null ? trim($userNote) : '';
        if ($trimmedNote !== '') {
            $base .= ' – ' . $trimmedNote;
        }

        return mb_substr($base, 0, 255, 'UTF-8');
    }
}