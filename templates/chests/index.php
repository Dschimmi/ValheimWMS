<?php

declare(strict_types=1);

/**
 * Kompakte Tabellenübersicht aller Lagerplätze (/chests).
 *
 * @var \ValheimWms\Core\View $view
 * @var string $csrfToken
 * @var list<\ValheimWms\Model\Chest> $chests
 * @var list<string> $locations
 * @var string $locationNoneToken
 * @var array{q: string, location: string, inactive: bool} $filters
 */

$count = count($chests);
$countLabel = $count === 1 ? '1 Lagerplatz' : number_format($count, 0, ',', '.') . ' Lagerplätze';
$hasActiveFilter = $filters['q'] !== '' || $filters['location'] !== '' || $filters['inactive'];
?>

<section class="page-header" aria-labelledby="chests-heading">
    <div class="page-header-text">
        <h1 id="chests-heading">Lagerplätze</h1>
        <p class="page-subtitle"><?= $view->e($countLabel) ?> angezeigt</p>
    </div>
    <div class="row-actions">
        <a class="btn btn--secondary" href="<?= $view->e($view->url('/chests/matrix')) ?>">
            + Regal / Serie anlegen
        </a>
        <a class="btn btn--primary" href="<?= $view->e($view->url('/chests/create')) ?>">
            + Neuer Lagerplatz
        </a>
    </div>
</section>

<section class="section" aria-label="Lagerplätze filtern und suchen">
    <form class="card filter-bar" method="get" action="<?= $view->e($view->url('/chests')) ?>">
        <div class="filter-bar__grid">
            <div class="form-group filter-bar__search">
                <label class="form-label" for="chest-search">Intelligente Suche</label>
                <div
                    class="smart-search"
                    data-smart-search
                    data-endpoint="<?= $view->e($view->url('/api/search/chests')) ?>"
                    data-mode="filter"
                    data-include-inactive="<?= $filters['inactive'] ? '1' : '0' ?>"
                >
                    <input
                        id="chest-search"
                        type="search"
                        name="q"
                        class="form-control"
                        value="<?= $view->e($filters['q']) ?>"
                        placeholder="z. B. Steine, 3-2-2 oder 322 …"
                        autocomplete="off"
                        role="combobox"
                        aria-autocomplete="list"
                        aria-expanded="false"
                        aria-controls="chest-search-listbox"
                        data-smart-search-input
                    >
                    <ul
                        id="chest-search-listbox"
                        class="smart-search__list"
                        role="listbox"
                        aria-label="Lagerplatz-Vorschläge"
                        hidden
                        data-smart-search-list
                    ></ul>
                </div>
            </div>

            <div class="form-group">
                <label class="form-label" for="chest-location-filter">Standort</label>
                <select id="chest-location-filter" name="location" class="form-control">
                    <option value="">Alle Standorte</option>
                    <option
                        value="<?= $view->e($locationNoneToken) ?>"
                        <?= $filters['location'] === $locationNoneToken ? 'selected' : '' ?>
                    >
                        Ohne Standort
                    </option>
                    <?php foreach ($locations as $loc): ?>
                        <option
                            value="<?= $view->e($loc) ?>"
                            <?= $filters['location'] === $loc ? 'selected' : '' ?>
                        >
                            <?= $view->e($loc) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group filter-bar__actions">
                <label class="checkbox-label" for="chest-inactive-filter">
                    <input
                        id="chest-inactive-filter"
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
                        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/chests')) ?>">
                            Zurücksetzen
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </form>
</section>

<section class="section" aria-label="Liste der Lagerplätze">
    <div class="card">
        <?php if ($chests === []): ?>
            <div class="empty-state">
                <?php if ($hasActiveFilter): ?>
                    <p>Keine Lagerplätze für die aktuelle Suche/Filterung gefunden.</p>
                    <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/chests')) ?>">
                        Alle aktiven Lagerplätze anzeigen
                    </a>
                <?php else: ?>
                    <p>Es wurden noch keine Lagerplätze angelegt.</p>
                    <a class="btn btn--primary btn--sm" href="<?= $view->e($view->url('/chests/create')) ?>">
                        Ersten Lagerplatz anlegen
                    </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table data-table--compact">
                    <thead>
                        <tr>
                            <th scope="col">Lagerplatz</th>
                            <th scope="col">Standort</th>
                            <th scope="col">Kistentyp</th>
                            <th scope="col" class="text-right">Slots</th>
                            <th scope="col" class="text-right">Bestand</th>
                            <th scope="col">Status</th>
                            <th scope="col" class="text-right">Aktionen</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($chests as $chest): ?>
                            <tr class="<?= $chest->isActive ? '' : 'is-inactive' ?>">
                                <td>
                                    <div class="table-cell-title">
                                        <a href="<?= $view->e($view->url('/chests/' . $chest->id)) ?>">
                                            <strong><?= $view->e($chest->name) ?></strong>
                                        </a>
                                        <?php if ($chest->code !== null): ?>
                                            <code class="code-inline"><?= $view->e($chest->code) ?></code>
                                        <?php endif; ?>
                                        <?php if (!$chest->storageType->isStandard()): ?>
                                            <span
                                                class="badge <?= $view->e($chest->storageType->badgeClass()) ?>"
                                                title="<?= $view->e($chest->storageType->description()) ?>"
                                            >
                                                <?= $view->e($chest->storageType->label()) ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($chest->notes !== null): ?>
                                        <div class="table-cell-sub text-muted">
                                            <?= $view->e($chest->notes) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($chest->location !== null): ?>
                                        <?= $view->e($chest->location) ?>
                                    <?php else: ?>
                                        <span class="text-muted">–</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-nowrap"><?= $view->e($chest->typeSummary()) ?></td>
                                <td class="text-right text-nowrap">
                                    <?php if ($chest->isOverCapacity()): ?>
                                        <span class="badge badge--warning">
                                            <?= $view->e($chest->usedSlots) ?> / <?= $view->e($chest->slotCapacity) ?>
                                        </span>
                                    <?php else: ?>
                                        <?= $view->e($chest->usedSlots) ?> / <?= $view->e($chest->slotCapacity) ?>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right text-nowrap">
                                    <strong><?= $view->e(number_format($chest->totalUnits, 0, ',', '.')) ?></strong>
                                    <span class="text-muted">
                                        (<?= $view->e($chest->itemPositions) ?> Pos.)
                                    </span>
                                </td>
                                <td>
                                    <?php if ($chest->isActive): ?>
                                        <span class="badge badge--success">Aktiv</span>
                                    <?php else: ?>
                                        <span class="badge badge--neutral">Inaktiv</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right text-nowrap">
                                    <div class="row-actions row-actions--end">
                                        <?php if ($chest->isActive): ?>
                                            <a
                                                class="btn btn--primary btn--sm"
                                                href="<?= $view->e($view->url('/inventory') . '?chest_id=' . $chest->id) ?>"
                                            >
                                                Inventur
                                            </a>
                                        <?php endif; ?>
                                        <a
                                            class="btn btn--secondary btn--sm"
                                            href="<?= $view->e($view->url('/chests/' . $chest->id . '/edit')) ?>"
                                        >
                                            Bearbeiten
                                        </a>

                                        <form
                                            class="inline-form"
                                            method="post"
                                            action="<?= $view->e($view->url('/chests/' . $chest->id . '/toggle')) ?>"
                                        >
                                            <input
                                                type="hidden"
                                                name="_csrf_token"
                                                value="<?= $view->e($csrfToken) ?>"
                                            >
                                            <?php if ($chest->isActive): ?>
                                                <button
                                                    type="submit"
                                                    class="btn btn--danger btn--sm"
                                                    <?= $chest->totalUnits > 0 ? 'disabled title="Nur leere Lagerplätze können deaktiviert werden"' : '' ?>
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