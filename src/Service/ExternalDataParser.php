<?php

declare(strict_types=1);

namespace ValheimWms\Service;

use DOMDocument;
use DOMElement;
use DOMXPath;
use ValheimWms\Model\ItemCategory;
use ValheimWms\Model\RecipeType;

/**
 * Parser für die externen Stammdatenquellen des Valheim WMS (ADR-0005):
 * - Jötunn Item List (HTML)
 * - Jötunn German Translations (HTML, alle Tabellenblöcke)
 * - Jötunn Recipe List (HTML, inkl. Upgrade-Stufen Level 2–4)
 * - Fandom Valheim Wiki MediaWiki-API (`Template:Infobox_item` Wikitext)
 */
final class ExternalDataParser
{
    /**
     * Jötunn-Item-Typen, die als Ausrüstung gelten und standardmäßig Stackgröße 1 haben.
     *
     * @var list<string>
     */
    private const EQUIPMENT_TYPES = [
        'OneHandedWeapon',
        'TwoHandedWeapon',
        'TwoHandedWeaponLeft',
        'Bow',
        'Shield',
        'Helmet',
        'Chest',
        'Legs',
        'Shoulder',
        'Tool',
        'Torch',
        'Utility',
        'Attach_Atgeir',
    ];

    /**
     * Parst Jötunns `item-list.html` und filtert strikt auf echte Spieler-Items (`$item_*`).
     *
     * @return list<array{
     *     prefabId: string,
     *     token: string,
     *     englishName: string,
     *     jotunnType: string
     * }>
     */
    public function parseJotunnItemList(string $html): array
    {
        $xpath = $this->createXPath($html);
        $tables = $xpath->query('//table');
        if ($tables === false) {
            return [];
        }

        $items = [];
        /** @var array<string, true> $seenPrefabs */
        $seenPrefabs = [];

        foreach ($tables as $table) {
            if (!$table instanceof DOMElement) {
                continue;
            }

            $colMap = $this->detectColumnMap($xpath, $table, [
                'item'    => 0,
                'token'   => 2,
                'english' => 3,
                'type'    => 4,
            ]);

            $rows = $xpath->query('./tbody/tr', $table);
            if ($rows === false || $rows->length === 0) {
                $rows = $xpath->query('./tr', $table);
            }
            if ($rows === false) {
                continue;
            }

            foreach ($rows as $row) {
                if (!$row instanceof DOMElement) {
                    continue;
                }

                $cells = $xpath->query('./td', $row);
                if ($cells === false || $cells->length < 5) {
                    continue;
                }

                $prefabId = $this->cellText($cells, $colMap['item']);
                $rawToken = $this->cellText($cells, $colMap['token']);
                $englishName = $this->cleanGameText($this->cellText($cells, $colMap['english']));
                $jotunnType = $this->cellText($cells, $colMap['type']);

                if (!$this->isPlayerItem($prefabId, $rawToken, $englishName, $jotunnType)) {
                    continue;
                }

                $prefabKey = strtolower($prefabId);
                if (isset($seenPrefabs[$prefabKey])) {
                    continue;
                }
                $seenPrefabs[$prefabKey] = true;

                $items[] = [
                    'prefabId'    => $prefabId,
                    'token'       => $this->normalizeToken($rawToken),
                    'englishName' => $englishName,
                    'jotunnType'  => $jotunnType,
                ];
            }
        }

        return $items;
    }

    /**
     * Parst alle alphabetischen Übersetzungstabellen aus Jötunns `German.html`.
     *
     * Schlüssel sind normalisierte Tokens ohne führendes `$` in Kleinbuchstaben
     * (z. B. `item_amberpearl => 'Bernsteinperle'`, `piece_forge => 'Schmiede'`).
     *
     * @return array<string, string>
     */
    public function parseJotunnGermanTranslations(string $html): array
    {
        $xpath = $this->createXPath($html);
        $tables = $xpath->query('//table');
        if ($tables === false) {
            return [];
        }

        /** @var array<string, string> $translations */
        $translations = [];

        foreach ($tables as $table) {
            if (!$table instanceof DOMElement) {
                continue;
            }

            $rows = $xpath->query('./tbody/tr', $table);
            if ($rows === false || $rows->length === 0) {
                $rows = $xpath->query('./tr', $table);
            }
            if ($rows === false) {
                continue;
            }

            foreach ($rows as $row) {
                if (!$row instanceof DOMElement) {
                    continue;
                }

                $cells = $xpath->query('./td', $row);
                if ($cells === false || $cells->length < 2) {
                    continue;
                }

                $key = $this->normalizeToken($this->cellText($cells, 0));
                $value = $this->cleanGameText($this->cellText($cells, 1));

                if ($key === '' || $value === '') {
                    continue;
                }

                $translations[$key] = $value;
            }
        }

        return $translations;
    }

    /**
     * Parst Jötunns `recipe-list.html` inklusive Basisrezept (Level 1) und optionaler Upgrades (Level 2–4).
     *
     * @return list<array{
     *     recipeId: string,
     *     outputEnglishName: string,
     *     outputQuantity: int,
     *     stationTokenOrName: string,
     *     minStationLevel: int,
     *     levels: array<int, array<string, int>>
     * }>
     */
    public function parseJotunnRecipeList(string $html): array
    {
        $xpath = $this->createXPath($html);
        $tables = $xpath->query('//table');
        if ($tables === false) {
            return [];
        }

        $recipes = [];

        foreach ($tables as $table) {
            if (!$table instanceof DOMElement) {
                continue;
            }

            // Verschachtelte Ressourcen-Tabellen innerhalb von <td> überspringen
            $ancestorTd = $xpath->query('ancestor::td', $table);
            if ($ancestorTd !== false && $ancestorTd->length > 0) {
                continue;
            }

            $colMap = $this->detectColumnMap($xpath, $table, [
                'recipe'    => 0,
                'amount'    => 1,
                'item'      => 2,
                'resources' => 3,
                'station'   => 4,
                'level'     => 5,
            ]);

            $rows = $xpath->query('./tbody/tr', $table);
            if ($rows === false || $rows->length === 0) {
                $rows = $xpath->query('./tr', $table);
            }
            if ($rows === false) {
                continue;
            }

            foreach ($rows as $row) {
                if (!$row instanceof DOMElement) {
                    continue;
                }

                $cells = $xpath->query('./td', $row);
                if ($cells === false || $cells->length < 5) {
                    continue;
                }

                $recipeId = $this->cellText($cells, $colMap['recipe']);
                $rawAmount = $this->cellText($cells, $colMap['amount']);
                $outputEnglishName = $this->cleanGameText($this->cellText($cells, $colMap['item']));
                $resourcesCell = $cells->item($colMap['resources']);
                $stationRaw = $this->cleanGameText($this->cellText($cells, $colMap['station']));
                $levelRaw = $cells->length > $colMap['level']
                    ? $this->cellText($cells, $colMap['level'])
                    : '1';

                if ($recipeId === '' || $outputEnglishName === '' || !$resourcesCell instanceof DOMElement) {
                    continue;
                }

                if ($this->isExcludedRecipeId($recipeId)) {
                    continue;
                }

                $levels = $this->parseRecipeResourcesCell($xpath, $resourcesCell);
                if ($levels === [] || !isset($levels[1]) || $levels[1] === []) {
                    continue;
                }

                $amount = ctype_digit($rawAmount) && (int) $rawAmount > 0 ? (int) $rawAmount : 1;
                $minStationLevel = ctype_digit($levelRaw) && (int) $levelRaw > 0 ? (int) $levelRaw : 1;

                // Falls Station + Level kombiniert in einer Spalte stehen (z. B. "$piece_forge (Level 2)")
                if (preg_match('/^(.*?)\s*\((?:Level|Lvl\.?)\s*(\d+)\)\s*$/iu', $stationRaw, $m) === 1) {
                    $stationRaw = trim($m[1]);
                    $minStationLevel = max(1, (int) $m[2]);
                }

                $recipes[] = [
                    'recipeId'           => $recipeId,
                    'outputEnglishName'  => $outputEnglishName,
                    'outputQuantity'     => $amount,
                    'stationTokenOrName' => $stationRaw,
                    'minStationLevel'    => $minStationLevel,
                    'levels'             => $levels,
                ];
            }
        }

        return $recipes;
    }

    /**
     * Extrahiert Stackgrößen aus einer Fandom MediaWiki-API-Antwort (`Template:Infobox_item`).
     *
     * @param array<string, mixed> $apiResponse
     * @return array{
     *     byId: array<string, int>,
     *     byName: array<string, int>,
     *     continueToken: ?string
     * }
     */
    public function parseFandomInfoboxResponse(array $apiResponse): array
    {
        /** @var array<string, int> $byId */
        $byId = [];
        /** @var array<string, int> $byName */
        $byName = [];

        $pages = $apiResponse['query']['pages'] ?? null;
        if (is_array($pages)) {
            foreach ($pages as $page) {
                if (!is_array($page)) {
                    continue;
                }

                $title = trim((string) ($page['title'] ?? ''));
                $wikitext = $this->extractPageWikitext($page);
                if ($wikitext === '') {
                    continue;
                }

                if (preg_match('/^\s*\|\s*(?:stack|stack\s*size|max\s*stack)\s*=\s*(\d+)/mi', $wikitext, $stackMatch) !== 1) {
                    continue;
                }

                $stackSize = (int) $stackMatch[1];
                if ($stackSize < 1 || $stackSize > 65535) {
                    continue;
                }

                if ($title !== '') {
                    $byName[mb_strtolower($title, 'UTF-8')] = $stackSize;
                }

                if (preg_match('/^\s*\|\s*id\s*=\s*([^\r\n|}]+)/mi', $wikitext, $idMatch) === 1) {
                    $rawIds = strip_tags($idMatch[1]);
                    foreach (preg_split('/[,;]+/', $rawIds) ?: [] as $singleId) {
                        $cleanedId = trim($singleId, " \t\n\r\0\x0B\"'`");
                        if ($cleanedId !== '') {
                            $byId[strtolower($cleanedId)] = $stackSize;
                        }
                    }
                }
            }
        }

        $continueToken = null;
        if (isset($apiResponse['continue']) && is_array($apiResponse['continue'])) {
            $rawContinue = $apiResponse['continue']['geicontinue'] ?? null;
            if (is_string($rawContinue) && $rawContinue !== '') {
                $continueToken = $rawContinue;
            }
        }

        return [
            'byId'          => $byId,
            'byName'        => $byName,
            'continueToken' => $continueToken,
        ];
    }

    /**
     * Ordnet ein externes Item heuristisch einer unserer 10 `ItemCategory`-Kategorien zu.
     */
    public function mapItemCategory(
        string $jotunnType,
        string $token,
        string $englishName,
        string $germanName
    ): ItemCategory {
        if ($jotunnType === 'Trophie' || $jotunnType === 'Trophy' || str_contains($token, 'trophy')) {
            return ItemCategory::TROPHAEEN;
        }

        if (
            in_array($jotunnType, self::EQUIPMENT_TYPES, true)
            || $jotunnType === 'Ammo'
            || $jotunnType === 'AmmoNonEquipable'
        ) {
            return ItemCategory::AUSRUESTUNG;
        }

        $haystack = mb_strtolower($token . ' ' . $englishName . ' ' . $germanName, 'UTF-8');

        if ($jotunnType === 'Consumable') {
            if ($this->containsAny($haystack, ['mead', 'met', 'potion', 'trank', 'tonic', 'wine', 'wein'])) {
                return ItemCategory::MET;
            }

            return ItemCategory::NAHRUNG;
        }

        if ($this->containsAny($haystack, ['meadbase', 'metbasis', 'mead_'])) {
            return ItemCategory::MET;
        }

        if ($this->containsAny($haystack, ['seed', 'samen', 'sapling', 'setzling', 'acorn', 'eichel', 'pinecone', 'fircone', 'zapfen'])) {
            return ItemCategory::SAMEN;
        }

        if ($this->containsAny($haystack, [
            'ore', 'scrap', 'ingot', 'copper', 'kupfer', 'tin', 'zinn', 'bronze',
            'iron', 'eisen', 'silver', 'silber', 'blackmetal', 'schwarzmetall',
            'flametal', 'flammmetall', 'barren', 'erz', 'schrott',
        ])) {
            return ItemCategory::ERZ_METALL;
        }

        if ($this->containsAny($haystack, [
            'meat', 'fleisch', 'berry', 'beere', 'mushroom', 'pilz', 'carrot', 'karotte',
            'turnip', 'rübe', 'onion', 'zwiebel', 'barley', 'gerste', 'flour', 'mehl',
            'honey', 'honig', 'egg', 'ei ', 'fish', 'fisch', 'thistle', 'distel',
            'dandelion', 'löwenzahn', 'spice', 'gewürz', 'herb', 'kraut', 'fiddlehead',
            'vineberry', 'smoke puff', 'smoke_puff', 'sap', 'saft', 'jelly', 'gelee',
            'dough', 'teig', 'pie', 'pastete', 'stew', 'eintopf', 'soup', 'suppe',
        ])) {
            return ItemCategory::ZUTAT;
        }

        if ($this->containsAny($haystack, [
            'gland', 'drüse', 'eye', 'auge', 'hide', 'haut', 'pelt', 'fell',
            'leather', 'leder', 'bone', 'knochen', 'fang', 'zahn', 'claw', 'klaue',
            'scale', 'schuppe', 'chitin', 'carapace', 'panzer', 'entrails', 'eingeweide',
            'ooze', 'schleim', 'blood', 'blut', 'needle', 'nadel', 'feather', 'feder',
            'core', 'kern', 'guck', 'mandible', 'bile', 'galle', 'troll', 'wolf',
            'lox', 'deer', 'boar', 'neck', 'greydwarf', 'grauzwerg', 'draugr',
            'skeleton', 'surtling', 'wisp', 'eitr', 'morgen', 'asksvin', 'bonemaw',
        ])) {
            return ItemCategory::MONSTER_DROP;
        }

        return ItemCategory::ROHSTOFF;
    }

    /**
     * Liefert die passende Fallback-Stackgröße, falls die Wiki-Infobox keinen expliziten Wert enthält.
     */
    public function fallbackStackSize(string $jotunnType, ItemCategory $category): int
    {
        if (in_array($jotunnType, self::EQUIPMENT_TYPES, true)) {
            return 1;
        }

        if ($jotunnType === 'Ammo' || $jotunnType === 'AmmoNonEquipable') {
            return 100;
        }

        return $category->defaultStackSize();
    }

    /**
     * Bestimmt den passenden `RecipeType` anhand von Ausgabe-Kategorie, Jötunn-Typ und Station.
     */
    public function mapRecipeType(
        ItemCategory $outputCategory,
        string $outputJotunnType,
        ?string $stationName
    ): RecipeType {
        if ($outputCategory === ItemCategory::MET) {
            return RecipeType::MET;
        }

        if ($outputJotunnType === 'Ammo' || $outputJotunnType === 'AmmoNonEquipable') {
            return RecipeType::MUNITION;
        }

        if (in_array($outputJotunnType, ['Helmet', 'Chest', 'Legs', 'Shoulder'], true)) {
            return RecipeType::RUESTUNG;
        }

        if (in_array($outputJotunnType, ['Tool', 'Torch'], true)) {
            return RecipeType::WERKZEUG;
        }

        if (in_array($outputJotunnType, ['OneHandedWeapon', 'TwoHandedWeapon', 'TwoHandedWeaponLeft', 'Bow', 'Shield', 'Attach_Atgeir'], true)) {
            return RecipeType::WAFFE;
        }

        if (
            $outputCategory === ItemCategory::NAHRUNG
            || $outputCategory === ItemCategory::ZUTAT
            || in_array($stationName, ['Kessel', 'Vorbereitungstisch', 'Steinofen', 'Kochstation', 'Eiserne Kochstation'], true)
        ) {
            return RecipeType::KOCHEN;
        }

        if ($stationName === 'Met-Mischkessel' || $stationName === 'Met-Gärfass') {
            return RecipeType::MET;
        }

        return RecipeType::SONSTIGES;
    }

    /**
     * Normalisiert ein Jötunn-Lokalisierungs-Token (`$item_wood` / `item_wood` -> `item_wood`).
     */
    public function normalizeToken(string $raw): string
    {
        return strtolower(ltrim(trim($raw), '$'));
    }

    /**
     * Bereinigt Unity-Rich-Text-Tags (`<color=...>`) und normalisiert Leerzeichen.
     */
    public function cleanGameText(string $raw): string
    {
        $withoutUnityTags = preg_replace('/<\/?(?:color|size|b|i|material|quad)\b[^>]*>/iu', '', $raw) ?? $raw;
        $collapsed = preg_replace('/\s+/u', ' ', $withoutUnityTags) ?? $withoutUnityTags;

        return trim($collapsed);
    }

    /**
     * Parst die verschachtelte Ressourcen-Spalte einer Zeile in `recipe-list.html`
     * in `level (1..4) => [englishResourceName => qty]`.
     *
     * @return array<int, array<string, int>>
     */
    private function parseRecipeResourcesCell(DOMXPath $xpath, DOMElement $cell): array
    {
        /** @var array<int, array<string, int>> $levels */
        $levels = [];

        $nestedTables = $xpath->query('.//table', $cell);
        if ($nestedTables !== false && $nestedTables->length > 0) {
            $innerTable = $nestedTables->item(0);
            if ($innerTable instanceof DOMElement) {
                $innerRows = $xpath->query('./tbody/tr', $innerTable);
                if ($innerRows === false || $innerRows->length === 0) {
                    $innerRows = $xpath->query('./tr', $innerTable);
                }

                if ($innerRows !== false) {
                    foreach ($innerRows as $innerRow) {
                        if (!$innerRow instanceof DOMElement) {
                            continue;
                        }

                        $innerCells = $xpath->query('./td', $innerRow);
                        if ($innerCells === false || $innerCells->length < 2) {
                            continue;
                        }

                        $resourceName = $this->cleanGameText($this->cellText($innerCells, 0));
                        if ($resourceName === '') {
                            continue;
                        }

                        // Spalte 1 = Level 1 (Basis), Spalte 2 = Level 2, Spalte 3 = Level 3, Spalte 4 = Level 4
                        for ($col = 1; $col < $innerCells->length; $col++) {
                            $rawQty = $this->cellText($innerCells, $col);
                            if (!ctype_digit($rawQty)) {
                                continue;
                            }

                            $qty = (int) $rawQty;
                            if ($qty > 0 && $qty <= 65535) {
                                $levels[$col][$resourceName] = $qty;
                            }
                        }
                    }
                }
            }

            return $levels;
        }

        // Fallback für einfache Text-/Listen-Zellen ohne verschachtelte Tabelle
        $listItems = $xpath->query('.//li', $cell);
        $lines = [];
        if ($listItems !== false && $listItems->length > 0) {
            foreach ($listItems as $li) {
                $lines[] = $this->cleanGameText($li->textContent);
            }
        } else {
            $rawLines = preg_split('/\R+/', $cell->textContent) ?: [];
            foreach ($rawLines as $line) {
                $cleaned = $this->cleanGameText($line);
                if ($cleaned !== '') {
                    $lines[] = $cleaned;
                }
            }
        }

        foreach ($lines as $line) {
            if (preg_match('/^(\d+)\s*[×x]?\s+(.+)$/u', $line, $m) === 1) {
                $qty = (int) $m[1];
                $resName = trim($m[2]);
                if ($qty > 0 && $resName !== '') {
                    $levels[1][$resName] = $qty;
                }
            } elseif (preg_match('/^(.+?)\s*[:×x]\s*(\d+)$/u', $line, $m) === 1) {
                $resName = trim($m[1]);
                $qty = (int) $m[2];
                if ($qty > 0 && $resName !== '') {
                    $levels[1][$resName] = $qty;
                }
            }
        }

        return $levels;
    }

    /**
     * Prüft, ob eine Zeile aus `item-list.html` ein echtes, im Spiel nutzbares Spieler-Item ist.
     */
    private function isPlayerItem(
        string $prefabId,
        string $rawToken,
        string $englishName,
        string $jotunnType
    ): bool {
        if ($prefabId === '' || $englishName === '' || strcasecmp($englishName, 'NULL') === 0) {
            return false;
        }

        $normalizedToken = strtolower(trim($rawToken));
        if (!str_starts_with($normalizedToken, '$item_') && !str_starts_with($normalizedToken, 'item_')) {
            return false;
        }

        if ($jotunnType === '' || $jotunnType === 'Customization' || $jotunnType === 'None') {
            return false;
        }

        $prefabLower = strtolower($prefabId);
        if (
            str_contains($prefabLower, 'cheat')
            || str_contains($prefabLower, 'test')
            || str_ends_with($prefabLower, '_npc')
        ) {
            return false;
        }

        return true;
    }

    private function isExcludedRecipeId(string $recipeId): bool
    {
        $lower = strtolower($recipeId);

        return str_contains($lower, 'cheat')
            || str_contains($lower, 'test')
            || str_ends_with($lower, '_npc');
    }

    /**
     * Erzeugt einen UTF-8-sicheren DOMXPath-Parser für externe HTML-Seiten.
     */
    private function createXPath(string $html): DOMXPath
    {
        $prevErrors = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            // Explizites UTF-8-Präfix verhindert Umlaut-Fehlinterpretation durch DOMDocument::loadHTML
            $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);

            return new DOMXPath($dom);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevErrors);
        }
    }

    /**
     * Erkennt Spaltenindizes dynamisch über `<thead>/tr/th` mit sicherem Positions-Fallback.
     *
     * @param array<string, int> $defaults
     * @return array<string, int>
     */
    private function detectColumnMap(DOMXPath $xpath, DOMElement $table, array $defaults): array
    {
        $map = $defaults;
        $headerCells = $xpath->query('./thead/tr[1]/th', $table);
        if ($headerCells === false || $headerCells->length === 0) {
            return $map;
        }

        for ($i = 0; $i < $headerCells->length; $i++) {
            $node = $headerCells->item($i);
            if (!$node instanceof DOMElement) {
                continue;
            }

            $header = strtolower(trim($node->textContent));
            foreach (array_keys($defaults) as $key) {
                if (str_contains($header, $key)) {
                    $map[$key] = $i;
                }
            }
        }

        return $map;
    }

    /**
     * @param \DOMNodeList<\DOMNode> $cells
     */
    private function cellText(\DOMNodeList $cells, int $index): string
    {
        $node = $cells->item($index);

        return $node !== null ? trim($node->textContent) : '';
    }

    /**
     * @param array<string, mixed> $page
     */
    private function extractPageWikitext(array $page): string
    {
        $revisions = $page['revisions'] ?? null;
        if (!is_array($revisions) || !isset($revisions[0]) || !is_array($revisions[0])) {
            return '';
        }

        $rev = $revisions[0];
        if (isset($rev['slots']['main']['*']) && is_string($rev['slots']['main']['*'])) {
            return $rev['slots']['main']['*'];
        }

        return isset($rev['*']) && is_string($rev['*']) ? $rev['*'] : '';
    }

    /**
     * @param list<string> $needles
     */
    private function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }
}