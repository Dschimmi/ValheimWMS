<?php

declare(strict_types=1);

namespace ValheimWms\Model;

/**
 * Rezepttypen im Valheim WMS (exakt passend zu `recipes.recipe_type`).
 */
enum RecipeType: string
{
    case KOCHEN = 'KOCHEN';
    case MET = 'MET';
    case WAFFE = 'WAFFE';
    case RUESTUNG = 'RUESTUNG';
    case WERKZEUG = 'WERKZEUG';
    case MUNITION = 'MUNITION';
    case BAUEN = 'BAUEN';
    case SONSTIGES = 'SONSTIGES';

    /**
     * Liefert die lesbare deutsche Bezeichnung für Listen, Filter und Formulare.
     */
    public function label(): string
    {
        return match ($this) {
            self::KOCHEN    => 'Kochen & Nahrung',
            self::MET       => 'Met & Tränke',
            self::WAFFE     => 'Waffe',
            self::RUESTUNG  => 'Rüstung',
            self::WERKZEUG  => 'Werkzeug',
            self::MUNITION  => 'Munition',
            self::BAUEN     => 'Bauen & Einrichtung',
            self::SONSTIGES => 'Sonstiges',
        };
    }

    /**
     * Liefert alle Rezepttypen als Value => Label für Auswahllisten und Filter.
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
     * Parst eine Benutzereingabe tolerant (Trim + Großschreibung) in einen RecipeType.
     */
    public static function tryFromInput(?string $value): ?self
    {
        if ($value === null) {
            return null;
        }

        return self::tryFrom(strtoupper(trim($value)));
    }
}