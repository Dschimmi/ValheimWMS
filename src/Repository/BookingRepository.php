<?php

declare(strict_types=1);

namespace ValheimWms\Repository;

use ValheimWms\Core\Database;
use ValheimWms\Model\BookingJournalEntry;
use ValheimWms\Model\BookingType;

/**
 * Datenbank-Repository für das Buchungsjournal (`bookings`, `booking_entries`)
 * sowie Kisten-/Item-Kontoauszüge und Kontenabstimmung (ADR-0001).
 */
final class BookingRepository
{
    public function __construct(
        private readonly Database $db
    ) {
    }

    /**
     * Legt einen neuen Buchungskopf (Beleg) an und gibt dessen `booking_id` zurück.
     *
     * Darf fachlich ausschließlich innerhalb einer Transaktion im `InventoryService`
     * aufgerufen werden.
     */
    public function insertBookingHeader(BookingType $type, ?string $referenceNote = null): int
    {
        $this->db->execute(
            'INSERT INTO `bookings` (`booking_type`, `reference_note`)
             VALUES (:booking_type, :reference_note)',
            [
                'booking_type'   => $type->value,
                'reference_note' => $this->normalizeOptionalString($referenceNote),
            ]
        );

        return $this->db->lastInsertId();
    }

    /**
     * Schreibt eine einzelne Kontobewegung (Buchungszeile) zu einem bestehenden Beleg.
     *
     * Darf fachlich ausschließlich innerhalb einer Transaktion im `InventoryService`
     * aufgerufen werden.
     */
    public function insertBookingEntry(
        int $bookingId,
        int $chestId,
        int $itemId,
        int $quantityDelta,
        ?int $expectedQty = null,
        ?int $countedQty = null
    ): int {
        $this->db->execute(
            'INSERT INTO `booking_entries`
                (`booking_id`, `chest_id`, `item_id`, `quantity_delta`, `expected_qty`, `counted_qty`)
             VALUES
                (:booking_id, :chest_id, :item_id, :quantity_delta, :expected_qty, :counted_qty)',
            [
                'booking_id'     => $bookingId,
                'chest_id'       => $chestId,
                'item_id'        => $itemId,
                'quantity_delta' => $quantityDelta,
                'expected_qty'   => $expectedQty,
                'counted_qty'    => $countedQty,
            ]
        );

        return $this->db->lastInsertId();
    }

    /**
     * Lädt paginierte Zeilen aus dem Buchungsjournal (optional gefiltert nach Typ, Lagerplatz, Item).
     *
     * @return list<BookingJournalEntry>
     */
    public function findJournal(
        int $limit = 30,
        int $offset = 0,
        ?BookingType $type = null,
        ?int $chestId = null,
        ?int $itemId = null
    ): array {
        $safeLimit = max(1, min(200, $limit));
        $safeOffset = max(0, $offset);

        ['whereSql' => $whereSql, 'params' => $params] = $this->buildFilterClause($type, $chestId, $itemId);
        $params['limit'] = $safeLimit;
        $params['offset'] = $safeOffset;

        $sql = <<<'SQL'
            SELECT
                be.`id` AS `entry_id`,
                be.`booking_id` AS `booking_id`,
                b.`booking_type` AS `booking_type`,
                b.`reference_note` AS `reference_note`,
                b.`booked_at` AS `booked_at`,
                be.`chest_id` AS `chest_id`,
                c.`name` AS `chest_name`,
                be.`item_id` AS `item_id`,
                i.`name` AS `item_name`,
                be.`quantity_delta` AS `quantity_delta`,
                be.`expected_qty` AS `expected_qty`,
                be.`counted_qty` AS `counted_qty`
            FROM `booking_entries` be
            INNER JOIN `bookings` b ON b.`id` = be.`booking_id`
            INNER JOIN `chests` c   ON c.`id` = be.`chest_id`
            INNER JOIN `items` i    ON i.`id` = be.`item_id`
        SQL;

        $sql .= $whereSql . ' ORDER BY b.`booked_at` DESC, be.`booking_id` DESC, be.`id` DESC LIMIT :limit OFFSET :offset';

        $rows = $this->db->fetchAll($sql, $params);

        $entries = [];
        foreach ($rows as $row) {
            $entries[] = BookingJournalEntry::fromRow($row);
        }

        return $entries;
    }

    /**
     * Zählt die Gesamtanzahl der Journalzeilen für die aktuelle Filterkombination (Pagination).
     */
    public function countJournal(
        ?BookingType $type = null,
        ?int $chestId = null,
        ?int $itemId = null
    ): int {
        ['whereSql' => $whereSql, 'params' => $params] = $this->buildFilterClause($type, $chestId, $itemId);

        $sql = 'SELECT COUNT(*) FROM `booking_entries` be INNER JOIN `bookings` b ON b.`id` = be.`booking_id`' . $whereSql;

        return (int) $this->db->fetchColumn($sql, $params);
    }

    /**
     * Liefert die jüngsten Buchungszeilen (z. B. für kompakte Übersichten).
     *
     * @return list<BookingJournalEntry>
     */
    public function findRecent(int $limit = 10): array
    {
        return $this->findJournal($limit, 0);
    }

    /**
     * ERP-Kontenabstimmung (ADR-0001): Prüft, ob Saldentabelle (`chest_stocks`) und
     * Buchungsjournal (`SUM(booking_entries.quantity_delta)`) irgendwo voneinander abweichen.
     *
     * Eine leere Liste bedeutet 100 % mathematische Konsistenz.
     *
     * @return list<array{
     *     chestId: int,
     *     chestName: string,
     *     itemId: int,
     *     itemName: string,
     *     stockQty: int,
     *     journalQty: int
     * }>
     */
    public function findReconciliationDiscrepancies(): array
    {
        $sql = <<<'SQL'
            SELECT
                pairs.`chest_id`,
                c.`name` AS `chest_name`,
                pairs.`item_id`,
                i.`name` AS `item_name`,
                COALESCE(cs.`quantity`, 0) AS `stock_qty`,
                CAST(COALESCE(journal.`journal_sum`, 0) AS SIGNED) AS `journal_qty`
            FROM (
                SELECT `chest_id`, `item_id` FROM `chest_stocks`
                UNION
                SELECT `chest_id`, `item_id` FROM `booking_entries`
            ) pairs
            INNER JOIN `chests` c ON c.`id` = pairs.`chest_id`
            INNER JOIN `items` i  ON i.`id` = pairs.`item_id`
            LEFT JOIN `chest_stocks` cs
                ON cs.`chest_id` = pairs.`chest_id` AND cs.`item_id` = pairs.`item_id`
            LEFT JOIN (
                SELECT `chest_id`, `item_id`, SUM(`quantity_delta`) AS `journal_sum`
                FROM `booking_entries`
                GROUP BY `chest_id`, `item_id`
            ) journal
                ON journal.`chest_id` = pairs.`chest_id` AND journal.`item_id` = pairs.`item_id`
            WHERE COALESCE(cs.`quantity`, 0) <> COALESCE(journal.`journal_sum`, 0)
            ORDER BY c.`name` ASC, i.`name` ASC
        SQL;

        $rows = $this->db->fetchAll($sql);

        $discrepancies = [];
        foreach ($rows as $row) {
            $discrepancies[] = [
                'chestId'    => (int) $row['chest_id'],
                'chestName'  => (string) $row['chest_name'],
                'itemId'     => (int) $row['item_id'],
                'itemName'   => (string) $row['item_name'],
                'stockQty'   => (int) $row['stock_qty'],
                'journalQty' => (int) $row['journal_qty'],
            ];
        }

        return $discrepancies;
    }

    /**
     * Erzeugt WHERE-Klausel und Parameter gemeinsam für `findJournal()` und `countJournal()`.
     *
     * @return array{whereSql: string, params: array<string, int|string>}
     */
    private function buildFilterClause(?BookingType $type, ?int $chestId, ?int $itemId): array
    {
        $conditions = [];
        $params = [];

        if ($type !== null) {
            $conditions[] = 'b.`booking_type` = :booking_type';
            $params['booking_type'] = $type->value;
        }

        if ($chestId !== null && $chestId > 0) {
            $conditions[] = 'be.`chest_id` = :chest_id';
            $params['chest_id'] = $chestId;
        }

        if ($itemId !== null && $itemId > 0) {
            $conditions[] = 'be.`item_id` = :item_id';
            $params['item_id'] = $itemId;
        }

        $whereSql = $conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '';

        return [
            'whereSql' => $whereSql,
            'params'   => $params,
        ];
    }

    private function normalizeOptionalString(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, 255, 'UTF-8');
    }
}