<?php

declare(strict_types=1);

namespace ValheimWms\Model;

/**
 * Unveränderliches Domain-Model für ein Item (Rohstoff, Nahrung, Met, Ausrüstung usw.).
 */
final readonly class Item
{
    /**
     * @param list<array{chestId: int, chestName: string, quantity: int}>    $locations
     * @param array<int, array{minStock: ?int, maxStock: ?int}>             $storageLimits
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
        public array $locations = [],
        public ?int $minStock = null,
        public ?int $maxStock = null,
        public int $regularQty = 0,
        public array $storageLimits = []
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
        $totalQty = max(0, (int) ($row['total_qty'] ?? 0));
        $regularQty = array_key_exists('regular_qty', $row)
            ? max(0, (int) $row['regular_qty'])
            : $totalQty;

        return new self(
            id: (int) $row['id'],
            name: (string) $row['name'],
            category: $category,
            stackSize: $stackSize,
            notes: self::normalizeNullableString($row['notes'] ?? null),
            isActive: (bool) ($row['is_active'] ?? true),
            createdAt: (string) ($row['created_at'] ?? ''),
            updatedAt: (string) ($row['updated_at'] ?? ''),
            totalQty: $totalQty,
            chestCount: max(0, (int) ($row['chest_count'] ?? 0)),
            locations: $locations,
            minStock: isset($row['min_stock']) && $row['min_stock'] !== '' ? max(0, (int) $row['min_stock']) : null,
            maxStock: isset($row['max_stock']) && $row['max_stock'] !== '' ? max(0, (int) $row['max_stock']) : null,
            regularQty: $regularQty,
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
            minStock: $this->minStock,
            maxStock: $this->maxStock,
            regularQty: $this->regularQty,
            storageLimits: $this->storageLimits,
        );
    }

    /**
     * Gibt eine neue Item-Instanz mit angehängten typbasierten Bestandsgrenzen zurück.
     *
     * @param array<int, array{minStock: ?int, maxStock: ?int}> $storageLimits
     */
    public function withStorageLimits(array $storageLimits): self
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
            locations: $this->locations,
            minStock: $this->minStock,
            maxStock: $this->maxStock,
            regularQty: $this->regularQty,
            storageLimits: $storageLimits,
        );
    }

    /**
     * Liefert die gepflegten Min-/Max-Grenzen für einen bestimmten `storage_type`.
     *
     * @return array{minStock: ?int, maxStock: ?int}
     */
    public function limitForStorageType(int $storageTypeId): array
    {
        if (isset($this->storageLimits[$storageTypeId])) {
            return $this->storageLimits[$storageTypeId];
        }

        if ($storageTypeId === 0) {
            return [
                'minStock' => $this->minStock,
                'maxStock' => $this->maxStock,
            ];
        }

        return [
            'minStock' => null,
            'maxStock' => null,
        ];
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
     * Prüft, ob der reguläre Lagerbestand (`storage_type = 0`) unter dem Mindestbestand liegt.
     */
    public function isBelowMinStock(): bool
    {
        return $this->minStock !== null && $this->regularQty < $this->minStock;
    }

    /**
     * Liefert die fehlende Menge bis zum Erreichen des Mindestbestands (0, falls erfüllt oder ungesetzt).
     */
    public function missingToMinStock(): int
    {
        if ($this->minStock === null) {
            return 0;
        }

        return max(0, $this->minStock - $this->regularQty);
    }

    /**
     * Prüft, ob der reguläre Lagerbestand den Maximalbestand erreicht oder überschritten hat.
     */
    public function isAtOrAboveMaxStock(): bool
    {
        return $this->maxStock !== null && $this->regularQty >= $this->maxStock;
    }

    /**
     * Liefert den verbleibenden freien Puffer bis `max_stock` (null = unbegrenzt).
     */
    public function remainingToMaxStock(): ?int
    {
        if ($this->maxStock === null) {
            return null;
        }

        return max(0, $this->maxStock - $this->regularQty);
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