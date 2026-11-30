<?php

declare(strict_types=1);

namespace ValheimWms\Model;

/**
 * Item-Kategorien im Valheim WMS (exakt passend zu `items.category`).
 */
enum ItemCategory: string
{
    case ROHSTOFF = 'ROHSTOFF';
    case ERZ_METALL = 'ERZ_METALL';
    case ZUTAT = 'ZUTAT';
    case NAHRUNG = 'NAHRUNG';
    case MET = 'MET';
    case MONSTER_DROP = 'MONSTER_DROP';
    case SAMEN = 'SAMEN';
    case TROPHAEEN = 'TROPHAEEN';
    case AUSRUESTUNG = 'AUSRUESTUNG';
    case SONSTIGES = 'SONSTIGES';

    /**
     * Liefert die lesbare deutsche Bezeichnung für Listen und Formulare.
     */
    public function label(): string
    {
        return match ($this) {
            self::ROHSTOFF     => 'Rohstoff',
            self::ERZ_METALL   => 'Erz & Metall',
            self::ZUTAT        => 'Kochzutat',
            self::NAHRUNG      => 'Nahrung',
            self::MET          => 'Met & Tränke',
            self::MONSTER_DROP => 'Monster-Beute',
            self::SAMEN        => 'Samen & Pflanzen',
            self::TROPHAEEN    => 'Trophäen',
            self::AUSRUESTUNG  => 'Ausrüstung',
            self::SONSTIGES    => 'Sonstiges',
        };
    }

    /**
     * Liefert eine typische Standard-Stackgröße für diese Kategorie in Valheim.
     */
    public function defaultStackSize(): int
    {
        return match ($this) {
            self::ROHSTOFF     => 50,
            self::ERZ_METALL   => 30,
            self::ZUTAT        => 50,
            self::NAHRUNG      => 10,
            self::MET          => 10,
            self::MONSTER_DROP => 50,
            self::SAMEN        => 100,
            self::TROPHAEEN    => 20,
            self::AUSRUESTUNG  => 1,
            self::SONSTIGES    => 50,
        };
    }

    /**
     * Liefert alle Kategorien als Value => Label für Auswahllisten und Filter.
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
     * Parst eine Benutzereingabe tolerant (Trim + Großschreibung) in eine ItemCategory.
     */
    public static function tryFromInput(?string $value): ?self
    {
        if ($value === null) {
            return null;
        }

        return self::tryFrom(strtoupper(trim($value)));
    }
}