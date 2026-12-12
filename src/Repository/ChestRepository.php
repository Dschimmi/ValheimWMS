<?php

declare(strict_types=1);

namespace ValheimWms\Repository;

use ValheimWms\Core\Database;
use ValheimWms\Model\Chest;
use ValheimWms\Model\ChestType;
use ValheimWms\Model\StorageType\AbstractStorageType;
use ValheimWms\Model\StorageType\StandardStorageType;

/**
 * Datenbank-Repository für Lagerplätze (`chests`) inklusive Live-Belegung aus `chest_stocks`.
 */
final class ChestRepository
{
    private const BASE_SELECT_SQL = <<<'SQL'
        SELECT
            c.`id`,
            c.`code`,
            c.`name`,
            c.`location`,
            c.`chest_type`,
            c.`storage_type`,
            c.`chest_count`,
            c.`slot_capacity`,
            c.`notes`,
            c.`is_active`,
            c.`created_at`,
            c.`updated_at`,
            COUNT(CASE WHEN cs.`quantity` > 0 THEN 1 END) AS `item_positions`,
            COALESCE(SUM(cs.`quantity`), 0) AS `total_units`,
            COALESCE(
                SUM(
                    CASE
                        WHEN cs.`quantity` > 0 THEN CEIL(cs.`quantity` / GREATEST(COALESCE(i.`stack_size`, 1), 1))
                        ELSE 0
                    END
                ),
                0
            ) AS `used_slots`,
            MAX(cs.`last_inventory_at`) AS `last_inventory_at`
        FROM `chests` c
        LEFT JOIN `chest_stocks` cs ON cs.`chest_id` = c.`id`
        LEFT JOIN `items` i         ON i.`id` = cs.`item_id`
    SQL;

    private const BASE_GROUP_BY_SQL = <<<'SQL'
        GROUP BY
            c.`id`,
            c.`code`,
            c.`name`,
            c.`location`,
            c.`chest_type`,
            c.`storage_type`,
            c.`chest_count`,
            c.`slot_capacity`,
            c.`notes`,
            c.`is_active`,
            c.`created_at`,
            c.`updated_at`
    SQL;

    public function __construct(
        private readonly Database $db
    ) {
    }

    /**
     * Lädt alle Lagerplätze (optional inkl. deaktivierter und optional nach Standort gefiltert).
     *
     * Hinweis: Die intelligente Suche und Natural-Sort-Sortierung erfolgt zentral
     * im SmartSearchService.
     *
     * @return list<Chest>
     */
    public function findAll(bool $includeInactive = false, ?string $location = null): array
    {
        $conditions = [];
        $params = [];

        if (!$includeInactive) {
            $conditions[] = 'c.`is_active` = 1';
        }

        if ($location !== null) {
            $trimmedLocation = trim($location);
            if ($trimmedLocation === '') {
                $conditions[] = '(c.`location` IS NULL OR c.`location` = \'\')';
            } else {
                $conditions[] = 'c.`location` = :location';
                $params['location'] = $trimmedLocation;
            }
        }

        $whereSql = $conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '';
        $sql = self::BASE_SELECT_SQL . $whereSql . ' ' . self::BASE_GROUP_BY_SQL . ' ORDER BY c.`name` ASC';

        $rows = $this->db->fetchAll($sql, $params);

        $chests = [];
        foreach ($rows as $row) {
            $chests[] = Chest::fromRow($row);
        }

        return $chests;
    }

    /**
     * Lädt einen einzelnen Lagerplatz anhand seiner ID inklusive aktueller Belegung.
     */
    public function findById(int $id): ?Chest
    {
        $sql = self::BASE_SELECT_SQL . ' WHERE c.`id` = :id ' . self::BASE_GROUP_BY_SQL . ' LIMIT 1';
        $row = $this->db->fetchOne($sql, ['id' => $id]);

        return $row !== null ? Chest::fromRow($row) : null;
    }

    /**
     * Liefert alle vorhandenen, eindeutigen Standorte für die Filterleiste.
     *
     * @return list<string>
     */
    public function findDistinctLocations(bool $includeInactive = false): array
    {
        $activeFilter = $includeInactive ? '' : ' AND `is_active` = 1';
        $rows = $this->db->fetchAll(
            'SELECT DISTINCT `location`
             FROM `chests`
             WHERE `location` IS NOT NULL AND `location` <> \'\'' . $activeFilter . '
             ORDER BY `location` ASC'
        );

        $locations = [];
        foreach ($rows as $row) {
            $value = trim((string) $row['location']);
            if ($value !== '') {
                $locations[] = $value;
            }
        }

        return $locations;
    }

    /**
     * Prüft, ob ein Lagerplatzname bereits vergeben ist (`uq_chests_name`).
     */
    public function nameExists(string $name, ?int $excludeId = null): bool
    {
        $params = ['name' => trim($name)];
        $sql = 'SELECT 1 FROM `chests` WHERE `name` = :name';

        if ($excludeId !== null) {
            $sql .= ' AND `id` <> :exclude_id';
            $params['exclude_id'] = $excludeId;
        }

        $sql .= ' LIMIT 1';

        return $this->db->fetchColumn($sql, $params) !== false;
    }

    /**
     * Prüft, ob ein optionales Kurzzeichen bereits vergeben ist (`uq_chests_code`).
     */
    public function codeExists(string $code, ?int $excludeId = null): bool
    {
        $trimmed = trim($code);
        if ($trimmed === '') {
            return false;
        }

        $params = ['code' => $trimmed];
        $sql = 'SELECT 1 FROM `chests` WHERE `code` = :code';

        if ($excludeId !== null) {
            $sql .= ' AND `id` <> :exclude_id';
            $params['exclude_id'] = $excludeId;
        }

        $sql .= ' LIMIT 1';

        return $this->db->fetchColumn($sql, $params) !== false;
    }

    /**
     * Prüft, ob an einem Lagerplatz aktuell noch Items mit positivem Bestand liegen.
     */
    public function hasPositiveStock(int $id): bool
    {
        $found = $this->db->fetchColumn(
            'SELECT 1 FROM `chest_stocks` WHERE `chest_id` = :id AND `quantity` > 0 LIMIT 1',
            ['id' => $id]
        );

        return $found !== false;
    }

    /**
     * Legt einen neuen Lagerplatz an und gibt dessen neue ID zurück.
     */
    public function create(
        string $name,
        ?string $code,
        ?string $location,
        ChestType $chestType,
        int $chestCount,
        int $slotCapacity,
        ?string $notes,
        ?AbstractStorageType $storageType = null
    ): int {
        $this->db->execute(
            'INSERT INTO `chests`
                (`name`, `code`, `location`, `chest_type`, `storage_type`, `chest_count`, `slot_capacity`, `notes`, `is_active`)
             VALUES
                (:name, :code, :location, :chest_type, :storage_type, :chest_count, :slot_capacity, :notes, 1)',
            [
                'name'          => trim($name),
                'code'          => $this->normalizeOptionalString($code),
                'location'      => $this->normalizeOptionalString($location),
                'chest_type'    => $chestType->value,
                'storage_type'  => $storageType !== null ? $storageType->id() : StandardStorageType::ID,
                'chest_count'   => max(1, $chestCount),
                'slot_capacity' => max(1, $slotCapacity),
                'notes'         => $this->normalizeOptionalString($notes),
            ]
        );

        return $this->db->lastInsertId();
    }

    /**
     * Aktualisiert die Stammdaten eines bestehenden Lagerplatzes.
     */
    public function update(
        int $id,
        string $name,
        ?string $code,
        ?string $location,
        ChestType $chestType,
        int $chestCount,
        int $slotCapacity,
        ?string $notes,
        ?AbstractStorageType $storageType = null
    ): void {
        $this->db->execute(
            'UPDATE `chests`
             SET `name`          = :name,
                 `code`          = :code,
                 `location`      = :location,
                 `chest_type`    = :chest_type,
                 `storage_type`  = :storage_type,
                 `chest_count`   = :chest_count,
                 `slot_capacity` = :slot_capacity,
                 `notes`         = :notes
             WHERE `id` = :id',
            [
                'id'            => $id,
                'name'          => trim($name),
                'code'          => $this->normalizeOptionalString($code),
                'location'      => $this->normalizeOptionalString($location),
                'chest_type'    => $chestType->value,
                'storage_type'  => $storageType !== null ? $storageType->id() : StandardStorageType::ID,
                'chest_count'   => max(1, $chestCount),
                'slot_capacity' => max(1, $slotCapacity),
                'notes'         => $this->normalizeOptionalString($notes),
            ]
        );
    }

    /**
     * Aktiviert oder deaktiviert einen Lagerplatz (kein Hard-Delete wegen Buchungshistorie).
     */
    public function setActive(int $id, bool $isActive): void
    {
        $this->db->execute(
            'UPDATE `chests` SET `is_active` = :is_active WHERE `id` = :id',
            [
                'id'        => $id,
                'is_active' => $isActive ? 1 : 0,
            ]
        );
    }

    /**
     * Lädt alle aktuell in einem Lagerplatz liegenden Items (Bestand > 0) direkt aus `v_chest_stock`.
     *
     * @return list<array{
     *     itemId: int,
     *     itemName: string,
     *     itemCategory: string,
     *     stackSize: int,
     *     stockQty: int,
     *     lastInventoryAt: ?string,
     *     lastMovementAt: string
     * }>
     */
    public function findStockItemsByChestId(int $chestId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT
                `item_id`,
                `item_name`,
                `item_category`,
                `item_stack_size`,
                `stock_qty`,
                `last_inventory_at`,
                `last_movement_at`
             FROM `v_chest_stock`
             WHERE `chest_id` = :chest_id
             ORDER BY `item_name` ASC',
            ['chest_id' => $chestId]
        );

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'itemId'          => (int) $row['item_id'],
                'itemName'        => (string) $row['item_name'],
                'itemCategory'    => (string) $row['item_category'],
                'stackSize'       => max(1, (int) $row['item_stack_size']),
                'stockQty'        => (int) $row['stock_qty'],
                'lastInventoryAt' => $row['last_inventory_at'] !== null ? (string) $row['last_inventory_at'] : null,
                'lastMovementAt'  => (string) $row['last_movement_at'],
            ];
        }

        return $result;
    }

    private function normalizeOptionalString(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}