<?php

declare(strict_types=1);

namespace ValheimWms\Repository;

use ValheimWms\Core\Database;
use ValheimWms\Model\Item;
use ValheimWms\Model\ItemCategory;
use ValheimWms\Model\StorageType\StorageTypeRegistry;

/**
 * Datenbank-Repository für Items (`items`) inklusive Gesamtbestand, Bestandsgrenzen und Fundorten.
 */
final class ItemRepository
{
    private const BASE_GROUP_BY_SQL = <<<'SQL'
        GROUP BY
            i.`id`,
            i.`name`,
            i.`category`,
            i.`stack_size`,
            i.`min_stock`,
            i.`max_stock`,
            i.`notes`,
            i.`is_active`,
            i.`created_at`,
            i.`updated_at`
    SQL;

    public function __construct(
        private readonly Database $db
    ) {
    }

    /**
     * Lädt alle Items (optional inkl. deaktivierter, nach Kategorie gefiltert und mit Fundorten).
     *
     * Hinweis: Die intelligente Suche und Natural-Sort-Sortierung erfolgt zentral
     * im SmartSearchService.
     *
     * @return list<Item>
     */
    public function findAll(
        bool $includeInactive = false,
        ?ItemCategory $category = null,
        bool $withLocations = true
    ): array {
        $conditions = [];
        $params = [];

        if (!$includeInactive) {
            $conditions[] = 'i.`is_active` = 1';
        }

        if ($category !== null) {
            $conditions[] = 'i.`category` = :category';
            $params['category'] = $category->value;
        }

        $whereSql = $conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '';
        $sql = $this->buildBaseSelectSql() . $whereSql . ' ' . self::BASE_GROUP_BY_SQL . ' ORDER BY i.`name` ASC';

        $rows = $this->db->fetchAll($sql, $params);

        $items = [];
        foreach ($rows as $row) {
            $items[] = Item::fromRow($row);
        }

        return $withLocations ? $this->attachLocations($items) : $items;
    }

    /**
     * Lädt ein einzelnes Item anhand seiner ID inklusive Gesamtbestand und optionaler Fundorte.
     */
    public function findById(int $id, bool $withLocations = true): ?Item
    {
        $sql = $this->buildBaseSelectSql() . ' WHERE i.`id` = :id ' . self::BASE_GROUP_BY_SQL . ' LIMIT 1';
        $row = $this->db->fetchOne($sql, ['id' => $id]);

        if ($row === null) {
            return null;
        }

        $item = Item::fromRow($row);

        if (!$withLocations || $item->totalQty <= 0) {
            return $item;
        }

        $hydrated = $this->attachLocations([$item]);

        return $hydrated[0];
    }

    /**
     * Prüft, ob ein Item-Name bereits vergeben ist (`uq_items_name`).
     */
    public function nameExists(string $name, ?int $excludeId = null): bool
    {
        $params = ['name' => trim($name)];
        $sql = 'SELECT 1 FROM `items` WHERE `name` = :name';

        if ($excludeId !== null) {
            $sql .= ' AND `id` <> :exclude_id';
            $params['exclude_id'] = $excludeId;
        }

        $sql .= ' LIMIT 1';

        return $this->db->fetchColumn($sql, $params) !== false;
    }

    /**
     * Prüft, ob für ein Item aktuell noch positiver Lagerbestand in irgendeiner Kiste existiert.
     */
    public function hasPositiveStock(int $id): bool
    {
        $found = $this->db->fetchColumn(
            'SELECT 1 FROM `chest_stocks` WHERE `item_id` = :id AND `quantity` > 0 LIMIT 1',
            ['id' => $id]
        );

        return $found !== false;
    }

    /**
     * Legt ein neues Item an und gibt dessen neue ID zurück.
     */
    public function create(
        string $name,
        ItemCategory $category,
        int $stackSize,
        ?string $notes,
        ?int $minStock = null,
        ?int $maxStock = null
    ): int {
        $this->db->execute(
            'INSERT INTO `items` (`name`, `category`, `stack_size`, `min_stock`, `max_stock`, `notes`, `is_active`)
             VALUES (:name, :category, :stack_size, :min_stock, :max_stock, :notes, 1)',
            [
                'name'       => trim($name),
                'category'   => $category->value,
                'stack_size' => max(1, $stackSize),
                'min_stock'  => $minStock !== null ? max(0, $minStock) : null,
                'max_stock'  => $maxStock !== null ? max(0, $maxStock) : null,
                'notes'      => $this->normalizeOptionalString($notes),
            ]
        );

        return $this->db->lastInsertId();
    }

    /**
     * Aktualisiert die Stammdaten eines bestehenden Items.
     *
     * Bei `$updateStockLimits = false` (z. B. Online-Importer) bleiben gepflegte
     * `min_stock`-/`max_stock`-Grenzen unangetastet.
     */
    public function update(
        int $id,
        string $name,
        ItemCategory $category,
        int $stackSize,
        ?string $notes,
        ?int $minStock = null,
        ?int $maxStock = null,
        bool $updateStockLimits = false
    ): void {
        if ($updateStockLimits) {
            $this->db->execute(
                'UPDATE `items`
                 SET `name`       = :name,
                     `category`   = :category,
                     `stack_size` = :stack_size,
                     `min_stock`  = :min_stock,
                     `max_stock`  = :max_stock,
                     `notes`      = :notes
                 WHERE `id` = :id',
                [
                    'id'         => $id,
                    'name'       => trim($name),
                    'category'   => $category->value,
                    'stack_size' => max(1, $stackSize),
                    'min_stock'  => $minStock !== null ? max(0, $minStock) : null,
                    'max_stock'  => $maxStock !== null ? max(0, $maxStock) : null,
                    'notes'      => $this->normalizeOptionalString($notes),
                ]
            );
            return;
        }

        $this->db->execute(
            'UPDATE `items`
             SET `name`       = :name,
                 `category`   = :category,
                 `stack_size` = :stack_size,
                 `notes`      = :notes
             WHERE `id` = :id',
            [
                'id'         => $id,
                'name'       => trim($name),
                'category'   => $category->value,
                'stack_size' => max(1, $stackSize),
                'notes'      => $this->normalizeOptionalString($notes),
            ]
        );
    }

    /**
     * Aktiviert oder deaktiviert ein Item (kein Hard-Delete wegen Buchungs- und Rezept-Referenzen).
     */
    public function setActive(int $id, bool $isActive): void
    {
        $this->db->execute(
            'UPDATE `items` SET `is_active` = :is_active WHERE `id` = :id',
            [
                'id'        => $id,
                'is_active' => $isActive ? 1 : 0,
            ]
        );
    }

    /**
     * Lädt die detaillierte Bestandsverteilung eines einzelnen Items über alle Lagerplätze.
     *
     * @return list<array{
     *     chestId: int,
     *     chestName: string,
     *     chestCode: ?string,
     *     chestLocation: ?string,
     *     chestIsActive: bool,
     *     stockQty: int,
     *     lastInventoryAt: ?string,
     *     lastMovementAt: string
     * }>
     */
    public function findStockLocationsByItemId(int $itemId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT
                `chest_id`,
                `chest_name`,
                `chest_code`,
                `chest_location`,
                `chest_is_active`,
                `stock_qty`,
                `last_inventory_at`,
                `last_movement_at`
             FROM `v_chest_stock`
             WHERE `item_id` = :item_id
             ORDER BY `stock_qty` DESC, `chest_name` ASC',
            ['item_id' => $itemId]
        );

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'chestId'         => (int) $row['chest_id'],
                'chestName'       => (string) $row['chest_name'],
                'chestCode'       => $row['chest_code'] !== null ? (string) $row['chest_code'] : null,
                'chestLocation'   => $row['chest_location'] !== null ? (string) $row['chest_location'] : null,
                'chestIsActive'   => (bool) $row['chest_is_active'],
                'stockQty'        => (int) $row['stock_qty'],
                'lastInventoryAt' => $row['last_inventory_at'] !== null ? (string) $row['last_inventory_at'] : null,
                'lastMovementAt'  => (string) $row['last_movement_at'],
            ];
        }

        return $result;
    }

    /**
     * Lädt alle Fundorte der übergebenen Items in einer einzigen SQL-Abfrage (N+1-frei).
     *
     * @param list<Item> $items
     * @return list<Item>
     */
    private function attachLocations(array $items): array
    {
        $itemIds = [];
        foreach ($items as $item) {
            if ($item->totalQty > 0) {
                $itemIds[] = $item->id;
            }
        }

        if ($itemIds === []) {
            return $items;
        }

        $placeholders = implode(', ', array_fill(0, count($itemIds), '?'));
        $rows = $this->db->fetchAll(
            'SELECT `item_id`, `chest_id`, `chest_name`, `stock_qty`
             FROM `v_chest_stock`
             WHERE `item_id` IN (' . $placeholders . ')
             ORDER BY `stock_qty` DESC, `chest_name` ASC',
            $itemIds
        );

        /** @var array<int, list<array{chestId: int, chestName: string, quantity: int}>> $grouped */
        $grouped = [];
        foreach ($rows as $row) {
            $itemId = (int) $row['item_id'];
            $grouped[$itemId][] = [
                'chestId'   => (int) $row['chest_id'],
                'chestName' => (string) $row['chest_name'],
                'quantity'  => (int) $row['stock_qty'],
            ];
        }

        $hydrated = [];
        foreach ($items as $item) {
            $locations = $grouped[$item->id] ?? [];
            $hydrated[] = $locations !== [] ? $item->withLocations($locations) : $item;
        }

        return $hydrated;
    }

    /**
     * Erzeugt das Basis-SELECT inklusive dynamischer `regular_qty`-Summe über `StorageTypeRegistry::stockLimitIds()`.
     */
    private function buildBaseSelectSql(): string
    {
        $limitIds = StorageTypeRegistry::stockLimitIds();
        $regularExpr = $limitIds !== []
            ? sprintf(
                'COALESCE(SUM(CASE WHEN c.`is_active` = 1 AND c.`storage_type` IN (%s) THEN cs.`quantity` ELSE 0 END), 0)',
                implode(', ', $limitIds)
            )
            : '0';

        return <<<SQL
            SELECT
                i.`id`,
                i.`name`,
                i.`category`,
                i.`stack_size`,
                i.`min_stock`,
                i.`max_stock`,
                i.`notes`,
                i.`is_active`,
                i.`created_at`,
                i.`updated_at`,
                COALESCE(SUM(cs.`quantity`), 0) AS `total_qty`,
                {$regularExpr} AS `regular_qty`,
                COUNT(CASE WHEN cs.`quantity` > 0 THEN 1 END) AS `chest_count`
            FROM `items` i
            LEFT JOIN `chest_stocks` cs ON cs.`item_id` = i.`id`
            LEFT JOIN `chests` c        ON c.`id` = cs.`chest_id`
        SQL;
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