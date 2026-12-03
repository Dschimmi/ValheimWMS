<?php

declare(strict_types=1);

namespace ValheimWms\Model;

/**
 * Unveränderliches Domain-Model für eine einzelne Zutat eines Rezepts
 * inklusive Live-Verfügbarkeit und Fundort-Lagerplätzen (nach ADR-0003 sortiert).
 */
final readonly class RecipeIngredient
{
    /**
     * @param list<array{chestId: int, chestName: string, quantity: int}> $locations
     */
    public function __construct(
        public int $itemId,
        public string $itemName,
        public ItemCategory $itemCategory,
        public bool $itemIsActive,
        public int $requiredQty,
        public int $availableQty = 0,
        public array $locations = []
    ) {
    }

    /**
     * Erzeugt eine typsichere Instanz aus einer gejointen Zutaten-Datenbankzeile.
     *
     * @param array<string, mixed>                                        $row
     * @param list<array{chestId: int, chestName: string, quantity: int}> $locations
     */
    public static function fromRow(array $row, array $locations = []): self
    {
        $category = ItemCategory::tryFrom((string) ($row['item_category'] ?? '')) ?? ItemCategory::ROHSTOFF;
        $availableQty = $locations !== []
            ? self::sumLocations($locations)
            : max(0, (int) ($row['available_qty'] ?? 0));

        return new self(
            itemId: (int) $row['item_id'],
            itemName: (string) $row['item_name'],
            itemCategory: $category,
            itemIsActive: (bool) ($row['item_is_active'] ?? true),
            requiredQty: max(1, (int) $row['quantity']),
            availableQty: $availableQty,
            locations: $locations,
        );
    }

    /**
     * Gibt eine neue Instanz mit angehängten aktiven Fundort-Lagerplätzen zurück
     * und synchronisiert `availableQty` exakt auf die Summe dieser Lagerplätze.
     *
     * @param list<array{chestId: int, chestName: string, quantity: int}> $locations
     */
    public function withLocations(array $locations): self
    {
        return new self(
            itemId: $this->itemId,
            itemName: $this->itemName,
            itemCategory: $this->itemCategory,
            itemIsActive: $this->itemIsActive,
            requiredQty: $this->requiredQty,
            availableQty: self::sumLocations($locations),
            locations: $locations,
        );
    }

    /**
     * Berechnet, wie oft das Rezept allein aufgrund dieser Zutat herstellbar ist.
     */
    public function maxBatches(): int
    {
        return intdiv($this->availableQty, $this->requiredQty);
    }

    /**
     * Liefert die benötigte Gesamtmenge dieser Zutat für `N` Herstellungen.
     */
    public function requiredForBatches(int $batches = 1): int
    {
        return $this->requiredQty * max(1, $batches);
    }

    /**
     * Prüft, ob der aktuelle Bestand für `N` Herstellungen ausreicht.
     */
    public function isSatisfied(int $batches = 1): bool
    {
        return $this->availableQty >= $this->requiredForBatches($batches);
    }

    /**
     * Liefert die fehlende Menge für `N` Herstellungen (0, wenn ausreichend vorhanden).
     */
    public function missingForBatches(int $batches = 1): int
    {
        return max(0, $this->requiredForBatches($batches) - $this->availableQty);
    }

    /**
     * Formatiert die Fundorte kompakt in Entnahmereihenfolge (z. B. "Kiste B (5), Kiste A (20)").
     */
    public function locationsSummary(int $maxDisplay = 3): string
    {
        if ($this->locations === []) {
            return '';
        }

        $visible = array_slice($this->locations, 0, max(1, $maxDisplay));
        $parts = [];
        foreach ($visible as $loc) {
            $parts[] = sprintf(
                '%s (%s)',
                $loc['chestName'],
                number_format($loc['quantity'], 0, ',', '.')
            );
        }

        $remaining = count($this->locations) - count($visible);
        if ($remaining > 0) {
            $parts[] = sprintf('+%d weitere', $remaining);
        }

        return implode(', ', $parts);
    }

    /**
     * @param list<array{chestId: int, chestName: string, quantity: int}> $locations
     */
    private static function sumLocations(array $locations): int
    {
        $sum = 0;
        foreach ($locations as $loc) {
            $sum += max(0, $loc['quantity']);
        }

        return $sum;
    }
}