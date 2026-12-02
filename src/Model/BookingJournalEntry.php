<?php

declare(strict_types=1);

namespace ValheimWms\Model;

use DateTimeImmutable;

/**
 * Unveränderliches Lese-Model für eine Buchungszeile im Journal oder Kontoauszug.
 */
final readonly class BookingJournalEntry
{
    public function __construct(
        public int $entryId,
        public int $bookingId,
        public BookingType $bookingType,
        public ?string $referenceNote,
        public string $bookedAt,
        public int $chestId,
        public string $chestName,
        public int $itemId,
        public string $itemName,
        public int $quantityDelta,
        public ?int $expectedQty = null,
        public ?int $countedQty = null
    ) {
    }

    /**
     * Erzeugt eine typsichere Instanz aus einer gejointen Journal-Datenbankzeile.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $bookingType = BookingType::tryFrom((string) ($row['booking_type'] ?? '')) ?? BookingType::ZUGANG;

        return new self(
            entryId: (int) $row['entry_id'],
            bookingId: (int) $row['booking_id'],
            bookingType: $bookingType,
            referenceNote: self::normalizeNullableString($row['reference_note'] ?? null),
            bookedAt: (string) ($row['booked_at'] ?? ''),
            chestId: (int) $row['chest_id'],
            chestName: (string) $row['chest_name'],
            itemId: (int) $row['item_id'],
            itemName: (string) $row['item_name'],
            quantityDelta: (int) $row['quantity_delta'],
            expectedQty: $row['expected_qty'] !== null ? (int) $row['expected_qty'] : null,
            countedQty: $row['counted_qty'] !== null ? (int) $row['counted_qty'] : null,
        );
    }

    /**
     * Formatiert das Mengen-Delta lesbar (+12, -5 oder ±0 bei bestätigter Inventur).
     */
    public function formattedDelta(): string
    {
        if ($this->quantityDelta > 0) {
            return '+' . number_format($this->quantityDelta, 0, ',', '.');
        }

        if ($this->quantityDelta < 0) {
            return '-' . number_format(abs($this->quantityDelta), 0, ',', '.');
        }

        return '±0';
    }

    /**
     * Liefert die passende semantische CSS-Klasse für die Delta-Spalte.
     */
    public function deltaCssClass(): string
    {
        return match (true) {
            $this->quantityDelta > 0 => 'delta-positive',
            $this->quantityDelta < 0 => 'delta-negative',
            default                  => 'delta-neutral',
        };
    }

    /**
     * Liefert bei Inventurbuchungen den kompakten Soll/Ist-Nachweis (z. B. "Soll 20 → Ist 17").
     */
    public function inventoryDetail(): ?string
    {
        if ($this->expectedQty === null || $this->countedQty === null) {
            return null;
        }

        return sprintf(
            'Soll %s → Ist %s',
            number_format($this->expectedQty, 0, ',', '.'),
            number_format($this->countedQty, 0, ',', '.')
        );
    }

    /**
     * Formatiert den Buchungszeitpunkt kompakt im deutschen Format (TT.MM.JJJJ HH:MM).
     */
    public function formattedBookedAt(): string
    {
        if ($this->bookedAt === '') {
            return '–';
        }

        $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $this->bookedAt);

        return $parsed instanceof DateTimeImmutable
            ? $parsed->format('d.m.Y H:i')
            : $this->bookedAt;
    }

    private static function normalizeNullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}