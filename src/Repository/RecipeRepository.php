<?php

declare(strict_types=1);

namespace ValheimWms\Repository;

use ValheimWms\Core\Database;
use ValheimWms\Model\Recipe;
use ValheimWms\Model\RecipeIngredient;
use ValheimWms\Model\RecipeType;
use ValheimWms\Model\StorageType\StorageTypeRegistry;

/**
 * Datenbank-Repository für Rezepte (`recipes`), Zutaten (`recipe_ingredients`)
 * und Herstellungsstationen (`crafting_stations`).
 */
final class RecipeRepository
{
    private const BASE_SELECT_SQL = <<<'SQL'
        SELECT
            r.`id`,
            r.`name`,
            r.`recipe_type`,
            r.`station_id`,
            cs.`name` AS `station_name`,
            r.`station_level`,
            r.`output_item_id`,
            oi.`name` AS `output_item_name`,
            r.`output_quantity`,
            r.`notes`,
            r.`is_active`,
            r.`created_at`,
            r.`updated_at`
        FROM `recipes` r
        LEFT JOIN `crafting_stations` cs ON cs.`id` = r.`station_id`
        LEFT JOIN `items` oi             ON oi.`id` = r.`output_item_id`
    SQL;

    public function __construct(
        private readonly Database $db
    ) {
    }

    /**
     * Lädt alle Rezepte (optional inkl. deaktivierter, nach Typ/Station gefiltert und inkl. Zutaten/Beständen).
     *
     * @return list<Recipe>
     */
    public function findAll(
        bool $includeInactive = false,
        ?RecipeType $type = null,
        ?int $stationId = null,
        bool $withIngredients = true
    ): array {
        $conditions = [];
        $params = [];

        if (!$includeInactive) {
            $conditions[] = 'r.`is_active` = 1';
        }

        if ($type !== null) {
            $conditions[] = 'r.`recipe_type` = :recipe_type';
            $params['recipe_type'] = $type->value;
        }

        if ($stationId !== null && $stationId > 0) {
            $conditions[] = 'r.`station_id` = :station_id';
            $params['station_id'] = $stationId;
        }

        $whereSql = $conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '';
        $sql = self::BASE_SELECT_SQL . $whereSql . ' ORDER BY r.`name` ASC';

        $rows = $this->db->fetchAll($sql, $params);

        $recipes = [];
        foreach ($rows as $row) {
            $recipes[] = Recipe::fromRow($row);
        }

        return $withIngredients ? $this->attachIngredients($recipes) : $recipes;
    }

    /**
     * Lädt ein einzelnes Rezept anhand seiner ID (optional inklusive Zutaten & Kistenbeständen).
     */
    public function findById(int $id, bool $withIngredients = true): ?Recipe
    {
        $sql = self::BASE_SELECT_SQL . ' WHERE r.`id` = :id LIMIT 1';
        $row = $this->db->fetchOne($sql, ['id' => $id]);

        if ($row === null) {
            return null;
        }

        $recipe = Recipe::fromRow($row);

        if (!$withIngredients) {
            return $recipe;
        }

        $hydrated = $this->attachIngredients([$recipe]);

        return $hydrated[0];
    }

    /**
     * Lädt alle Rezepte, in denen ein bestimmtes Item als Zutat vorkommt.
     *
     * @return list<Recipe>
     */
    public function findByIngredientItemId(int $itemId, bool $includeInactive = false): array
    {
        $activeFilter = $includeInactive ? '' : ' AND r.`is_active` = 1';
        $sql = self::BASE_SELECT_SQL
            . ' INNER JOIN `recipe_ingredients` ri_filter ON ri_filter.`recipe_id` = r.`id`'
            . ' WHERE ri_filter.`item_id` = :item_id' . $activeFilter
            . ' ORDER BY r.`name` ASC';

        $rows = $this->db->fetchAll($sql, ['item_id' => $itemId]);

        $recipes = [];
        foreach ($rows as $row) {
            $recipes[] = Recipe::fromRow($row);
        }

        return $this->attachIngredients($recipes);
    }

    /**
     * Liefert alle konfigurierten Herstellungsstationen sortiert nach `sort_order`.
     *
     * @return list<array{id: int, name: string}>
     */
    public function findAllStations(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT `id`, `name` FROM `crafting_stations` ORDER BY `sort_order` ASC, `name` ASC'
        );

        $stations = [];
        foreach ($rows as $row) {
            $stations[] = [
                'id'   => (int) $row['id'],
                'name' => (string) $row['name'],
            ];
        }

        return $stations;
    }

    /**
     * Prüft, ob eine Stations-ID in `crafting_stations` existiert.
     */
    public function stationExists(int $stationId): bool
    {
        return $this->db->fetchColumn(
            'SELECT 1 FROM `crafting_stations` WHERE `id` = :id LIMIT 1',
            ['id' => $stationId]
        ) !== false;
    }

    /**
     * Prüft, ob ein Rezeptname bereits vergeben ist (`uq_recipes_name`).
     */
    public function nameExists(string $name, ?int $excludeId = null): bool
    {
        $params = ['name' => trim($name)];
        $sql = 'SELECT 1 FROM `recipes` WHERE `name` = :name';

        if ($excludeId !== null) {
            $sql .= ' AND `id` <> :exclude_id';
            $params['exclude_id'] = $excludeId;
        }

        $sql .= ' LIMIT 1';

        return $this->db->fetchColumn($sql, $params) !== false;
    }

    /**
     * Legt ein neues Rezept inklusive seiner Zutatenliste atomar in einer Transaktion an.
     *
     * @param array<int, int> $ingredientsByItemId Zuordnung `item_id => quantity (> 0)`
     */
    public function create(
        string $name,
        RecipeType $recipeType,
        ?int $stationId,
        int $stationLevel,
        ?int $outputItemId,
        int $outputQuantity,
        ?string $notes,
        array $ingredientsByItemId
    ): int {
        /** @var int $recipeId */
        $recipeId = $this->db->transaction(
            function () use (
                $name,
                $recipeType,
                $stationId,
                $stationLevel,
                $outputItemId,
                $outputQuantity,
                $notes,
                $ingredientsByItemId
            ): int {
                $this->db->execute(
                    'INSERT INTO `recipes`
                        (`name`, `recipe_type`, `station_id`, `station_level`,
                         `output_item_id`, `output_quantity`, `notes`, `is_active`)
                     VALUES
                        (:name, :recipe_type, :station_id, :station_level,
                         :output_item_id, :output_quantity, :notes, 1)',
                    [
                        'name'            => trim($name),
                        'recipe_type'     => $recipeType->value,
                        'station_id'      => $stationId,
                        'station_level'   => max(1, $stationLevel),
                        'output_item_id'  => $outputItemId,
                        'output_quantity' => max(1, $outputQuantity),
                        'notes'           => $this->normalizeOptionalString($notes),
                    ]
                );

                $newId = $this->db->lastInsertId();
                $this->replaceIngredients($newId, $ingredientsByItemId);

                return $newId;
            }
        );

        return $recipeId;
    }

    /**
     * Aktualisiert ein bestehendes Rezept samt Zutatenliste atomar in einer Transaktion.
     *
     * @param array<int, int> $ingredientsByItemId Zuordnung `item_id => quantity (> 0)`
     */
    public function update(
        int $id,
        string $name,
        RecipeType $recipeType,
        ?int $stationId,
        int $stationLevel,
        ?int $outputItemId,
        int $outputQuantity,
        ?string $notes,
        array $ingredientsByItemId
    ): void {
        $this->db->transaction(
            function () use (
                $id,
                $name,
                $recipeType,
                $stationId,
                $stationLevel,
                $outputItemId,
                $outputQuantity,
                $notes,
                $ingredientsByItemId
            ): void {
                $this->db->execute(
                    'UPDATE `recipes`
                     SET `name`            = :name,
                         `recipe_type`     = :recipe_type,
                         `station_id`      = :station_id,
                         `station_level`   = :station_level,
                         `output_item_id`  = :output_item_id,
                         `output_quantity` = :output_quantity,
                         `notes`           = :notes
                     WHERE `id` = :id',
                    [
                        'id'              => $id,
                        'name'            => trim($name),
                        'recipe_type'     => $recipeType->value,
                        'station_id'      => $stationId,
                        'station_level'   => max(1, $stationLevel),
                        'output_item_id'  => $outputItemId,
                        'output_quantity' => max(1, $outputQuantity),
                        'notes'           => $this->normalizeOptionalString($notes),
                    ]
                );

                $this->replaceIngredients($id, $ingredientsByItemId);
            }
        );
    }

    /**
     * Aktiviert oder deaktiviert ein Rezept (Soft-Toggle ohne Hard-Delete).
     */
    public function setActive(int $id, bool $isActive): void
    {
        $this->db->execute(
            'UPDATE `recipes` SET `is_active` = :is_active WHERE `id` = :id',
            [
                'id'        => $id,
                'is_active' => $isActive ? 1 : 0,
            ]
        );
    }

    /**
     * Ersetzt die Zutatenliste eines Rezepts innerhalb einer bestehenden Transaktion.
     *
     * @param array<int, int> $ingredientsByItemId
     */
    private function replaceIngredients(int $recipeId, array $ingredientsByItemId): void
    {
        $this->db->execute(
            'DELETE FROM `recipe_ingredients` WHERE `recipe_id` = :recipe_id',
            ['recipe_id' => $recipeId]
        );

        foreach ($ingredientsByItemId as $itemId => $quantity) {
            if ($itemId <= 0 || $quantity <= 0) {
                continue;
            }

            $this->db->execute(
                'INSERT INTO `recipe_ingredients` (`recipe_id`, `item_id`, `quantity`)
                 VALUES (:recipe_id, :item_id, :quantity)',
                [
                    'recipe_id' => $recipeId,
                    'item_id'   => $itemId,
                    'quantity'  => $quantity,
                ]
            );
        }
    }

    /**
     * Lädt Zutaten und aktive Fundort-Lagerplätze N+1-frei für alle übergebenen Rezepte.
     *
     * Sortiert die Fundorte je Zutat nach ADR-0003: kleinster Bestand zuerst (`quantity ASC`),
     * Tie-Breaker Natural Sort (`chestName`), danach `chestId ASC`.
     *
     * @param list<Recipe> $recipes
     * @return list<Recipe>
     */
    private function attachIngredients(array $recipes): array
    {
        if ($recipes === []) {
            return [];
        }

        $recipeIds = [];
        foreach ($recipes as $recipe) {
            $recipeIds[] = $recipe->id;
        }

        $recipePlaceholders = implode(', ', array_fill(0, count($recipeIds), '?'));
        $ingredientRows = $this->db->fetchAll(
            'SELECT
                ri.`recipe_id`,
                ri.`item_id`,
                i.`name` AS `item_name`,
                i.`category` AS `item_category`,
                i.`is_active` AS `item_is_active`,
                ri.`quantity`
             FROM `recipe_ingredients` ri
             INNER JOIN `items` i ON i.`id` = ri.`item_id`
             WHERE ri.`recipe_id` IN (' . $recipePlaceholders . ')
             ORDER BY i.`name` ASC',
            $recipeIds
        );

        if ($ingredientRows === []) {
            return $recipes;
        }

        /** @var array<int, true> $uniqueItemIds */
        $uniqueItemIds = [];
        foreach ($ingredientRows as $row) {
            $uniqueItemIds[(int) $row['item_id']] = true;
        }

        $itemIds = array_values(array_keys($uniqueItemIds));
        $itemPlaceholders = implode(', ', array_fill(0, count($itemIds), '?'));
        $recipeAllowedTypes = StorageTypeRegistry::recipeAvailableIds();

        if ($recipeAllowedTypes === []) {
            $stockRows = [];
        } else {
            $storageTypeSqlList = implode(', ', $recipeAllowedTypes);
            $stockRows = $this->db->fetchAll(
                'SELECT `item_id`, `chest_id`, `chest_name`, `stock_qty`
                 FROM `v_chest_stock`
                 WHERE `chest_is_active` = 1
                   AND `chest_storage_type` IN (' . $storageTypeSqlList . ')
                   AND `item_id` IN (' . $itemPlaceholders . ')
                 ORDER BY `stock_qty` ASC, `chest_name` ASC, `chest_id` ASC',
                $itemIds
            );
        }

        /** @var array<int, list<array{chestId: int, chestName: string, quantity: int}>> $locationsByItem */
        $locationsByItem = [];
        foreach ($stockRows as $stockRow) {
            $itemId = (int) $stockRow['item_id'];
            $locationsByItem[$itemId][] = [
                'chestId'   => (int) $stockRow['chest_id'],
                'chestName' => (string) $stockRow['chest_name'],
                'quantity'  => (int) $stockRow['stock_qty'],
            ];
        }

        // Deterministische ADR-0003-Sortierung mit Natural-Sort-Tie-Breaker (3-2-2 vor 3-2-10)
        foreach ($locationsByItem as &$locations) {
            usort(
                $locations,
                static fn (array $a, array $b): int =>
                    ($a['quantity'] <=> $b['quantity'])
                    ?: (strnatcasecmp($a['chestName'], $b['chestName']) ?: strcmp($a['chestName'], $b['chestName']))
                    ?: ($a['chestId'] <=> $b['chestId'])
            );
        }
        unset($locations);

        /** @var array<int, list<RecipeIngredient>> $ingredientsByRecipe */
        $ingredientsByRecipe = [];
        foreach ($ingredientRows as $row) {
            $recipeId = (int) $row['recipe_id'];
            $itemId = (int) $row['item_id'];
            $locations = $locationsByItem[$itemId] ?? [];

            $ingredientsByRecipe[$recipeId][] = RecipeIngredient::fromRow($row, $locations);
        }

        $hydrated = [];
        foreach ($recipes as $recipe) {
            $hydrated[] = $recipe->withIngredients($ingredientsByRecipe[$recipe->id] ?? []);
        }

        return $hydrated;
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