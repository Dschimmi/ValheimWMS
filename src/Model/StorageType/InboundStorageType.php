<?php

declare(strict_types=1);

namespace ValheimWms\Model\StorageType;

/**
 * Policy für Wareneingangs- bzw. Pufferlager (`storage_type = 3`, ADR-0006).
 */
final class InboundStorageType extends AbstractStorageType
{
    public const ID = 3;

    public function id(): int
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Wareneingang';
    }

    public function description(): string
    {
        return 'Unsortierter Puffer (z. B. Portal-Hub-Kisten oder Bootsinventar) – kein reguläres Einlagerungsziel, zählt nicht zu Bestandsgrenzen und erscheint nicht in Rezeptvorschlägen.';
    }

    public function badgeClass(): string
    {
        return 'badge--info';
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
        return false;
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