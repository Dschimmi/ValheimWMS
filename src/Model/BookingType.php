<?php

declare(strict_types=1);

namespace ValheimWms\Model;

/**
 * Buchungsarten des Buchungsjournals (exakt passend zu `bookings.booking_type`).
 */
enum BookingType: string
{
    case ZUGANG = 'ZUGANG';
    case ABGANG = 'ABGANG';
    case UMBUCHUNG = 'UMBUCHUNG';
    case INVENTUR = 'INVENTUR';
    case CRAFTING = 'CRAFTING';

    /**
     * Liefert die lesbare deutsche Bezeichnung für Journal, Filter und Kontoauszüge.
     */
    public function label(): string
    {
        return match ($this) {
            self::ZUGANG    => 'Zugang',
            self::ABGANG    => 'Abgang',
            self::UMBUCHUNG => 'Umbuchung',
            self::INVENTUR  => 'Inventur',
            self::CRAFTING  => 'Crafting',
        };
    }

    /**
     * Liefert die passende semantische CSS-Badge-Klasse aus `assets/css/style.css`.
     */
    public function badgeClass(): string
    {
        return match ($this) {
            self::ZUGANG    => 'badge--success',
            self::ABGANG    => 'badge--error',
            self::UMBUCHUNG => 'badge--info',
            self::INVENTUR  => 'badge--warning',
            self::CRAFTING  => 'badge--neutral',
        };
    }

    /**
     * Liefert alle Buchungsarten als Value => Label für Filter-Auswahllisten.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $result = [];
        foreach (self::cases() as $case) {
            $result[$case->value] = $case->label();
        }

        return $result;
    }

    /**
     * Parst eine Benutzereingabe tolerant (Trim + Großschreibung) in einen BookingType.
     */
    public static function tryFromInput(?string $value): ?self
    {
        if ($value === null) {
            return null;
        }

        return self::tryFrom(strtoupper(trim($value)));
    }
}