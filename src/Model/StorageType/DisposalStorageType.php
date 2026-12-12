<?php

declare(strict_types=1);

namespace ValheimWms\Model\StorageType;

/**
 * Policy für Entsorgungs-Lagerplätze wie den Vernichter / Obliterator (`storage_type = 1`, ADR-0006).
 */
final class DisposalStorageType extends AbstractStorageType
{
    public const ID = 1;

    public function id(): int
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Vernichter';
    }

    public function description(): string
    {
        return 'Entsorgungslager (z. B. Obliterator) – wird für Überschüsse oberhalb des Maximalbestands vorgeschlagen; Bestände bleiben bis zur Leerung für Rezepte verfügbar.';
    }

    public function badgeClass(): string
    {
        return 'badge--warning';
    }

    public function isPreferredPutawayTarget(): bool
    {
        return false;
    }

    public function isDisposalTarget(): bool
    {
        return true;
    }

    public function allowsDirectPutaway(): bool
    {
        return true;
    }

    public function countsTowardStockLimits(): bool
    {
        return false;
    }

    public function isAvailableForRecipes(): bool
    {
        return true;
    }
}