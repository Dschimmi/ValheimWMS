<?php

declare(strict_types=1);

namespace ValheimWms\Model\StorageType;

/**
 * Policy für Sperr- bzw. Reservierungslager (`storage_type = 2`, ADR-0006).
 */
final class LockedStorageType extends AbstractStorageType
{
    public const ID = 2;

    public function id(): int
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Sperrlager';
    }

    public function description(): string
    {
        return 'Reserviertes bzw. gesperrtes Material (z. B. für Bauprojekte) – zählt nicht zu Bestandsgrenzen und erscheint nicht in Rezeptvorschlägen.';
    }

    public function badgeClass(): string
    {
        return 'badge--error';
    }

    public function isPreferredPutawayTarget(): bool
    {
        return false;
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
        return false;
    }

    public function isAvailableForRecipes(): bool
    {
        return false;
    }
}