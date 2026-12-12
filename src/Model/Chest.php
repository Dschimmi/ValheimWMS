<?php

declare(strict_types=1);

namespace ValheimWms\Model;

use ValheimWms\Model\StorageType\AbstractStorageType;
use ValheimWms\Model\StorageType\StorageTypeRegistry;

/**
 * Unveränderliches Domain-Model für einen Lagerplatz (ein Lagerkonto aus 1..N Kisten).
 */
final readonly class Chest
{
    public function __construct(
        public int $id,
        public string $name,
        public ?string $code,
        public ?string $location,
        public ChestType $chestType,
        public AbstractStorageType $storageType,
        public int $chestCount,
        public int $slotCapacity,
        public ?string $notes,
        public bool $isActive,
        public string $createdAt,
        public string $updatedAt,
        public int $itemPositions = 0,
        public int $totalUnits = 0,
        public int $usedSlots = 0,
        public ?string $lastInventoryAt = null
    ) {
    }

    /**
     * Erzeugt eine typsichere Chest-Instanz aus einer Datenbankzeile (PDO::FETCH_ASSOC).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $chestType = ChestType::tryFrom((string) ($row['chest_type'] ?? '')) ?? ChestType::HOLZ;
        $storageType = StorageTypeRegistry::fromId((int) ($row['storage_type'] ?? 0));
        $chestCount = max(1, (int) ($row['chest_count'] ?? 1));
        $slotCapacity = max(
            1,
            (int) ($row['slot_capacity'] ?? $chestType->calculateSlots($chestCount))
        );

        return new self(
            id: (int) $row['id'],
            name: (string) $row['name'],
            code: self::normalizeNullableString($row['code'] ?? null),
            location: self::normalizeNullableString($row['location'] ?? null),
            chestType: $chestType,
            storageType: $storageType,
            chestCount: $chestCount,
            slotCapacity: $slotCapacity,
            notes: self::normalizeNullableString($row['notes'] ?? null),
            isActive: (bool) ($row['is_active'] ?? true),
            createdAt: (string) ($row['created_at'] ?? ''),
            updatedAt: (string) ($row['updated_at'] ?? ''),
            itemPositions: max(0, (int) ($row['item_positions'] ?? 0)),
            totalUnits: max(0, (int) ($row['total_units'] ?? 0)),
            usedSlots: max(0, (int) ($row['used_slots'] ?? 0)),
            lastInventoryAt: self::normalizeNullableString($row['last_inventory_at'] ?? null),
        );
    }

    /**
     * Liefert eine kompakte Typ-Beschreibung (z. B. "12× Holzkiste" oder "Holzkiste").
     */
    public function typeSummary(): string
    {
        if ($this->chestCount > 1) {
            return sprintf('%d× %s', $this->chestCount, $this->chestType->label());
        }

        return $this->chestType->label();
    }

    /**
     * Berechnet die prozentuale Slot-Auslastung des Lagerplatzes (kann > 100 % sein).
     */
    public function slotUsagePercent(): int
    {
        if ($this->slotCapacity <= 0) {
            return 0;
        }

        return (int) round(($this->usedSlots / $this->slotCapacity) * 100);
    }

    /**
     * Zeigt an, ob der rechnerische Slot-Bedarf die eingetragene Kapazität überschreitet.
     */
    public function isOverCapacity(): bool
    {
        return $this->slotCapacity > 0 && $this->usedSlots > $this->slotCapacity;
    }

    /**
     * Liefert die sekundären Suchtexte für den SmartSearchService (Code, Standort, Typ).
     *
     * @return list<?string>
     */
    /**
     * Liefert die Anzahl rechnerisch noch freier Slots dieses Lagerplatzes.
     */
    public function freeSlots(): int
    {
        return max(0, $this->slotCapacity - $this->usedSlots);
    }

    public function searchableSecondaryTexts(): array
    {
        return [
            $this->code,
            $this->location,
            $this->chestType->label(),
            $this->storageType->label(),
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