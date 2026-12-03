<?php

declare(strict_types=1);

namespace ValheimWms\Model;

/**
 * Unveränderliches Domain-Model für ein Rezept (Kochen, Met, Waffen, Rüstungen, Bauen)
 * inklusive Herstellbarkeits-Logik nach ADR-0003.
 */
final readonly class Recipe
{
    /**
     * @param list<RecipeIngredient> $ingredients
     */
    public function __construct(
        public int $id,
        public string $name,
        public RecipeType $recipeType,
        public ?int $stationId,
        public ?string $stationName,
        public int $stationLevel,
        public ?int $outputItemId,
        public ?string $outputItemName,
        public int $outputQuantity,
        public ?string $notes,
        public bool $isActive,
        public string $createdAt,
        public string $updatedAt,
        public array $ingredients = []
    ) {
    }

    /**
     * Erzeugt eine typsichere Recipe-Instanz aus einer Datenbankzeile (PDO::FETCH_ASSOC).
     *
     * @param array<string, mixed>   $row
     * @param list<RecipeIngredient> $ingredients
     */
    public static function fromRow(array $row, array $ingredients = []): self
    {
        $recipeType = RecipeType::tryFrom((string) ($row['recipe_type'] ?? '')) ?? RecipeType::SONSTIGES;

        return new self(
            id: (int) $row['id'],
            name: (string) $row['name'],
            recipeType: $recipeType,
            stationId: $row['station_id'] !== null ? (int) $row['station_id'] : null,
            stationName: self::normalizeNullableString($row['station_name'] ?? null),
            stationLevel: max(1, (int) ($row['station_level'] ?? 1)),
            outputItemId: $row['output_item_id'] !== null ? (int) $row['output_item_id'] : null,
            outputItemName: self::normalizeNullableString($row['output_item_name'] ?? null),
            outputQuantity: max(1, (int) ($row['output_quantity'] ?? 1)),
            notes: self::normalizeNullableString($row['notes'] ?? null),
            isActive: (bool) ($row['is_active'] ?? true),
            createdAt: (string) ($row['created_at'] ?? ''),
            updatedAt: (string) ($row['updated_at'] ?? ''),
            ingredients: $ingredients,
        );
    }

    /**
     * Gibt eine neue Recipe-Instanz mit angehängter Zutatenliste zurück (für N+1-freies Batch-Laden).
     *
     * @param list<RecipeIngredient> $ingredients
     */
    public function withIngredients(array $ingredients): self
    {
        return new self(
            id: $this->id,
            name: $this->name,
            recipeType: $this->recipeType,
            stationId: $this->stationId,
            stationName: $this->stationName,
            stationLevel: $this->stationLevel,
            outputItemId: $this->outputItemId,
            outputItemName: $this->outputItemName,
            outputQuantity: $this->outputQuantity,
            notes: $this->notes,
            isActive: $this->isActive,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
            ingredients: $ingredients,
        );
    }

    /**
     * Berechnet, wie oft dieses Rezept mit dem aktuellen Lagerbestand herstellbar ist
     * (ohne Skill-Bonusprodukte gemäß ADR-0003).
     */
    public function maxCraftable(): int
    {
        if ($this->ingredients === []) {
            return 0;
        }

        $limit = null;
        foreach ($this->ingredients as $ingredient) {
            if (!$ingredient->itemIsActive) {
                return 0;
            }

            $possible = $ingredient->maxBatches();
            if ($limit === null || $possible < $limit) {
                $limit = $possible;
            }

            if ($limit === 0) {
                return 0;
            }
        }

        return $limit ?? 0;
    }

    /**
     * Prüft, ob das Rezept mindestens einmal sofort herstellbar ist.
     */
    public function isCraftable(): bool
    {
        return $this->maxCraftable() > 0;
    }

    /**
     * Liefert alle Zutaten, deren aktueller Bestand für `N` Herstellungen nicht ausreicht.
     *
     * @return list<RecipeIngredient>
     */
    public function missingIngredients(int $batches = 1): array
    {
        $missing = [];
        foreach ($this->ingredients as $ingredient) {
            if (!$ingredient->itemIsActive || !$ingredient->isSatisfied($batches)) {
                $missing[] = $ingredient;
            }
        }

        return $missing;
    }

    /**
     * Formatiert fehlende Zutaten kompakt für die Rezeptübersicht (z. B. "2× Disteln, 1× Honig").
     */
    public function missingSummary(int $batches = 1, int $maxDisplay = 3): string
    {
        if ($this->ingredients === []) {
            return 'Keine Zutaten hinterlegt';
        }

        $missing = $this->missingIngredients($batches);
        if ($missing === []) {
            return '';
        }

        $visible = array_slice($missing, 0, max(1, $maxDisplay));
        $parts = [];
        foreach ($visible as $ingredient) {
            if (!$ingredient->itemIsActive) {
                $parts[] = $ingredient->itemName . ' (inaktiv)';
                continue;
            }

            $parts[] = sprintf(
                '%s× %s',
                number_format($ingredient->missingForBatches($batches), 0, ',', '.'),
                $ingredient->itemName
            );
        }

        $remaining = count($missing) - count($visible);
        if ($remaining > 0) {
            $parts[] = sprintf('+%d weitere', $remaining);
        }

        return implode(', ', $parts);
    }

    /**
     * Formatiert Station inklusive optionalem Stationslevel (z. B. "Kessel (St. 2)" oder "Werkbank").
     */
    public function stationDisplay(): string
    {
        if ($this->stationName === null) {
            return 'Ohne Station';
        }

        if ($this->stationLevel > 1) {
            return sprintf('%s (St. %d)', $this->stationName, $this->stationLevel);
        }

        return $this->stationName;
    }

    /**
     * Formatiert den optionalen Basis-Output (z. B. "1× Hirscheintopf") oder null bei Bauwerken.
     */
    public function outputDisplay(): ?string
    {
        if ($this->outputItemName === null) {
            return null;
        }

        return sprintf(
            '%s× %s',
            number_format($this->outputQuantity, 0, ',', '.'),
            $this->outputItemName
        );
    }

    /**
     * Liefert die sekundären Suchtexte für den SmartSearchService (Typ, Station, Output, Notiz & Zutaten).
     *
     * @return list<?string>
     */
    public function searchableSecondaryTexts(): array
    {
        $texts = [
            $this->recipeType->label(),
            $this->stationName,
            $this->outputItemName,
            $this->notes,
        ];

        foreach ($this->ingredients as $ingredient) {
            $texts[] = $ingredient->itemName;
        }

        return $texts;
    }

    private static function normalizeNullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}