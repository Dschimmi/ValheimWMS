<?php

declare(strict_types=1);

namespace ValheimWms\Model\StorageType;

/**
 * Policy für reguläre Lagerplätze (`storage_type = 0`, ADR-0006).
 */
final class StandardStorageType extends AbstractStorageType
{
    public const ID = 0;

    public function id(): int
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Standardlager';
    }

    public function description(): string
    {
        return 'Regulärer Lagerplatz – bevorzugtes Einlagerungsziel, zählt zu Bestandsgrenzen und ist für Rezepte verfügbar.';
    }

    public function badgeClass(): string
    {
        return 'badge--neutral';
    }

    public function isPreferredPutawayTarget(): bool
    {
        return true;
    }

    public function isDisposalTarget(): bool
    {
        return false;
    }

    public function allowsDirectPutaway(): bool
    {
        return true;
    }

    public function countsTowardStockLimits(): bool
    {
        return true;
    }

    public function isAvailableForRecipes(): bool
    {
        return true;
    }

    public function supportsStockLimits(): bool
    {
        return true;
    }
}