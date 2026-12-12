<?php

declare(strict_types=1);

/**
 * Kompakter Item-Katalog (/items).
 *
 * @var \ValheimWms\Core\View $view
 * @var string $csrfToken
 * @var list<\ValheimWms\Model\Item> $items
 * @var int $lowStockTotal
 * @var int $fullStockTotal
 * @var array<string, string> $categoryOptions
 * @var array{q: string, category: string, stock_status: 'all'|'low'|'full', inactive: bool} $filters
 */

$count = count($items);
$countLabel = $count === 1 ? '1 Item' : number_format($count, 0, ',', '.') . ' Items';
$hasActiveFilter = $filters['q'] !== ''
    || $filters['category'] !== ''
    || $filters['stock_status'] !== 'all'
    || $filters['inactive'];

/**
 * Erzeugt eine /items-URL unter Beibehaltung der übrigen Filterparameter.
 *
 * @param array<string, string|null> $overrides
 */
$buildItemsUrl = static function (array $overrides = []) use ($view, $filters): string {
    $query = [
        'q'            => $filters['q'] !== '' ? $filters['q'] : null,
        'category'     => $filters['category'] !== '' ? $filters['category'] : null,
        'stock_status' => $filters['stock_status'] !== 'all' ? $filters['stock_status'] : null,
        'inactive'     => $filters['inactive'] ? '1' : null,
    ];

    foreach ($overrides as $k => $v) {
        $query[$k] = $v;
    }

    $filtered = array_filter(
        $query,
        static fn (mixed $v): bool => $v !== null && $v !== ''
    );

    $base = $view->url('/items');

    return $filtered === [] ? $base : $base . '?' . http_build_query($filtered);
};
?>

<section class="page-header" aria-labelledby="items-heading">
    <div class="page-header-text">
        <h1 id="items-heading">Items</h1>
        <p class="page-subtitle">
            <?= $view->e($countLabel) ?> angezeigt
            <?php if ($lowStockTotal > 0): ?>
                · <strong><?= $view->e(number_format($lowStockTotal, 0, ',', '.')) ?></strong> Nachschub nötig
            <?php endif; ?>
            <?php if ($fullStockTotal > 0): ?>
                · <strong><?= $view->e(number_format($fullStockTotal, 0, ',', '.')) ?></strong> genug auf Lager
            <?php endif; ?>
        </p>
    </div>
    <div>
        <a class="btn btn--primary" href="<?= $view->e($view->url('/items/create')) ?>">
            + Neues Item
        </a>
    </div>
</section>

<section class="section" aria-label="Items filtern und suchen">
    <form class="card filter-bar" method="get" action="<?= $view->e($view->url('/items')) ?>">
        <?php if ($filters['stock_status'] !== 'all'): ?>
            <input type="hidden" name="stock_status" value="<?= $view->e($filters['stock_status']) ?>">
        <?php endif; ?>
        <div class="filter-bar__grid">
            <div class="form-group filter-bar__search">
                <label class="form-label" for="item-search">Intelligente Suche</label>
                <div
                    class="smart-search"
                    data-smart-search
                    data-endpoint="<?= $view->e($view->url('/api/search/items')) ?>"
                    data-mode="filter"
                    data-include-inactive="<?= $filters['inactive'] ? '1' : '0' ?>"
                >
                    <input
                        id="item-search"
                        type="search"
                        name="q"
                        class="form-control"
                        value="<?= $view->e($filters['q']) ?>"
                        placeholder="z. B. Grauzwergen-Augen, auge oder Stein …"
                        autocomplete="off"
                        role="combobox"
                        aria-autocomplete="list"
                        aria-expanded="false"
                        aria-controls="item-search-listbox"
                        data-smart-search-input
                    >
                    <ul
                        id="item-search-listbox"
                        class="smart-search__list"
                        role="listbox"
                        aria-label="Item-Vorschläge"
                        hidden
                        data-smart-search-list
                    ></ul>
                </div>
            </div>

            <div class="form-group">
                <label class="form-label" for="item-category-filter">Kategorie</label>
                <select id="item-category-filter" name="category" class="form-control">
                    <option value="">Alle Kategorien</option>
                    <?php foreach ($categoryOptions as $value => $label): ?>
                        <option
                            value="<?= $view->e($value) ?>"
                            <?= $filters['category'] === $value ? 'selected' : '' ?>
                        >
                            <?= $view->e($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group filter-bar__actions">
                <label class="checkbox-label" for="item-inactive-filter">
                    <input
                        id="item-inactive-filter"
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
                        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/items')) ?>">
                            Zurücksetzen
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </form>
</section>

<section class="section" aria-label="Liste der Items">
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Item-Katalog</h2>
            <nav class="mode-tabs" aria-label="Bestandsgrenzen-Filter">
                <a
                    class="mode-tab<?= $filters['stock_status'] === 'all' ? ' is-active' : '' ?>"
                    href="<?= $view->e($buildItemsUrl(['stock_status' => null])) ?>"
                    <?= $filters['stock_status'] === 'all' ? 'aria-current="page"' : '' ?>
                >
                    Alle
                </a>
                <a
                    class="mode-tab<?= $filters['stock_status'] === 'low' ? ' is-active' : '' ?>"
                    href="<?= $view->e($buildItemsUrl(['stock_status' => 'low'])) ?>"
                    <?= $filters['stock_status'] === 'low' ? 'aria-current="page"' : '' ?>
                >
                    Nachschub nötig (<?= $view->e($lowStockTotal) ?>)
                </a>
                <a
                    class="mode-tab<?= $filters['stock_status'] === 'full' ? ' is-active' : '' ?>"
                    href="<?= $view->e($buildItemsUrl(['stock_status' => 'full'])) ?>"
                    <?= $filters['stock_status'] === 'full' ? 'aria-current="page"' : '' ?>
                >
                    Genug auf Lager (<?= $view->e($fullStockTotal) ?>)
                </a>
            </nav>
        </div>

        <?php if ($items === []): ?>
            <div class="empty-state">
                <?php if ($hasActiveFilter): ?>
                    <p>Keine Items für die aktuelle Suche/Filterung gefunden.</p>
                    <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/items')) ?>">
                        Alle aktiven Items anzeigen
                    </a>
                <?php else: ?>
                    <p>Es wurden noch keine Items angelegt.</p>
                    <a class="btn btn--primary btn--sm" href="<?= $view->e($view->url('/items/create')) ?>">
                        Erstes Item anlegen
                    </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table data-table--compact">
                    <thead>
                        <tr>
                            <th scope="col">Item</th>
                            <th scope="col">Kategorie</th>
                            <th scope="col" class="text-right">Stack</th>
                            <th scope="col" class="text-right">Gesamtbestand</th>
                            <th scope="col">Fundorte (Lagerplätze)</th>
                            <th scope="col">Status</th>
                            <th scope="col" class="text-right">Aktionen</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $item): ?>
                            <tr class="<?= $item->isActive ? '' : 'is-inactive' ?>">
                                <td>
                                    <div class="table-cell-title">
                                        <a href="<?= $view->e($view->url('/items/' . $item->id)) ?>">
                                            <strong><?= $view->e($item->name) ?></strong>
                                        </a>
                                    </div>
                                    <?php if ($item->notes !== null): ?>
                                        <div class="table-cell-sub text-muted">
                                            <?= $view->e($item->notes) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-nowrap">
                                    <span class="badge badge--neutral">
                                        <?= $view->e($item->category->label()) ?>
                                    </span>
                                </td>
                                <td class="text-right text-nowrap">
                                    <?= $view->e(number_format($item->stackSize, 0, ',', '.')) ?>
                                </td>
                                <td class="text-right text-nowrap">
                                    <div>
                                        <strong><?= $view->e(number_format($item->totalQty, 0, ',', '.')) ?></strong>
                                        <?php if ($item->totalQty > 0): ?>
                                            <span class="text-muted">
                                                (<?= $view->e($item->calculateRequiredSlots()) ?> Slots)
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($item->isActive && $item->isBelowMinStock()): ?>
                                        <div class="form-section-gap--xs">
                                            <span
                                                class="badge <?= $item->regularQty === 0 ? 'badge--error' : 'badge--warning' ?>"
                                                title="Regulärer Bestand: <?= $view->e(number_format($item->regularQty, 0, ',', '.')) ?> / Min: <?= $view->e(number_format((int) $item->minStock, 0, ',', '.')) ?>"
                                            >
                                                Nachschub (-<?= $view->e(number_format($item->missingToMinStock(), 0, ',', '.')) ?>)
                                            </span>
                                        </div>
                                    <?php elseif ($item->isActive && $item->isAtOrAboveMaxStock()): ?>
                                        <div class="form-section-gap--xs">
                                            <span
                                                class="badge badge--info"
                                                title="Regulärer Bestand: <?= $view->e(number_format($item->regularQty, 0, ',', '.')) ?> / Max: <?= $view->e(number_format((int) $item->maxStock, 0, ',', '.')) ?>"
                                            >
                                                Genug (≥ <?= $view->e(number_format((int) $item->maxStock, 0, ',', '.')) ?>)
                                            </span>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($item->minStock !== null || $item->maxStock !== null): ?>
                                        <div class="table-cell-sub text-muted">
                                            <?php
                                            $limitParts = [];
                                            if ($item->minStock !== null) {
                                                $limitParts[] = 'Min ' . number_format($item->minStock, 0, ',', '.');
                                            }
                                            if ($item->maxStock !== null) {
                                                $limitParts[] = 'Max ' . number_format($item->maxStock, 0, ',', '.');
                                            }
                                            if ($item->regularQty !== $item->totalQty) {
                                                $limitParts[] = 'Regulär ' . number_format($item->regularQty, 0, ',', '.');
                                            }
                                            ?>
                                            <?= $view->e(implode(' · ', $limitParts)) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($item->locations === []): ?>
                                        <span class="text-muted">Nicht auf Lager</span>
                                    <?php else: ?>
                                        <?php
                                        $visibleLocations = array_slice($item->locations, 0, 3);
                                        $remainingLocations = count($item->locations) - count($visibleLocations);
                                        ?>
                                        <?php foreach ($visibleLocations as $idx => $loc): ?>
                                            <?php if ($idx > 0): ?>, <?php endif; ?>
                                            <a href="<?= $view->e($view->url('/chests/' . $loc['chestId'])) ?>">
                                                <?= $view->e($loc['chestName']) ?>
                                            </a>
                                            <span class="text-muted">
                                                (<?= $view->e(number_format($loc['quantity'], 0, ',', '.')) ?>)
                                            </span>
                                        <?php endforeach; ?>
                                        <?php if ($remainingLocations > 0): ?>
                                            <span class="text-muted">
                                                +<?= $view->e($remainingLocations) ?> weitere
                                            </span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($item->isActive): ?>
                                        <span class="badge badge--success">Aktiv</span>
                                    <?php else: ?>
                                        <span class="badge badge--neutral">Inaktiv</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right text-nowrap">
                                    <div class="row-actions row-actions--end">
                                        <a
                                            class="btn btn--secondary btn--sm"
                                            href="<?= $view->e($view->url('/items/' . $item->id . '/edit')) ?>"
                                        >
                                            Bearbeiten
                                        </a>

                                        <form
                                            class="inline-form"
                                            method="post"
                                            action="<?= $view->e($view->url('/items/' . $item->id . '/toggle')) ?>"
                                        >
                                            <input
                                                type="hidden"
                                                name="_csrf_token"
                                                value="<?= $view->e($csrfToken) ?>"
                                            >
                                            <?php if ($item->isActive): ?>
                                                <button
                                                    type="submit"
                                                    class="btn btn--danger btn--sm"
                                                    <?= $item->totalQty > 0 ? 'disabled title="Items mit positivem Bestand können nicht deaktiviert werden"' : '' ?>
                                                >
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