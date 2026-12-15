<?php

declare(strict_types=1);

namespace ValheimWms\Model\StorageType;

/**
 * Abstrakte Policy-Basisklasse für Lagerplatz-Typen (`chests.storage_type`, ADR-0006).
 *
 * Jeder `storage_type` wird über eine eigene Child-Klasse abgebildet, die
 * Einlagerungsverhalten, Bestandsgrenzen-Anrechnung und Rezept-Verfügbarkeit festlegt.
 */
abstract class AbstractStorageType
{
    /**
     * Numerische Datenbank-ID des Lagerplatz-Typs (`chests.storage_type`).
     */
    abstract public function id(): int;

    /**
     * Lesbare deutsche Bezeichnung für Formulare, Badges und Suchergebnisse.
     */
    abstract public function label(): string;

    /**
     * Kurze fachliche Erklärung des Verhaltens für UI-Hilfetexte.
     */
    abstract public function description(): string;

    /**
     * Semantische CSS-Badge-Klasse aus `assets/css/style.css`.
     */
    abstract public function badgeClass(): string;

    /**
     * Darf dieser Lagerplatz regulär als Einlagerungsziel (Prio 1–3) vorgeschlagen werden?
     */
    abstract public function isPreferredPutawayTarget(): bool;

    /**
     * Wird dieser Lagerplatz für Überschussmengen oberhalb von `items.max_stock` vorgeschlagen?
     */
    abstract public function isDisposalTarget(): bool;

    /**
     * Darf dieser Lagerplatz im Einlagerungsdialog als Zielkiste ausgewählt werden?
     */
    abstract public function allowsDirectPutaway(): bool;

    /**
     * Zählt der Bestand dieses Lagerplatzes bei der `min_stock`- und `max_stock`-Prüfung mit?
     */
    abstract public function countsTowardStockLimits(): bool;

    /**
     * Steht der Bestand dieses Lagerplatzes für Rezeptvorschläge und Crafting-Entnahmen zur Verfügung?
     */
    abstract public function isAvailableForRecipes(): bool;

    /**
     * Dient dieser Lagerplatz als sekundäres Nachschub- / Reservelager (nach Standardlager, vor Vernichter)?
     */
    public function isReserveTarget(): bool
    {
        return false;
    }

    /**
     * Können für diesen Lagerplatz-Typ eigene Min-/Max-Bestandsgrenzen (`item_storage_limits`) gepflegt werden?
     */
    public function supportsStockLimits(): bool
    {
        return false;
    }

    /**
     * Prüft, ob es sich um den regulären Standard-Lagerplatz (`storage_type = 0`) handelt.
     */
    final public function isStandard(): bool
    {
        return $this->id() === 0;
    }

    /**
     * Vergleicht zwei Lagerplatz-Typen anhand ihrer eindeutigen ID.
     */
    final public function equals(self $other): bool
    {
        return $this->id() === $other->id();
    }
}