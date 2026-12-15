<?php

declare(strict_types=1);

namespace ValheimWms\Model\StorageType;

/**
 * Zentrale Registry und Factory für alle polymorphen Lagerplatz-Typen (`chests.storage_type`, ADR-0006).
 */
final class StorageTypeRegistry
{
    /**
     * @var array<int, AbstractStorageType>|null
     */
    private static ?array $instances = null;

    /**
     * Liefert alle registrierten Lagerplatz-Typen sortiert nach ihrer numerischen ID.
     *
     * @return array<int, AbstractStorageType>
     */
    public static function all(): array
    {
        if (self::$instances === null) {
            $types = [
                new StandardStorageType(),
                new DisposalStorageType(),
                new LockedStorageType(),
                new InboundStorageType(),
                new ReserveStorageType(),
            ];

            $map = [];
            foreach ($types as $type) {
                $map[$type->id()] = $type;
            }
            ksort($map, SORT_NUMERIC);

            self::$instances = $map;
        }

        return self::$instances;
    }

    /**
     * Löst eine numerische ID sicher in die passende Policy-Instanz auf (Fallback: Standardlager `0`).
     */
    public static function fromId(int $id): AbstractStorageType
    {
        $all = self::all();

        return $all[$id] ?? $all[StandardStorageType::ID];
    }

    /**
     * Löst eine numerische ID strikt auf oder liefert `null` bei unbekanntem Typ.
     */
    public static function tryFromId(int $id): ?AbstractStorageType
    {
        $all = self::all();

        return $all[$id] ?? null;
    }

    /**
     * Parst eine Formulareingabe strikt (nur Ziffern) in eine Policy-Instanz oder `null`.
     */
    public static function tryFromInput(?string $raw): ?AbstractStorageType
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || !ctype_digit($trimmed)) {
            return null;
        }

        return self::tryFromId((int) $trimmed);
    }

    /**
     * Liefert `id => label` für Formular-Auswahllisten (`<select>`).
     *
     * @return array<int, string>
     */
    public static function options(): array
    {
        $result = [];
        foreach (self::all() as $type) {
            $result[$type->id()] = $type->label();
        }

        return $result;
    }

    /**
     * Liefert vollständige Metadaten aller Typen für Hilfetexte und Legenden.
     *
     * @return list<array{id: int, label: string, description: string, badgeClass: string}>
     */
    public static function detailedOptions(): array
    {
        $result = [];
        foreach (self::all() as $type) {
            $result[] = [
                'id'          => $type->id(),
                'label'       => $type->label(),
                'description' => $type->description(),
                'badgeClass'  => $type->badgeClass(),
            ];
        }

        return $result;
    }

    /**
     * Liefert dynamisch alle `storage_type`-IDs, deren Bestände für Rezepte & Crafting verfügbar sind.
     *
     * @return list<int>
     */
    public static function recipeAvailableIds(): array
    {
        $ids = [];
        foreach (self::all() as $type) {
            if ($type->isAvailableForRecipes()) {
                $ids[] = $type->id();
            }
        }

        return $ids;
    }

    /**
     * Liefert dynamisch alle `storage_type`-IDs, deren Bestände zu `min_stock` & `max_stock` zählen.
     *
     * @return list<int>
     */
    public static function stockLimitIds(): array
    {
        $ids = [];
        foreach (self::all() as $type) {
            if ($type->countsTowardStockLimits()) {
                $ids[] = $type->id();
            }
        }

        return $ids;
    }

    /**
     * Liefert dynamisch alle Lagerplatz-Typen, für die eigene Min-/Max-Grenzen gepflegt werden können.
     *
     * @return list<AbstractStorageType>
     */
    public static function limitConfigurableTypes(): array
    {
        $types = [];
        foreach (self::all() as $type) {
            if ($type->supportsStockLimits()) {
                $types[] = $type;
            }
        }

        return $types;
    }
}