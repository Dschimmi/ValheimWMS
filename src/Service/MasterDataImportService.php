<?php

declare(strict_types=1);

namespace ValheimWms\Service;

use JsonException;
use RuntimeException;
use Throwable;
use ValheimWms\Core\HttpClient;
use ValheimWms\Model\Item;
use ValheimWms\Model\ItemCategory;
use ValheimWms\Model\Recipe;
use ValheimWms\Model\RecipeType;
use ValheimWms\Repository\ItemRepository;
use ValheimWms\Repository\RecipeRepository;

/**
 * Orchestriert Abruf, Verknüpfung, Snapshot-Caching, Konflikt-Abgleich und Übernahme
 * externer Valheim-Stammdaten (Items & Rezepte) nach ADR-0005.
 */
final class MasterDataImportService
{
    private const URL_JOTUNN_ITEMS = 'https://valheim-modding.github.io/Jotunn/data/objects/item-list.html';
    private const URL_JOTUNN_GERMAN = 'https://valheim-modding.github.io/Jotunn/data/localization/translations/German.html';
    private const URL_JOTUNN_RECIPES = 'https://valheim-modding.github.io/Jotunn/data/objects/recipe-list.html';
    private const URL_FANDOM_API = 'https://valheim.fandom.com/api.php';

    private const MAX_FANDOM_PAGES = 30;

    /**
     * Explizite Zuordnung typischer Jötunn-Stations-Tokens/-Namen auf unsere `crafting_stations`.
     *
     * @var array<string, string>
     */
    private const STATION_ALIAS_MAP = [
        'piece_workbench'       => 'Werkbank',
        'workbench'             => 'Werkbank',
        'piece_forge'           => 'Schmiede',
        'forge'                 => 'Schmiede',
        'piece_cauldron'        => 'Kessel',
        'cauldron'              => 'Kessel',
        'piece_prep_table'      => 'Vorbereitungstisch',
        'food preparation table'=> 'Vorbereitungstisch',
        'piece_mead_ketill'     => 'Met-Mischkessel',
        'mead ketill'           => 'Met-Mischkessel',
        'piece_stonecutter'     => 'Steinmetz',
        'stonecutter'           => 'Steinmetz',
        'piece_artisanstation'  => 'Handwerkstisch',
        'artisan table'         => 'Handwerkstisch',
        'piece_blackforge'      => 'Schwarzschmiede',
        'black forge'           => 'Schwarzschmiede',
        'piece_magetable'       => 'Galdr-Tisch',
        'galdr table'           => 'Galdr-Tisch',
        'piece_forge_potential' => 'Schmiede des Potentials',
        'forge of potential'    => 'Schmiede des Potentials',
        'none'                  => 'Ohne Station / Hand',
        'null'                  => 'Ohne Station / Hand',
    ];

    public function __construct(
        private readonly HttpClient $httpClient,
        private readonly ExternalDataParser $parser,
        private readonly ItemRepository $itemRepository,
        private readonly RecipeRepository $recipeRepository,
        private readonly string $cacheFilePath
    ) {
    }

    /**
     * Ruft alle externen Datenquellen live ab, verknüpft sie und speichert den Snapshot lokal.
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException Wenn die Jötunn-Basisdaten nicht geladen oder gespeichert werden können.
     */
    public function fetchAndCacheSnapshot(bool $includeUpgrades = true): array
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }

        /** @var list<string> $warnings */
        $warnings = [];

        // 1. Jötunn-Basisdaten (Pflichtquellen) abrufen
        $itemsHtml = $this->httpClient->get(self::URL_JOTUNN_ITEMS);
        $germanHtml = $this->httpClient->get(self::URL_JOTUNN_GERMAN);
        $recipesHtml = $this->httpClient->get(self::URL_JOTUNN_RECIPES);

        $rawItems = $this->parser->parseJotunnItemList($itemsHtml);
        $germanMap = $this->parser->parseJotunnGermanTranslations($germanHtml);
        $rawRecipes = $this->parser->parseJotunnRecipeList($recipesHtml);

        if ($rawItems === []) {
            throw new RuntimeException('Aus der Jötunn Item List konnten keine gültigen Spieler-Items gelesen werden.');
        }

        // 2. Fandom Wiki Stackgrößen (fehlertolerant mit Fallback bei API-Problemen)
        $wikiStacksById = [];
        $wikiStacksByName = [];
        try {
            $wikiResult = $this->fetchFandomStackSizes();
            $wikiStacksById = $wikiResult['byId'];
            $wikiStacksByName = $wikiResult['byName'];
            if ($wikiResult['truncated']) {
                $warnings[] = 'Fandom-Wiki-Abruf erreichte das Seitenlimit – fehlende Stackgrößen nutzen Kategorie-Standards.';
            }
        } catch (Throwable $e) {
            $warnings[] = 'Fandom Wiki konnte nicht abgerufen werden (' . $e->getMessage() . ') – Stackgrößen nutzen Spiel-Fallbacks.';
        }

        // 3. Items zusammenführen & nach eindeutigem deutschem Namen deduplizieren
        /** @var array<string, array{
         *     key: string,
         *     name: string,
         *     englishName: string,
         *     prefabId: string,
         *     jotunnType: string,
         *     category: string,
         *     categoryLabel: string,
         *     stackSize: int,
         *     stackSource: string,
         *     notes: string
         * }> $normalizedItems
         */
        $normalizedItems = [];
        /** @var array<string, array{germanName: string, category: ItemCategory, jotunnType: string}> $englishLookup */
        $englishLookup = [];
        /** @var array<string, array{germanName: string, category: ItemCategory, jotunnType: string}> $prefabLookup */
        $prefabLookup = [];

        foreach ($rawItems as $raw) {
            $germanName = $germanMap[$raw['token']] ?? $raw['englishName'];
            $germanName = mb_substr(trim($germanName), 0, 120, 'UTF-8');
            if ($germanName === '') {
                continue;
            }

            $category = $this->parser->mapItemCategory(
                $raw['jotunnType'],
                $raw['token'],
                $raw['englishName'],
                $germanName
            );

            $prefabLower = strtolower($raw['prefabId']);
            $englishLower = mb_strtolower($raw['englishName'], 'UTF-8');

            if (isset($wikiStacksById[$prefabLower])) {
                $stackSize = $wikiStacksById[$prefabLower];
                $stackSource = 'Wiki';
            } elseif (isset($wikiStacksByName[$englishLower])) {
                $stackSize = $wikiStacksByName[$englishLower];
                $stackSource = 'Wiki';
            } else {
                $stackSize = $this->parser->fallbackStackSize($raw['jotunnType'], $category);
                $stackSource = 'Fallback';
            }

            $itemMeta = [
                'germanName' => $germanName,
                'category'   => $category,
                'jotunnType' => $raw['jotunnType'],
            ];

            if (!isset($englishLookup[$englishLower])) {
                $englishLookup[$englishLower] = $itemMeta;
            }
            $prefabLookup[$prefabLower] = $itemMeta;

            $nameKey = mb_strtolower($germanName, 'UTF-8');
            if (isset($normalizedItems[$nameKey])) {
                // Bevorzuge Eintrag mit echter Wiki-Stackgröße bei Namensdoppelung
                if ($normalizedItems[$nameKey]['stackSource'] !== 'Wiki' && $stackSource === 'Wiki') {
                    $normalizedItems[$nameKey]['stackSize'] = $stackSize;
                    $normalizedItems[$nameKey]['stackSource'] = 'Wiki';
                }
                continue;
            }

            $normalizedItems[$nameKey] = [
                'key'           => $nameKey,
                'name'          => $germanName,
                'englishName'   => $raw['englishName'],
                'prefabId'      => $raw['prefabId'],
                'jotunnType'    => $raw['jotunnType'],
                'category'      => $category->value,
                'categoryLabel' => $category->label(),
                'stackSize'     => $stackSize,
                'stackSource'   => $stackSource,
                'notes'         => mb_substr($raw['englishName'], 0, 255, 'UTF-8'),
            ];
        }

        // 4. Rezepte zusammenführen (Basis Level 1 + optional Upgrades Level 2–4)
        $stationsByLower = $this->loadStationsLookup();
        $normalizedRecipes = $this->buildNormalizedRecipes(
            $rawRecipes,
            $includeUpgrades,
            $germanMap,
            $englishLookup,
            $prefabLookup,
            $stationsByLower
        );

        $snapshot = [
            'fetchedAt'       => date('Y-m-d H:i:s'),
            'includeUpgrades' => $includeUpgrades,
            'warnings'        => $warnings,
            'stats'           => [
                'jotunnItemsParsed'   => count($rawItems),
                'uniqueItems'         => count($normalizedItems),
                'wikiStacksMatched'   => count(array_filter(
                    $normalizedItems,
                    static fn (array $item): bool => $item['stackSource'] === 'Wiki'
                )),
                'jotunnRecipesParsed' => count($rawRecipes),
                'uniqueRecipes'       => count($normalizedRecipes),
            ],
            'items'   => array_values($normalizedItems),
            'recipes' => array_values($normalizedRecipes),
        ];

        $this->saveSnapshot($snapshot);

        return $snapshot;
    }

    /**
     * Lädt den zuletzt gecachten Import-Snapshot aus `logs/import_cache.json` (oder null).
     *
     * @return array<string, mixed>|null
     */
    public function loadSnapshot(): ?array
    {
        if (!is_file($this->cacheFilePath)) {
            return null;
        }

        $raw = @file_get_contents($this->cacheFilePath);
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded) || !isset($decoded['items'], $decoded['recipes'])) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Vergleicht einen geladenen Snapshot Feld für Feld gegen die aktuelle Live-Datenbank.
     *
     * @param array<string, mixed> $snapshot
     * @return array{
     *     newItems: list<array<string, mixed>>,
     *     itemConflicts: list<array<string, mixed>>,
     *     unchangedItemCount: int,
     *     newRecipes: list<array<string, mixed>>,
     *     recipeConflicts: list<array<string, mixed>>,
     *     unchangedRecipeCount: int
     * }
     */
    public function buildComparison(array $snapshot): array
    {
        // Alle bestehenden Items (inkl. inaktiver!) nach kleingeschriebenem Namen indizieren
        /** @var array<string, Item> $existingItems */
        $existingItems = [];
        foreach ($this->itemRepository->findAll(true, null, false) as $item) {
            $existingItems[mb_strtolower($item->name, 'UTF-8')] = $item;
        }

        $newItems = [];
        $itemConflicts = [];
        $unchangedItemCount = 0;

        /** @var array<string, true> $availableItemNamesAfterImport */
        $availableItemNamesAfterImport = [];
        foreach (array_keys($existingItems) as $existingKey) {
            $availableItemNamesAfterImport[$existingKey] = true;
        }

        /** @var list<array<string, mixed>> $snapshotItems */
        $snapshotItems = is_array($snapshot['items'] ?? null) ? $snapshot['items'] : [];
        foreach ($snapshotItems as $onlineItem) {
            $key = (string) ($onlineItem['key'] ?? mb_strtolower((string) $onlineItem['name'], 'UTF-8'));
            $availableItemNamesAfterImport[$key] = true;

            if (!isset($existingItems[$key])) {
                $newItems[] = $onlineItem;
                continue;
            }

            $wmsItem = $existingItems[$key];
            $diffs = [];

            if ($wmsItem->category->value !== (string) $onlineItem['category']) {
                $diffs[] = 'Kategorie';
            }
            if ($wmsItem->stackSize !== (int) $onlineItem['stackSize']) {
                $diffs[] = 'Stackgröße';
            }
            if (($wmsItem->notes ?? '') !== (string) $onlineItem['notes']) {
                $diffs[] = 'Notiz';
            }

            if ($diffs === []) {
                $unchangedItemCount++;
                continue;
            }

            $itemConflicts[] = [
                'key'    => $key,
                'name'   => $wmsItem->name,
                'diffs'  => $diffs,
                'wms'    => [
                    'id'            => $wmsItem->id,
                    'category'      => $wmsItem->category->value,
                    'categoryLabel' => $wmsItem->category->label(),
                    'stackSize'     => $wmsItem->stackSize,
                    'notes'         => $wmsItem->notes ?? '',
                    'isActive'      => $wmsItem->isActive,
                ],
                'online' => $onlineItem,
            ];
        }

        // Alle bestehenden Rezepte (inkl. inaktiver!) nach kleingeschriebenem Namen indizieren
        /** @var array<string, Recipe> $existingRecipes */
        $existingRecipes = [];
        foreach ($this->recipeRepository->findAll(true, null, null, true) as $recipe) {
            $existingRecipes[mb_strtolower($recipe->name, 'UTF-8')] = $recipe;
        }

        $newRecipes = [];
        $recipeConflicts = [];
        $unchangedRecipeCount = 0;

        /** @var list<array<string, mixed>> $snapshotRecipes */
        $snapshotRecipes = is_array($snapshot['recipes'] ?? null) ? $snapshot['recipes'] : [];
        foreach ($snapshotRecipes as $onlineRecipe) {
            $key = (string) ($onlineRecipe['key'] ?? mb_strtolower((string) $onlineRecipe['name'], 'UTF-8'));
            /** @var array<string, int> $onlineIngredients */
            $onlineIngredients = is_array($onlineRecipe['ingredients'] ?? null) ? $onlineRecipe['ingredients'] : [];

            $missingIngredientNames = [];
            foreach (array_keys($onlineIngredients) as $ingName) {
                if (!isset($availableItemNamesAfterImport[mb_strtolower((string) $ingName, 'UTF-8')])) {
                    $missingIngredientNames[] = (string) $ingName;
                }
            }

            $onlineRecipe['missingIngredientNames'] = $missingIngredientNames;

            if (!isset($existingRecipes[$key])) {
                $newRecipes[] = $onlineRecipe;
                continue;
            }

            $wmsRecipe = $existingRecipes[$key];
            $wmsIngredients = $this->extractRecipeIngredientsMap($wmsRecipe);
            $diffs = [];

            if ($wmsRecipe->recipeType->value !== (string) $onlineRecipe['recipeType']) {
                $diffs[] = 'Typ';
            }
            if ($wmsRecipe->stationId !== $onlineRecipe['stationId']) {
                $diffs[] = 'Station';
            }
            if ($wmsRecipe->stationLevel !== (int) $onlineRecipe['stationLevel']) {
                $diffs[] = 'Level';
            }
            if (
                mb_strtolower($wmsRecipe->outputItemName ?? '', 'UTF-8')
                !== mb_strtolower((string) ($onlineRecipe['outputItemName'] ?? ''), 'UTF-8')
            ) {
                $diffs[] = 'Erzeugtes Item';
            }
            if ($wmsRecipe->outputQuantity !== (int) $onlineRecipe['outputQuantity']) {
                $diffs[] = 'Basis-Ertrag';
            }
            if (!$this->ingredientMapsEqual($wmsIngredients, $onlineIngredients)) {
                $diffs[] = 'Zutaten';
            }

            if ($diffs === []) {
                $unchangedRecipeCount++;
                continue;
            }

            $recipeConflicts[] = [
                'key'    => $key,
                'name'   => $wmsRecipe->name,
                'diffs'  => $diffs,
                'wms'    => [
                    'id'             => $wmsRecipe->id,
                    'recipeType'     => $wmsRecipe->recipeType->value,
                    'recipeTypeLabel'=> $wmsRecipe->recipeType->label(),
                    'stationName'    => $wmsRecipe->stationDisplay(),
                    'outputDisplay'  => $wmsRecipe->outputDisplay() ?? '–',
                    'ingredients'    => $wmsIngredients,
                    'isActive'       => $wmsRecipe->isActive,
                ],
                'online' => $onlineRecipe,
            ];
        }

        usort($newItems, static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));
        usort($itemConflicts, static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));
        usort($newRecipes, static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));
        usort($recipeConflicts, static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));

        return [
            'newItems'             => $newItems,
            'itemConflicts'        => $itemConflicts,
            'unchangedItemCount'   => $unchangedItemCount,
            'newRecipes'           => $newRecipes,
            'recipeConflicts'      => $recipeConflicts,
            'unchangedRecipeCount' => $unchangedRecipeCount,
        ];
    }

    /**
     * Wendet ausgewählte Neuanlagen und Konfliktentscheidungen aus dem Snapshot auf die DB an.
     *
     * Konflikte ohne explizite Wahl `'online'` behalten stets unverändert den WMS-Stand.
     *
     * @param array<string, mixed>  $snapshot
     * @param list<string>          $selectedNewItemKeys
     * @param array<string, string> $itemConflictDecisions   `key => 'wms' | 'online'`
     * @param list<string>          $selectedNewRecipeKeys
     * @param array<string, string> $recipeConflictDecisions `key => 'wms' | 'online'`
     * @return array{
     *     itemsCreated: int,
     *     itemsUpdated: int,
     *     recipesCreated: int,
     *     recipesUpdated: int,
     *     recipesSkipped: int,
     *     skippedDetails: list<string>
     * }
     */
    public function applyImport(
        array $snapshot,
        array $selectedNewItemKeys,
        array $itemConflictDecisions,
        array $selectedNewRecipeKeys,
        array $recipeConflictDecisions
    ): array {
        $selectedNewItemsMap = array_fill_keys($selectedNewItemKeys, true);
        $selectedNewRecipesMap = array_fill_keys($selectedNewRecipeKeys, true);

        /** @var array<string, array<string, mixed>> $snapshotItemsByKey */
        $snapshotItemsByKey = [];
        foreach (is_array($snapshot['items'] ?? null) ? $snapshot['items'] : [] as $itemRow) {
            $snapshotItemsByKey[(string) $itemRow['key']] = $itemRow;
        }

        /** @var array<string, array<string, mixed>> $snapshotRecipesByKey */
        $snapshotRecipesByKey = [];
        foreach (is_array($snapshot['recipes'] ?? null) ? $snapshot['recipes'] : [] as $recipeRow) {
            $snapshotRecipesByKey[(string) $recipeRow['key']] = $recipeRow;
        }

        // 1. Bestehende Items laden
        /** @var array<string, Item> $existingItems */
        $existingItems = [];
        foreach ($this->itemRepository->findAll(true, null, false) as $item) {
            $existingItems[mb_strtolower($item->name, 'UTF-8')] = $item;
        }

        $itemsCreated = 0;
        $itemsUpdated = 0;

        // 1a. Ausgewählte neue Items anlegen
        foreach (array_keys($selectedNewItemsMap) as $key) {
            if (!isset($snapshotItemsByKey[$key]) || isset($existingItems[$key])) {
                continue;
            }

            $online = $snapshotItemsByKey[$key];
            $category = ItemCategory::tryFrom((string) $online['category']) ?? ItemCategory::ROHSTOFF;
            $this->itemRepository->create(
                name: (string) $online['name'],
                category: $category,
                stackSize: max(1, (int) $online['stackSize']),
                notes: (string) ($online['notes'] ?? '') !== '' ? (string) $online['notes'] : null
            );
            $itemsCreated++;
        }

        // 1b. Item-Konflikte mit expliziter Wahl 'online' aktualisieren
        foreach ($itemConflictDecisions as $key => $decision) {
            if ($decision !== 'online' || !isset($snapshotItemsByKey[$key], $existingItems[$key])) {
                continue;
            }

            $wmsItem = $existingItems[$key];
            $online = $snapshotItemsByKey[$key];
            $category = ItemCategory::tryFrom((string) $online['category']) ?? $wmsItem->category;

            $this->itemRepository->update(
                id: $wmsItem->id,
                name: $wmsItem->name,
                category: $category,
                stackSize: max(1, (int) $online['stackSize']),
                notes: (string) ($online['notes'] ?? '') !== '' ? (string) $online['notes'] : null
            );
            $itemsUpdated++;
        }

        // 2. Aktualisierte Item-ID-Lookup-Map aus DB laden (inkl. aller neu angelegten Items)
        /** @var array<string, int> $itemIdByLowerName */
        $itemIdByLowerName = [];
        foreach ($this->itemRepository->findAll(true, null, false) as $item) {
            $itemIdByLowerName[mb_strtolower($item->name, 'UTF-8')] = $item->id;
        }

        /** @var array<string, Recipe> $existingRecipes */
        $existingRecipes = [];
        foreach ($this->recipeRepository->findAll(true, null, null, false) as $recipe) {
            $existingRecipes[mb_strtolower($recipe->name, 'UTF-8')] = $recipe;
        }

        $recipesCreated = 0;
        $recipesUpdated = 0;
        $recipesSkipped = 0;
        /** @var list<string> $skippedDetails */
        $skippedDetails = [];

        // 2a. Ausgewählte neue Rezepte anlegen
        foreach (array_keys($selectedNewRecipesMap) as $key) {
            if (!isset($snapshotRecipesByKey[$key]) || isset($existingRecipes[$key])) {
                continue;
            }

            $online = $snapshotRecipesByKey[$key];
            $resolved = $this->resolveRecipeIngredientsForDb($online, $itemIdByLowerName);
            if ($resolved['missing'] !== []) {
                $recipesSkipped++;
                $skippedDetails[] = sprintf(
                    '%s (fehlende Items in DB: %s)',
                    (string) $online['name'],
                    implode(', ', $resolved['missing'])
                );
                continue;
            }

            $recipeType = RecipeType::tryFrom((string) $online['recipeType']) ?? RecipeType::SONSTIGES;
            $outputNameLower = mb_strtolower((string) ($online['outputItemName'] ?? ''), 'UTF-8');
            $outputItemId = $outputNameLower !== '' ? ($itemIdByLowerName[$outputNameLower] ?? null) : null;

            $this->recipeRepository->create(
                name: (string) $online['name'],
                recipeType: $recipeType,
                stationId: $online['stationId'] !== null ? (int) $online['stationId'] : null,
                stationLevel: max(1, (int) $online['stationLevel']),
                outputItemId: $outputItemId,
                outputQuantity: max(1, (int) $online['outputQuantity']),
                notes: (string) ($online['notes'] ?? '') !== '' ? (string) $online['notes'] : null,
                ingredientsByItemId: $resolved['ingredientsById']
            );
            $recipesCreated++;
        }

        // 2b. Rezept-Konflikte mit expliziter Wahl 'online' aktualisieren
        foreach ($recipeConflictDecisions as $key => $decision) {
            if ($decision !== 'online' || !isset($snapshotRecipesByKey[$key], $existingRecipes[$key])) {
                continue;
            }

            $wmsRecipe = $existingRecipes[$key];
            $online = $snapshotRecipesByKey[$key];
            $resolved = $this->resolveRecipeIngredientsForDb($online, $itemIdByLowerName);
            if ($resolved['missing'] !== []) {
                $recipesSkipped++;
                $skippedDetails[] = sprintf(
                    '%s (Update übersprungen, fehlende Items: %s)',
                    $wmsRecipe->name,
                    implode(', ', $resolved['missing'])
                );
                continue;
            }

            $recipeType = RecipeType::tryFrom((string) $online['recipeType']) ?? $wmsRecipe->recipeType;
            $outputNameLower = mb_strtolower((string) ($online['outputItemName'] ?? ''), 'UTF-8');
            $outputItemId = $outputNameLower !== '' ? ($itemIdByLowerName[$outputNameLower] ?? null) : null;

            $this->recipeRepository->update(
                id: $wmsRecipe->id,
                name: $wmsRecipe->name,
                recipeType: $recipeType,
                stationId: $online['stationId'] !== null ? (int) $online['stationId'] : null,
                stationLevel: max(1, (int) $online['stationLevel']),
                outputItemId: $outputItemId,
                outputQuantity: max(1, (int) $online['outputQuantity']),
                notes: $wmsRecipe->notes,
                ingredientsByItemId: $resolved['ingredientsById']
            );
            $recipesUpdated++;
        }

        return [
            'itemsCreated'   => $itemsCreated,
            'itemsUpdated'   => $itemsUpdated,
            'recipesCreated' => $recipesCreated,
            'recipesUpdated' => $recipesUpdated,
            'recipesSkipped' => $recipesSkipped,
            'skippedDetails' => $skippedDetails,
        ];
    }

    /**
     * Lädt alle `Template:Infobox_item`-Seiten paginiert über die Fandom MediaWiki-API.
     *
     * @return array{byId: array<string, int>, byName: array<string, int>, truncated: bool}
     */
    private function fetchFandomStackSizes(): array
    {
        $byId = [];
        $byName = [];
        $continueToken = null;
        $truncated = false;

        for ($page = 0; $page < self::MAX_FANDOM_PAGES; $page++) {
            $queryParams = [
                'action'    => 'query',
                'generator' => 'embeddedin',
                'geititle'  => 'Template:Infobox_item',
                'geilimit'  => '50',
                'prop'      => 'revisions',
                'rvprop'    => 'content',
                'rvslots'   => 'main',
                'format'    => 'json',
            ];

            if ($continueToken !== null) {
                $queryParams['geicontinue'] = $continueToken;
            }

            $url = self::URL_FANDOM_API . '?' . http_build_query($queryParams);
            $response = $this->httpClient->getJson($url);
            $parsed = $this->parser->parseFandomInfoboxResponse($response);

            foreach ($parsed['byId'] as $idKey => $stack) {
                $byId[$idKey] = $stack;
            }
            foreach ($parsed['byName'] as $nameKey => $stack) {
                $byName[$nameKey] = $stack;
            }

            $continueToken = $parsed['continueToken'];
            if ($continueToken === null) {
                break;
            }

            if ($page === self::MAX_FANDOM_PAGES - 1) {
                $truncated = true;
            }
        }

        return [
            'byId'      => $byId,
            'byName'    => $byName,
            'truncated' => $truncated,
        ];
    }

    /**
     * Verknüpft geparste Jötunn-Rezepte mit deutschen Item-Namen und unseren `crafting_stations`.
     *
     * @param list<array{
     *     recipeId: string,
     *     outputEnglishName: string,
     *     outputQuantity: int,
     *     stationTokenOrName: string,
     *     minStationLevel: int,
     *     levels: array<int, array<string, int>>
     * }> $rawRecipes
     * @param array<string, string>                                                               $germanMap
     * @param array<string, array{germanName: string, category: ItemCategory, jotunnType: string}> $englishLookup
     * @param array<string, array{germanName: string, category: ItemCategory, jotunnType: string}> $prefabLookup
     * @param array<string, array{id: int, name: string}>                                         $stationsByLower
     * @return array<string, array<string, mixed>>
     */
    private function buildNormalizedRecipes(
        array $rawRecipes,
        bool $includeUpgrades,
        array $germanMap,
        array $englishLookup,
        array $prefabLookup,
        array $stationsByLower
    ): array {
        /** @var array<string, array<string, mixed>> $normalized */
        $normalized = [];

        foreach ($rawRecipes as $raw) {
            $outputMeta = $this->resolveItemMeta(
                $raw['outputEnglishName'],
                $raw['recipeId'],
                $englishLookup,
                $prefabLookup
            );
            if ($outputMeta === null) {
                continue;
            }

            $station = $this->resolveStation($raw['stationTokenOrName'], $germanMap, $stationsByLower);
            $recipeType = $this->parser->mapRecipeType(
                $outputMeta['category'],
                $outputMeta['jotunnType'],
                $station['name']
            );

            foreach ($raw['levels'] as $level => $resourceMap) {
                if ($level > 1 && !$includeUpgrades) {
                    continue;
                }

                /** @var array<string, int> $germanIngredients */
                $germanIngredients = [];
                $allResolvable = true;

                foreach ($resourceMap as $resEnglish => $qty) {
                    $resMeta = $englishLookup[mb_strtolower($resEnglish, 'UTF-8')]
                        ?? $prefabLookup[strtolower($resEnglish)]
                        ?? null;
                    if ($resMeta === null) {
                        $allResolvable = false;
                        break;
                    }

                    $resGerman = $resMeta['germanName'];
                    $germanIngredients[$resGerman] = ($germanIngredients[$resGerman] ?? 0) + $qty;
                }

                if (!$allResolvable || $germanIngredients === []) {
                    continue;
                }

                uksort($germanIngredients, static fn (string $a, string $b): int => strnatcasecmp($a, $b));

                $baseName = $level === 1
                    ? $outputMeta['germanName']
                    : $outputMeta['germanName'] . ' Level ' . $level;
                $recipeName = mb_substr($baseName, 0, 120, 'UTF-8');
                $nameKey = mb_strtolower($recipeName, 'UTF-8');

                // Gleichnamige Alternativrezepte (z. B. Roher Fisch aus Barsch vs. Hecht) sauber unterscheiden
                if (isset($normalized[$nameKey])) {
                    if ($this->ingredientMapsEqual($normalized[$nameKey]['ingredients'], $germanIngredients)) {
                        continue;
                    }

                    $firstIngredient = (string) array_key_first($germanIngredients);
                    $disambiguated = mb_substr($baseName . ' (' . $firstIngredient . ')', 0, 120, 'UTF-8');
                    $nameKey = mb_strtolower($disambiguated, 'UTF-8');
                    if (isset($normalized[$nameKey])) {
                        continue;
                    }
                    $recipeName = $disambiguated;
                }

                $stationLevel = $level === 1
                    ? max(1, min(20, $raw['minStationLevel']))
                    : max(1, min(20, $raw['minStationLevel'] + ($level - 1)));

                $normalized[$nameKey] = [
                    'key'             => $nameKey,
                    'name'            => $recipeName,
                    'recipeType'      => $recipeType->value,
                    'recipeTypeLabel' => $recipeType->label(),
                    'stationId'       => $station['id'],
                    'stationName'     => $station['name'] ?? 'Ohne Station',
                    'stationLevel'    => $stationLevel,
                    'outputItemName'  => $outputMeta['germanName'],
                    'outputQuantity'  => max(1, $raw['outputQuantity']),
                    'isUpgrade'       => $level > 1,
                    'notes'           => '',
                    'ingredients'     => $germanIngredients,
                ];
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, array{germanName: string, category: ItemCategory, jotunnType: string}> $englishLookup
     * @param array<string, array{germanName: string, category: ItemCategory, jotunnType: string}> $prefabLookup
     * @return array{germanName: string, category: ItemCategory, jotunnType: string}|null
     */
    private function resolveItemMeta(
        string $englishName,
        string $recipeId,
        array $englishLookup,
        array $prefabLookup
    ): ?array {
        $engLower = mb_strtolower($englishName, 'UTF-8');
        if (isset($englishLookup[$engLower])) {
            return $englishLookup[$engLower];
        }

        // Fallback: Recipe_<PrefabId> -> <PrefabId>
        $stripped = preg_replace('/^Recipe_/i', '', $recipeId) ?? $recipeId;
        $prefabLower = strtolower($stripped);

        return $prefabLookup[$prefabLower] ?? null;
    }

    /**
     * @return array<string, array{id: int, name: string}>
     */
    private function loadStationsLookup(): array
    {
        $map = [];
        foreach ($this->recipeRepository->findAllStations() as $station) {
            $map[mb_strtolower($station['name'], 'UTF-8')] = $station;
        }

        return $map;
    }

    /**
     * @param array<string, string>                       $germanMap
     * @param array<string, array{id: int, name: string}> $stationsByLower
     * @return array{id: ?int, name: ?string}
     */
    private function resolveStation(
        string $rawStation,
        array $germanMap,
        array $stationsByLower
    ): array {
        $token = $this->parser->normalizeToken($rawStation);
        if ($token === '') {
            return $stationsByLower['ohne station / hand'] ?? ['id' => null, 'name' => null];
        }

        // 1. Direkter Alias-Treffer
        if (isset(self::STATION_ALIAS_MAP[$token])) {
            $aliasLower = mb_strtolower(self::STATION_ALIAS_MAP[$token], 'UTF-8');
            if (isset($stationsByLower[$aliasLower])) {
                return $stationsByLower[$aliasLower];
            }
        }

        // 2. Über Jötunn-Deutsch-Übersetzung des Stations-Tokens
        if (isset($germanMap[$token])) {
            $germanStationLower = mb_strtolower($germanMap[$token], 'UTF-8');
            if (isset($stationsByLower[$germanStationLower])) {
                return $stationsByLower[$germanStationLower];
            }
        }

        // 3. Direkter Namensvergleich
        $rawLower = mb_strtolower(trim($rawStation), 'UTF-8');
        if (isset($stationsByLower[$rawLower])) {
            return $stationsByLower[$rawLower];
        }

        return ['id' => null, 'name' => null];
    }

    /**
     * @return array<string, int>
     */
    private function extractRecipeIngredientsMap(Recipe $recipe): array
    {
        $map = [];
        foreach ($recipe->ingredients as $ing) {
            $map[$ing->itemName] = $ing->requiredQty;
        }
        uksort($map, static fn (string $a, string $b): int => strnatcasecmp($a, $b));

        return $map;
    }

    /**
     * Vergleicht zwei Zutaten-Maps (`itemName => qty`) case-insensitiv.
     *
     * @param array<string, int> $a
     * @param array<string, int> $b
     */
    private function ingredientMapsEqual(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }

        $normA = [];
        foreach ($a as $name => $qty) {
            $normA[mb_strtolower((string) $name, 'UTF-8')] = (int) $qty;
        }

        $normB = [];
        foreach ($b as $name => $qty) {
            $normB[mb_strtolower((string) $name, 'UTF-8')] = (int) $qty;
        }

        ksort($normA);
        ksort($normB);

        return $normA === $normB;
    }

    /**
     * @param array<string, mixed> $onlineRecipe
     * @param array<string, int>   $itemIdByLowerName
     * @return array{ingredientsById: array<int, int>, missing: list<string>}
     */
    private function resolveRecipeIngredientsForDb(array $onlineRecipe, array $itemIdByLowerName): array
    {
        $ingredientsById = [];
        $missing = [];

        /** @var array<string, int> $rawIngredients */
        $rawIngredients = is_array($onlineRecipe['ingredients'] ?? null) ? $onlineRecipe['ingredients'] : [];
        foreach ($rawIngredients as $itemName => $qty) {
            $lower = mb_strtolower((string) $itemName, 'UTF-8');
            if (!isset($itemIdByLowerName[$lower])) {
                $missing[] = (string) $itemName;
                continue;
            }

            $ingredientsById[$itemIdByLowerName[$lower]] = max(1, (int) $qty);
        }

        return [
            'ingredientsById' => $ingredientsById,
            'missing'         => $missing,
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function saveSnapshot(array $snapshot): void
    {
        $dir = dirname($this->cacheFilePath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf('Cache-Verzeichnis "%s" konnte nicht erstellt werden.', $dir));
        }

        $json = json_encode(
            $snapshot,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
        );

        if (@file_put_contents($this->cacheFilePath, $json, LOCK_EX) === false) {
            throw new RuntimeException(sprintf('Import-Snapshot konnte nicht nach "%s" geschrieben werden.', $this->cacheFilePath));
        }
    }
}