<?php

declare(strict_types=1);

namespace ValheimWms\Model\StorageType;

/**
 * Policy für Nachschub- und Reservelager (`storage_type = 4`, ADR-0007).
 */
final class ReserveStorageType extends AbstractStorageType
{
    public const ID = 4;

    public function id(): int
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Nachschublager';
    }

    public function description(): string
    {
        return 'Reserve- und Pufferlager (z. B. Acker 4) – wird nach dem Standardlager (und vor dem Vernichter) befüllt und bleibt für Rezepte voll verfügbar.';
    }

    public function badgeClass(): string
    {
        return 'badge--info';
    }

    public function isPreferredPutawayTarget(): bool
    {
        return false;
    }

    public function isReserveTarget(): bool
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
        return false;
    }

    public function supportsStockLimits(): bool
    {
        return true;
    }

    public function isAvailableForRecipes(): bool
    {
        return true;
    }
}