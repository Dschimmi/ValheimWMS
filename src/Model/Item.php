<?php

declare(strict_types=1);

namespace ValheimWms\Model;

/**
 * Unveränderliches Domain-Model für ein Item (Rohstoff, Nahrung, Met, Ausrüstung usw.).
 */
final readonly class Item
{
    /**
     * @param list<array{chestId: int, chestName: string, quantity: int}> $locations
     */
    public function __construct(
        public int $id,
        public string $name,
        public ItemCategory $category,
        public int $stackSize,
        public ?string $notes,
        public bool $isActive,
        public string $createdAt,
        public string $updatedAt,
        public int $totalQty = 0,
        public int $chestCount = 0,
        public array $locations = []
    ) {
    }

    /**
     * Erzeugt eine typsichere Item-Instanz aus einer Datenbankzeile (PDO::FETCH_ASSOC).
     *
     * @param array<string, mixed>                                        $row
     * @param list<array{chestId: int, chestName: string, quantity: int}> $locations
     */
    public static function fromRow(array $row, array $locations = []): self
    {
        $category = ItemCategory::tryFrom((string) ($row['category'] ?? '')) ?? ItemCategory::ROHSTOFF;
        $stackSize = max(1, (int) ($row['stack_size'] ?? $category->defaultStackSize()));

        return new self(
            id: (int) $row['id'],
            name: (string) $row['name'],
            category: $category,
            stackSize: $stackSize,
            notes: self::normalizeNullableString($row['notes'] ?? null),
            isActive: (bool) ($row['is_active'] ?? true),
            createdAt: (string) ($row['created_at'] ?? ''),
            updatedAt: (string) ($row['updated_at'] ?? ''),
            totalQty: max(0, (int) ($row['total_qty'] ?? 0)),
            chestCount: max(0, (int) ($row['chest_count'] ?? 0)),
            locations: $locations,
        );
    }

    /**
     * Gibt eine neue Item-Instanz mit angehängter Fundort-Liste zurück (für N+1-freies Batch-Laden).
     *
     * @param list<array{chestId: int, chestName: string, quantity: int}> $locations
     */
    public function withLocations(array $locations): self
    {
        return new self(
            id: $this->id,
            name: $this->name,
            category: $this->category,
            stackSize: $this->stackSize,
            notes: $this->notes,
            isActive: $this->isActive,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
            totalQty: $this->totalQty,
            chestCount: $this->chestCount,
            locations: $locations,
        );
    }

    /**
     * Berechnet die benötigte Slot-Anzahl für eine gegebene Menge (Standard: Gesamtbestand).
     */
    public function calculateRequiredSlots(?int $quantity = null): int
    {
        $qty = $quantity ?? $this->totalQty;
        if ($qty <= 0) {
            return 0;
        }

        return (int) ceil($qty / $this->stackSize);
    }

    /**
     * Formatiert die Fundorte kompakt für Tabellen und Suchvorschläge (z. B. "3-2-2 (24), Steine (16)").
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
     * Liefert die sekundären Suchtexte für den SmartSearchService (Kategorie & Notiz).
     *
     * @return list<?string>
     */
    public function searchableSecondaryTexts(): array
    {
        return [
            $this->category->label(),
            $this->notes,
        ];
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