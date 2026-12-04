<?php

declare(strict_types=1);

/**
 * Kompakte Rezept- & Crafting-Übersicht (/recipes).
 *
 * @var \ValheimWms\Core\View $view
 * @var string $csrfToken
 * @var list<\ValheimWms\Model\Recipe> $recipes
 * @var int $craftableTotal
 * @var int $precursorTotal
 * @var array<int, array{
 *     directMax: int,
 *     withPrecursorsMax: int,
 *     status: 'direct'|'precursor'|'missing'|'inactive',
 *     ingredients: array<int, array{
 *         status: 'ok'|'craftable'|'missing',
 *         directQty: int,
 *         missingDirectQty: int,
 *         craftableQty: int,
 *         producerRecipeId: ?int,
 *         producerRecipeName: ?string
 *     }>
 * }> $craftabilityMap
 * @var array<string, string> $recipeTypeOptions
 * @var list<array{id: int, name: string}> $stations
 * @var array{
 *     q: string,
 *     type: string,
 *     station_id: ?int,
 *     status: 'all'|'craftable'|'precursor'|'missing',
 *     inactive: bool
 * } $filters
 */

$count = count($recipes);
$countLabel = $count === 1 ? '1 Rezept' : number_format($count, 0, ',', '.') . ' Rezepte';
$hasActiveFilter = $filters['q'] !== ''
    || $filters['type'] !== ''
    || $filters['station_id'] !== null
    || $filters['status'] !== 'all'
    || $filters['inactive'];

/**
 * Erzeugt eine /recipes-URL unter Beibehaltung der übrigen Filterparameter.
 *
 * @param array<string, int|string|null> $overrides
 */
$buildRecipesUrl = static function (array $overrides = []) use ($view, $filters): string {
    $query = [
        'q'          => $filters['q'] !== '' ? $filters['q'] : null,
        'type'       => $filters['type'] !== '' ? $filters['type'] : null,
        'station_id' => $filters['station_id'],
        'status'     => $filters['status'] !== 'all' ? $filters['status'] : null,
        'inactive'   => $filters['inactive'] ? '1' : null,
    ];

    foreach ($overrides as $key => $val) {
        $query[$key] = $val;
    }

    $filtered = array_filter(
        $query,
        static fn (mixed $v): bool => $v !== null && $v !== ''
    );

    $base = $view->url('/recipes');

    return $filtered === [] ? $base : $base . '?' . http_build_query($filtered);
};
?>

<section class="page-header" aria-labelledby="recipes-heading">
    <div class="page-header-text">
        <h1 id="recipes-heading">Rezepte &amp; Crafting</h1>
        <p class="page-subtitle">
            <?= $view->e($countLabel) ?> angezeigt ·
            <strong><?= $view->e(number_format($craftableTotal, 0, ',', '.')) ?></strong> sofort herstellbar ·
            <strong><?= $view->e(number_format($precursorTotal, 0, ',', '.')) ?></strong> mit Vorstufen
        </p>
    </div>
    <div>
        <a class="btn btn--primary" href="<?= $view->e($view->url('/recipes/create')) ?>">
            + Neues Rezept
        </a>
    </div>
</section>

<section class="section" aria-label="Rezepte filtern und suchen">
    <form class="card filter-bar" method="get" action="<?= $view->e($view->url('/recipes')) ?>">
        <?php if ($filters['status'] !== 'all'): ?>
            <input type="hidden" name="status" value="<?= $view->e($filters['status']) ?>">
        <?php endif; ?>

        <div class="recipe-filter-grid">
            <div class="form-group">
                <label class="form-label" for="recipe-search">Intelligente Suche (Rezept oder Zutat)</label>
                <div
                    class="smart-search"
                    data-smart-search
                    data-endpoint="<?= $view->e($view->url('/api/search/recipes')) ?>"
                    data-mode="filter"
                    data-include-inactive="<?= $filters['inactive'] ? '1' : '0' ?>"
                >
                    <input
                        id="recipe-search"
                        type="search"
                        name="q"
                        class="form-control"
                        value="<?= $view->e($filters['q']) ?>"
                        placeholder="z. B. Hirscheintopf, Eisenschwert oder auge …"
                        autocomplete="off"
                        role="combobox"
                        aria-autocomplete="list"
                        aria-expanded="false"
                        aria-controls="recipe-search-listbox"
                        data-smart-search-input
                    >
                    <ul
                        id="recipe-search-listbox"
                        class="smart-search__list"
                        role="listbox"
                        aria-label="Rezept-Vorschläge"
                        hidden
                        data-smart-search-list
                    ></ul>
                </div>
            </div>

            <div class="form-group">
                <label class="form-label" for="recipe-type-filter">Typ</label>
                <select id="recipe-type-filter" name="type" class="form-control">
                    <option value="">Alle Typen</option>
                    <?php foreach ($recipeTypeOptions as $value => $label): ?>
                        <option
                            value="<?= $view->e($value) ?>"
                            <?= $filters['type'] === $value ? 'selected' : '' ?>
                        >
                            <?= $view->e($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label" for="recipe-station-filter">Station</label>
                <select id="recipe-station-filter" name="station_id" class="form-control">
                    <option value="">Alle Stationen</option>
                    <?php foreach ($stations as $station): ?>
                        <option
                            value="<?= $view->e($station['id']) ?>"
                            <?= $filters['station_id'] === $station['id'] ? 'selected' : '' ?>
                        >
                            <?= $view->e($station['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group filter-bar__actions">
                <label class="checkbox-label" for="recipe-inactive-filter">
                    <input
                        id="recipe-inactive-filter"
                        type="checkbox"
                        name="inactive"
                        value="1"
                        <?= $filters['inactive'] ? 'checked' : '' ?>
                    >
                    <span>Inaktive anzeigen</span>
                </label>

                <div class="row-actions">
                    <button type="submit" class="btn btn--primary btn--sm">Filtern</button>
                    <?php if ($hasActiveFilter): ?>
                        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/recipes')) ?>">
                            Zurücksetzen
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </form>
</section>

<section class="section" aria-label="Liste der Rezepte">
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Crafting-Übersicht</h2>
            <nav class="mode-tabs" aria-label="Herstellbarkeits-Filter">
                <a
                    class="mode-tab<?= $filters['status'] === 'all' ? ' is-active' : '' ?>"
                    href="<?= $view->e($buildRecipesUrl(['status' => null])) ?>"
                    <?= $filters['status'] === 'all' ? 'aria-current="page"' : '' ?>
                >
                    Alle
                </a>
                <a
                    class="mode-tab<?= $filters['status'] === 'craftable' ? ' is-active' : '' ?>"
                    href="<?= $view->e($buildRecipesUrl(['status' => 'craftable'])) ?>"
                    <?= $filters['status'] === 'craftable' ? 'aria-current="page"' : '' ?>
                >
                    Sofort herstellbar (<?= $view->e($craftableTotal) ?>)
                </a>
                <a
                    class="mode-tab<?= $filters['status'] === 'precursor' ? ' is-active' : '' ?>"
                    href="<?= $view->e($buildRecipesUrl(['status' => 'precursor'])) ?>"
                    <?= $filters['status'] === 'precursor' ? 'aria-current="page"' : '' ?>
                >
                    Mit Vorstufen (<?= $view->e($precursorTotal) ?>)
                </a>
                <a
                    class="mode-tab<?= $filters['status'] === 'missing' ? ' is-active' : '' ?>"
                    href="<?= $view->e($buildRecipesUrl(['status' => 'missing'])) ?>"
                    <?= $filters['status'] === 'missing' ? 'aria-current="page"' : '' ?>
                >
                    Fehlt Material
                </a>
            </nav>
        </div>

        <?php if ($recipes === []): ?>
            <div class="empty-state">
                <?php if ($hasActiveFilter): ?>
                    <p>Keine Rezepte für die aktuelle Suche/Filterung gefunden.</p>
                    <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/recipes')) ?>">
                        Alle aktiven Rezepte anzeigen
                    </a>
                <?php else: ?>
                    <p>Es wurden noch keine Rezepte angelegt.</p>
                    <a class="btn btn--primary btn--sm" href="<?= $view->e($view->url('/recipes/create')) ?>">
                        Erstes Rezept anlegen
                    </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table data-table--compact">
                    <thead>
                        <tr>
                            <th scope="col">Rezept</th>
                            <th scope="col">Typ &amp; Station</th>
                            <th scope="col">Zutaten</th>
                            <th scope="col" class="text-right">Herstellbar</th>
                            <th scope="col" class="text-right">Aktionen</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recipes as $recipe): ?>
                            <?php
                            $analysis = $craftabilityMap[$recipe->id] ?? null;
                            $maxCraftable = $analysis['directMax'] ?? ($recipe->isActive ? $recipe->maxCraftable() : 0);
                            $withPrecursorsMax = $analysis['withPrecursorsMax'] ?? $maxCraftable;
                            $recipeStatus = $analysis['status']
                                ?? ($recipe->isActive ? ($maxCraftable > 0 ? 'direct' : 'missing') : 'inactive');
                            $outputLabel = $recipe->outputDisplay();
                            ?>
                            <tr class="<?= $recipe->isActive ? '' : 'is-inactive' ?>">
                                <td>
                                    <div class="table-cell-title">
                                        <a href="<?= $view->e($view->url('/recipes/' . $recipe->id)) ?>">
                                            <strong><?= $view->e($recipe->name) ?></strong>
                                        </a>
                                        <?php if (!$recipe->isActive): ?>
                                            <span class="badge badge--neutral">Inaktiv</span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($outputLabel !== null): ?>
                                        <div class="table-cell-sub text-muted">
                                            Basis-Ertrag: <?= $view->e($outputLabel) ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($recipe->notes !== null): ?>
                                        <div class="table-cell-sub text-muted">
                                            <?= $view->e($recipe->notes) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-nowrap">
                                    <div>
                                        <span class="badge badge--neutral">
                                            <?= $view->e($recipe->recipeType->label()) ?>
                                        </span>
                                    </div>
                                    <div class="table-cell-sub text-muted">
                                        <?= $view->e($recipe->stationDisplay()) ?>
                                    </div>
                                </td>
                                <td>
                                    <?php if ($recipe->ingredients === []): ?>
                                        <span class="text-muted">Keine Zutaten</span>
                                    <?php else: ?>
                                        <div class="ingredient-pill-list">
                                            <?php foreach ($recipe->ingredients as $ing): ?>
                                                <?php
                                                $ingInfo = $analysis['ingredients'][$ing->itemId] ?? null;
                                                $ingStatus = $ingInfo['status']
                                                    ?? (($ing->itemIsActive && $ing->isSatisfied(1)) ? 'ok' : 'missing');

                                                $pillClass = match ($ingStatus) {
                                                    'ok'        => 'ingredient-pill--ok',
                                                    'craftable' => 'ingredient-pill--craftable',
                                                    default     => 'ingredient-pill--missing',
                                                };

                                                if (
                                                    $ingStatus === 'craftable'
                                                    && isset($ingInfo['producerRecipeId'])
                                                    && $ingInfo['producerRecipeId'] !== null
                                                ) {
                                                    $pillHref = $view->url('/recipes/' . $ingInfo['producerRecipeId']);
                                                    $pillTitle = sprintf(
                                                        '%s auf Lager – aber %s× über Rezept „%s“ herstellbar (Klick öffnet Vorstufe)',
                                                        number_format($ing->availableQty, 0, ',', '.'),
                                                        number_format($ingInfo['craftableQty'], 0, ',', '.'),
                                                        $ingInfo['producerRecipeName'] ?? 'Vorstufe'
                                                    );
                                                } else {
                                                    $pillHref = $view->url('/items/' . $ing->itemId);
                                                    $locInfo = $ing->locationsSummary(2);
                                                    $pillTitle = 'Vorhanden: '
                                                        . number_format($ing->availableQty, 0, ',', '.')
                                                        . ' Stk.'
                                                        . ($locInfo !== '' ? ' (' . $locInfo . ')' : '');
                                                }
                                                ?>
                                                <a
                                                    class="ingredient-pill <?= $view->e($pillClass) ?>"
                                                    href="<?= $view->e($pillHref) ?>"
                                                    title="<?= $view->e($pillTitle) ?>"
                                                >
                                                    <?= $view->e($ing->requiredQty) ?>× <?= $view->e($ing->itemName) ?>
                                                </a>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right text-nowrap">
                                    <?php if (!$recipe->isActive): ?>
                                        <span class="badge badge--neutral">Inaktiv</span>
                                    <?php elseif ($recipeStatus === 'direct'): ?>
                                        <span class="badge badge--success">
                                            <?= $view->e(number_format($maxCraftable, 0, ',', '.')) ?>× machbar
                                        </span>
                                    <?php elseif ($recipeStatus === 'precursor'): ?>
                                        <span class="badge badge--warning">
                                            <?= $view->e(number_format($withPrecursorsMax, 0, ',', '.')) ?>× (mit Vorstufe)
                                        </span>
                                        <?php $missingText = $recipe->missingSummary(1, 2); ?>
                                        <?php if ($missingText !== ''): ?>
                                            <div class="table-cell-sub text-muted">
                                                Vorstufe: <?= $view->e($missingText) ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge badge--error">Fehlt Material</span>
                                        <?php $missingText = $recipe->missingSummary(1, 2); ?>
                                        <?php if ($missingText !== ''): ?>
                                            <div class="table-cell-sub text-muted">
                                                Fehlt: <?= $view->e($missingText) ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right text-nowrap">
                                    <div class="row-actions row-actions--end">
                                        <?php if ($recipe->isActive && $maxCraftable > 0): ?>
                                            <a
                                                class="btn btn--primary btn--sm"
                                                href="<?= $view->e($view->url('/recipes/' . $recipe->id)) ?>"
                                            >
                                                Herstellen
                                            </a>
                                        <?php else: ?>
                                            <a
                                                class="btn btn--secondary btn--sm"
                                                href="<?= $view->e($view->url('/recipes/' . $recipe->id)) ?>"
                                            >
                                                Details
                                            </a>
                                        <?php endif; ?>

                                        <a
                                            class="btn btn--secondary btn--sm"
                                            href="<?= $view->e($view->url('/recipes/' . $recipe->id . '/edit')) ?>"
                                        >
                                            Bearbeiten
                                        </a>

                                        <form
                                            class="inline-form"
                                            method="post"
                                            action="<?= $view->e($view->url('/recipes/' . $recipe->id . '/toggle')) ?>"
                                        >
                                            <input
                                                type="hidden"
                                                name="_csrf_token"
                                                value="<?= $view->e($csrfToken) ?>"
                                            >
                                            <?php if ($recipe->isActive): ?>
                                                <button type="submit" class="btn btn--danger btn--sm">
                                                    Deaktivieren
                                                </button>
                                            <?php else: ?>
                                                <button type="submit" class="btn btn--secondary btn--sm">
                                                    Reaktivieren
                                                </button>
                                            <?php endif; ?>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>