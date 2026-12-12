<?php

declare(strict_types=1);

namespace ValheimWms\Controller;

use ValheimWms\Core\View;
use ValheimWms\Model\Chest;
use ValheimWms\Model\Item;
use ValheimWms\Model\Recipe;
use ValheimWms\Repository\ChestRepository;
use ValheimWms\Repository\ItemRepository;
use ValheimWms\Repository\RecipeRepository;
use ValheimWms\Service\RecipeCraftabilityService;
use ValheimWms\Service\SmartSearchService;

/**
 * JSON-API-Controller für die systemweite intelligente Live-Suche (ADR-0002).
 */
final class SearchController
{
    private const DEFAULT_LIMIT = 10;
    private const MAX_LIMIT = 25;

    public function __construct(
        private readonly ChestRepository $chestRepository,
        private readonly ItemRepository $itemRepository,
        private readonly RecipeRepository $recipeRepository,
        private readonly RecipeCraftabilityService $craftabilityService,
        private readonly SmartSearchService $smartSearch,
        private readonly View $view
    ) {
    }

    /**
     * Globale Schnellsuche über aktive Items und Lagerplätze (z. B. Header-Suchfeld).
     *
     * GET /api/search/global?q=...&limit=...
     */
    public function global(): void
    {
        $query = trim((string) ($_GET['q'] ?? ''));
        $limit = $this->parseLimit($_GET['limit'] ?? null);

        if ($query === '') {
            $this->sendJson([
                'query'   => '',
                'results' => [],
            ]);
            return;
        }

        /** @var list<array{
         *     kind: 'item'|'chest'|'recipe',
         *     object: Item|Chest|Recipe,
         *     primary: string,
         *     secondary: list<?string>
         * }> $candidates
         */
        $candidates = [];

        // Items ohne Fundort-Batch laden (Fundorte erst für die Top-Treffer nachladen)
        foreach ($this->itemRepository->findAll(false, null, false) as $item) {
            $candidates[] = [
                'kind'      => 'item',
                'object'    => $item,
                'primary'   => $item->name,
                'secondary' => $item->searchableSecondaryTexts(),
            ];
        }

        foreach ($this->chestRepository->findAll(false) as $chest) {
            $candidates[] = [
                'kind'      => 'chest',
                'object'    => $chest,
                'primary'   => $chest->name,
                'secondary' => $chest->searchableSecondaryTexts(),
            ];
        }

        $activeRecipes = $this->recipeRepository->findAll(false, null, null, true);
        foreach ($activeRecipes as $recipe) {
            $candidates[] = [
                'kind'      => 'recipe',
                'object'    => $recipe,
                'primary'   => $recipe->name,
                'secondary' => $recipe->searchableSecondaryTexts(),
            ];
        }

        $ranked = $this->smartSearch->rank(
            $candidates,
            $query,
            static fn (array $entry): string => $entry['primary'],
            static fn (array $entry): array => $entry['secondary'],
            $limit
        );

        // BOM-Analyse ausschließlich für die wenigen Gewinner-Rezepte ausführen
        /** @var list<Recipe> $winningRecipes */
        $winningRecipes = [];
        foreach ($ranked as $entry) {
            if ($entry['object'] instanceof Recipe) {
                $winningRecipes[] = $entry['object'];
            }
        }

        $craftabilityMap = $winningRecipes !== []
            ? $this->craftabilityService->analyze($activeRecipes, $winningRecipes)
            : [];

        $results = [];
        foreach ($ranked as $entry) {
            $obj = $entry['object'];
            if ($obj instanceof Item) {
                $hydrated = $obj->totalQty > 0
                    ? ($this->itemRepository->findById($obj->id, true) ?? $obj)
                    : $obj;
                $results[] = $this->formatItemResult($hydrated);
            } elseif ($obj instanceof Chest) {
                $results[] = $this->formatChestResult($obj);
            } elseif ($obj instanceof Recipe) {
                $results[] = $this->formatRecipeResult($obj, $craftabilityMap[$obj->id] ?? null);
            }
        }

        $this->sendJson([
            'query'   => $query,
            'results' => $results,
        ]);
    }

    /**
     * Intelligente Live-Suche speziell für Lagerplätze (Listenfilter & Combobox-Auswahl).
     *
     * GET /api/search/chests?q=...&limit=...&include_inactive=0|1
     */
    public function chests(): void
    {
        $query = trim((string) ($_GET['q'] ?? ''));
        $limit = $this->parseLimit($_GET['limit'] ?? null);
        $includeInactive = ((string) ($_GET['include_inactive'] ?? '0')) === '1';
        $putawayOnly = ((string) ($_GET['putaway_only'] ?? '0')) === '1';

        $rawExclude = isset($_GET['exclude_chest_id']) && is_string($_GET['exclude_chest_id'])
            ? trim($_GET['exclude_chest_id'])
            : '';
        $excludeChestId = ($rawExclude !== '' && ctype_digit($rawExclude)) ? (int) $rawExclude : null;

        $chests = $this->chestRepository->findAll($includeInactive);
        if ($putawayOnly || $excludeChestId !== null) {
            $chests = array_values(array_filter(
                $chests,
                static function (Chest $chest) use ($putawayOnly, $excludeChestId): bool {
                    if ($excludeChestId !== null && $chest->id === $excludeChestId) {
                        return false;
                    }
                    if ($putawayOnly && !$chest->storageType->allowsDirectPutaway()) {
                        return false;
                    }

                    return true;
                }
            ));
        }

        $ranked = $this->smartSearch->rank(
            $chests,
            $query,
            static fn (Chest $chest): string => $chest->name,
            static fn (Chest $chest): array => $chest->searchableSecondaryTexts(),
            $limit
        );

        $results = [];
        foreach ($ranked as $chest) {
            $results[] = $this->formatChestResult($chest);
        }

        $this->sendJson([
            'query'   => $query,
            'results' => $results,
        ]);
    }

    /**
     * Intelligente Live-Suche speziell für Items (Listenfilter & Combobox-Auswahl).
     *
     * GET /api/search/items?q=...&limit=...&include_inactive=0|1
     */
    public function items(): void
    {
        $query = trim((string) ($_GET['q'] ?? ''));
        $limit = $this->parseLimit($_GET['limit'] ?? null);
        $includeInactive = ((string) ($_GET['include_inactive'] ?? '0')) === '1';

        $items = $this->itemRepository->findAll($includeInactive, null, false);
        $ranked = $this->smartSearch->rank(
            $items,
            $query,
            static fn (Item $item): string => $item->name,
            static fn (Item $item): array => $item->searchableSecondaryTexts(),
            $limit
        );

        $results = [];
        foreach ($ranked as $item) {
            $hydrated = $item->totalQty > 0
                ? ($this->itemRepository->findById($item->id, true) ?? $item)
                : $item;
            $results[] = $this->formatItemResult($hydrated);
        }

        $this->sendJson([
            'query'   => $query,
            'results' => $results,
        ]);
    }

    /**
     * Intelligente Live-Suche speziell für Rezepte (inkl. Zutatensuche über sekundäre Texte).
     *
     * GET /api/search/recipes?q=...&limit=...&include_inactive=0|1
     */
    public function recipes(): void
    {
        $query = trim((string) ($_GET['q'] ?? ''));
        $limit = $this->parseLimit($_GET['limit'] ?? null);
        $includeInactive = ((string) ($_GET['include_inactive'] ?? '0')) === '1';

        $recipes = $this->recipeRepository->findAll($includeInactive, null, null, true);
        $ranked = $this->smartSearch->rank(
            $recipes,
            $query,
            static fn (Recipe $recipe): string => $recipe->name,
            static fn (Recipe $recipe): array => $recipe->searchableSecondaryTexts(),
            $limit
        );

        $activeRecipes = $includeInactive
            ? array_values(array_filter($recipes, static fn (Recipe $r): bool => $r->isActive))
            : $recipes;
        $craftabilityMap = $this->craftabilityService->analyze($activeRecipes, $ranked);

        $results = [];
        foreach ($ranked as $recipe) {
            $results[] = $this->formatRecipeResult($recipe, $craftabilityMap[$recipe->id] ?? null);
        }

        $this->sendJson([
            'query'   => $query,
            'results' => $results,
        ]);
    }

    /**
     * Formatiert einen Lagerplatz für das einheitliche Such-Dropdown-Schema.
     *
     * @return array{
     *     id: int,
     *     type: string,
     *     typeLabel: string,
     *     label: string,
     *     sublabel: string,
     *     meta: string,
     *     url: string
     * }
     */
    private function formatChestResult(Chest $chest): array
    {
        $parts = [];
        if ($chest->code !== null) {
            $parts[] = '[' . $chest->code . ']';
        }
        if ($chest->location !== null) {
            $parts[] = $chest->location;
        }
        if (!$chest->storageType->isStandard()) {
            $parts[] = $chest->storageType->label();
        }
        $parts[] = $chest->typeSummary();
        $parts[] = sprintf('%d/%d Slots', $chest->usedSlots, $chest->slotCapacity);

        return [
            'id'        => $chest->id,
            'type'      => 'chest',
            'typeLabel' => 'Lagerplatz',
            'label'     => $chest->name,
            'sublabel'  => implode(' · ', $parts),
            'meta'      => number_format($chest->totalUnits, 0, ',', '.') . ' Stk.',
            'url'       => $this->view->url('/chests/' . $chest->id),
            'freeSlots' => $chest->freeSlots(),
        ];
    }

    /**
     * Formatiert ein Item inklusive Fundort-Zusammenfassung für das Such-Dropdown-Schema.
     *
     * @return array{
     *     id: int,
     *     type: string,
     *     typeLabel: string,
     *     label: string,
     *     sublabel: string,
     *     meta: string,
     *     url: string
     * }
     */
    private function formatItemResult(Item $item): array
    {
        $locationSummary = $item->locationsSummary(3);
        $stockInfo = $locationSummary !== ''
            ? 'Liegt in: ' . $locationSummary
            : 'Nicht auf Lager';

        return [
            'id'        => $item->id,
            'type'      => 'item',
            'typeLabel' => 'Item',
            'label'     => $item->name,
            'sublabel'  => $item->category->label() . ' · ' . $stockInfo,
            'meta'      => number_format($item->totalQty, 0, ',', '.') . ' Stk.',
            'url'       => $this->view->url('/items/' . $item->id),
        ];
    }

    /**
     * Formatiert ein Rezept inklusive mehrstufigem Herstellbarkeits-Status für das Such-Dropdown-Schema.
     *
     * @param array{
     *     directMax: int,
     *     withPrecursorsMax: int,
     *     status: 'direct'|'precursor'|'missing'|'inactive',
     *     ingredients: array<int, mixed>
     * }|null $craftability
     * @return array{
     *     id: int,
     *     type: string,
     *     typeLabel: string,
     *     label: string,
     *     sublabel: string,
     *     meta: string,
     *     url: string
     * }
     */
    private function formatRecipeResult(Recipe $recipe, ?array $craftability = null): array
    {
        $directMax = $craftability['directMax'] ?? ($recipe->isActive ? $recipe->maxCraftable() : 0);
        $withPrecursorsMax = $craftability['withPrecursorsMax'] ?? $directMax;

        if (!$recipe->isActive) {
            $meta = 'Inaktiv';
        } elseif ($directMax > 0) {
            $meta = number_format($directMax, 0, ',', '.') . '× machbar';
        } elseif ($withPrecursorsMax > 0) {
            $meta = number_format($withPrecursorsMax, 0, ',', '.') . '× (Vorstufe)';
        } else {
            $meta = 'Fehlt Material';
        }

        return [
            'id'        => $recipe->id,
            'type'      => 'recipe',
            'typeLabel' => 'Rezept',
            'label'     => $recipe->name,
            'sublabel'  => $recipe->recipeType->label() . ' · ' . $recipe->stationDisplay(),
            'meta'      => $meta,
            'url'       => $this->view->url('/recipes/' . $recipe->id),
        ];
    }

    /**
     * Liest und begrenzt den optionalen `limit`-Parameter sicher.
     */
    private function parseLimit(mixed $raw): int
    {
        if (!is_scalar($raw)) {
            return self::DEFAULT_LIMIT;
        }

        $parsed = (int) $raw;
        if ($parsed <= 0) {
            return self::DEFAULT_LIMIT;
        }

        return min(self::MAX_LIMIT, $parsed);
    }

    /**
     * Sendet eine UTF-8-JSON-Antwort mit deaktiviertem Caching.
     *
     * @param array<string, mixed> $payload
     */
    private function sendJson(array $payload, int $statusCode = 200): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, max-age=0');
        echo json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }
}