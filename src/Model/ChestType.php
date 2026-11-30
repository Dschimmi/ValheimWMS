<?php

declare(strict_types=1);

namespace ValheimWms\Model;

/**
 * Unterstützte Kistentypen im Valheim WMS (exakt passend zu `chests.chest_type`).
 */
enum ChestType: string
{
    case HOLZ = 'HOLZ';
    case PERSOENLICH = 'PERSOENLICH';
    case VERSTAERKT = 'VERSTAERKT';
    case SCHWARZMETALL = 'SCHWARZMETALL';
    case SONSTIGE = 'SONSTIGE';

    /**
     * Liefert die lesbare deutsche Bezeichnung für die Oberfläche.
     */
    public function label(): string
    {
        return match ($this) {
            self::HOLZ          => 'Holzkiste',
            self::PERSOENLICH   => 'Persönliche Kiste',
            self::VERSTAERKT    => 'Verstärkte Kiste',
            self::SCHWARZMETALL => 'Schwarzmetallkiste',
            self::SONSTIGE      => 'Sonstige / Gemischt',
        };
    }

    /**
     * Liefert die reguläre Slot-Kapazität einer einzelnen Kiste im Spiel.
     */
    public function defaultSlots(): int
    {
        return match ($this) {
            self::HOLZ          => 10,
            self::PERSOENLICH   => 6,
            self::VERSTAERKT    => 24,
            self::SCHWARZMETALL => 32,
            self::SONSTIGE      => 10,
        };
    }

    /**
     * Berechnet die Gesamt-Slotkapazität für einen Lagerplatz mit mehreren Kisten.
     */
    public function calculateSlots(int $chestCount = 1): int
    {
        return max(1, $chestCount) * $this->defaultSlots();
    }

    /**
     * Liefert alle Kistentypen als Value => Anzeige-Text für Formular-Auswahllisten.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $result = [];
        foreach (self::cases() as $case) {
            $result[$case->value] = $case === self::SONSTIGE
                ? $case->label()
                : sprintf('%s (%d Slots)', $case->label(), $case->defaultSlots());
        }

        return $result;
    }

    /**
     * Parst eine Benutzereingabe tolerant (Trim + Großschreibung) in einen ChestType.
     */
    public static function tryFromInput(?string $value): ?self
    {
        if ($value === null) {
            return null;
        }

        return self::tryFrom(strtoupper(trim($value)));
    }
}