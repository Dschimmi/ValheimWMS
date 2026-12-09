<?php

declare(strict_types=1);

/**
 * Stammdaten-Importer & Konfliktauflösung (/import, ADR-0005).
 *
 * @var \ValheimWms\Core\View $view
 * @var string $csrfToken
 * @var array<string, mixed>|null $snapshot
 * @var array{
 *     newItems: list<array<string, mixed>>,
 *     itemConflicts: list<array<string, mixed>>,
 *     unchangedItemCount: int,
 *     newRecipes: list<array<string, mixed>>,
 *     recipeConflicts: list<array<string, mixed>>,
 *     unchangedRecipeCount: int
 * }|null $comparison
 * @var array<string, string> $itemCategoryOptions
 * @var array<string, string> $recipeTypeOptions
 */

$formatDateTime = static function (?string $raw): string {
    if ($raw === null || $raw === '') {
        return '–';
    }

    $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw);

    return $parsed instanceof \DateTimeImmutable ? $parsed->format('d.m.Y H:i') : $raw;
};

/**
 * Formatiert eine Zutaten-Map (`itemName => qty`) kompakt.
 *
 * @param array<string, int> $ingredients
 */
$formatIngredients = static function (array $ingredients): string {
    if ($ingredients === []) {
        return '–';
    }

    $parts = [];
    foreach ($ingredients as $name => $qty) {
        $parts[] = number_format((int) $qty, 0, ',', '.') . '× ' . (string) $name;
    }

    return implode(', ', $parts);
};

$includeUpgradesChecked = $snapshot === null || (bool) ($snapshot['includeUpgrades'] ?? true);
$snapshotWarnings = ($snapshot !== null && is_array($snapshot['warnings'] ?? null))
    ? $snapshot['warnings']
    : [];
?>

<section class="page-header" aria-labelledby="import-heading">
    <div class="page-header-text">
        <h1 id="import-heading">Stammdaten-Import</h1>
        <p class="page-subtitle">
            Valheim-Items, Stackgrößen und Rezepte aus Jötunn &amp; Valheim Wiki abrufen, vergleichen und gezielt übernehmen
        </p>
    </div>
    <div class="row-actions">
        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/items')) ?>">Zum Item-Katalog</a>
        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/recipes')) ?>">Zu den Rezepten</a>
    </div>
</section>

<section class="section" aria-labelledby="import-fetch-heading">
    <div class="card">
        <div class="card-header">
            <div>
                <h2 id="import-fetch-heading" class="card-title">Schritt 1: Online-Daten abrufen</h2>
                <p class="form-help">
                    Quellen: Jötunn Item List, German Translations, Recipe List &amp; Fandom Valheim Wiki (Stackgrößen).
                    Beim Abruf wird noch <strong>nichts</strong> in deiner Datenbank geändert.
                </p>
            </div>
            <?php if ($snapshot !== null): ?>
                <span class="badge badge--info">
                    Snapshot: <?= $view->e($formatDateTime((string) ($snapshot['fetchedAt'] ?? ''))) ?>
                </span>
            <?php else: ?>
                <span class="badge badge--neutral">Kein Snapshot geladen</span>
            <?php endif; ?>
        </div>

        <?php foreach ($snapshotWarnings as $warning): ?>
            <div class="alert alert--warning" role="status">
                <?= $view->e((string) $warning) ?>
            </div>
        <?php endforeach; ?>

        <form
            class="import-fetch-bar"
            method="post"
            action="<?= $view->e($view->url('/import/fetch')) ?>"
            data-import-fetch-form
        >
            <input type="hidden" name="_csrf_token" value="<?= $view->e($csrfToken) ?>">

            <label class="checkbox-label" for="import-include-upgrades">
                <input
                    id="import-include-upgrades"
                    type="checkbox"
                    name="include_upgrades"
                    value="1"
                    <?= $includeUpgradesChecked ? 'checked' : '' ?>
                >
                <span>Auch Ausrüstungs-Upgrades (Level 2–4) als eigene Rezepte laden (ADR-0003)</span>
            </label>

            <div class="row-actions">
                <button type="submit" class="btn btn--primary" data-import-fetch-btn>
                    <?= $view->e($snapshot === null ? 'Online-Daten jetzt abrufen' : 'Online-Daten neu abrufen') ?>
                </button>
            </div>
        </form>

        <p class="form-help" data-import-fetch-status aria-live="polite">
            <?php if ($snapshot !== null && is_array($snapshot['stats'] ?? null)): ?>
                Zuletzt geladen:
                <strong><?= $view->e(number_format((int) ($snapshot['stats']['uniqueItems'] ?? 0), 0, ',', '.')) ?></strong>
                Items (<?= $view->e(number_format((int) ($snapshot['stats']['wikiStacksMatched'] ?? 0), 0, ',', '.')) ?>
                mit Wiki-Stackgröße) und
                <strong><?= $view->e(number_format((int) ($snapshot['stats']['uniqueRecipes'] ?? 0), 0, ',', '.')) ?></strong>
                Rezepte.
            <?php else: ?>
                Der Abruf dauert wegen der Wiki-Stackgrößen ca. 5–15 Sekunden und wird danach lokal zwischengespeichert.
            <?php endif; ?>
        </p>
    </div>
</section>

<?php if ($snapshot !== null && $comparison !== null): ?>
    <?php
    $newItems = $comparison['newItems'];
    $itemConflicts = $comparison['itemConflicts'];
    $newRecipes = $comparison['newRecipes'];
    $recipeConflicts = $comparison['recipeConflicts'];
    ?>

    <section class="section" aria-label="Abgleich-Übersicht">
        <div class="kpi-grid">
            <article class="kpi-card">
                <span class="kpi-label">Neue Items</span>
                <strong class="kpi-value"><?= $view->e(number_format(count($newItems), 0, ',', '.')) ?></strong>
            </article>
            <article class="kpi-card">
                <span class="kpi-label">Item-Abweichungen</span>
                <strong class="kpi-value"><?= $view->e(number_format(count($itemConflicts), 0, ',', '.')) ?></strong>
            </article>
            <article class="kpi-card">
                <span class="kpi-label">Items unverändert</span>
                <strong class="kpi-value"><?= $view->e(number_format($comparison['unchangedItemCount'], 0, ',', '.')) ?></strong>
            </article>
            <article class="kpi-card">
                <span class="kpi-label">Neue Rezepte</span>
                <strong class="kpi-value"><?= $view->e(number_format(count($newRecipes), 0, ',', '.')) ?></strong>
            </article>
            <article class="kpi-card">
                <span class="kpi-label">Rezept-Abweichungen</span>
                <strong class="kpi-value"><?= $view->e(number_format(count($recipeConflicts), 0, ',', '.')) ?></strong>
            </article>
            <article class="kpi-card">
                <span class="kpi-label">Rezepte unverändert</span>
                <strong class="kpi-value"><?= $view->e(number_format($comparison['unchangedRecipeCount'], 0, ',', '.')) ?></strong>
            </article>
        </div>
    </section>

    <form
        method="post"
        action="<?= $view->e($view->url('/import/apply')) ?>"
        data-import-apply-form
    >
        <input type="hidden" name="_csrf_token" value="<?= $view->e($csrfToken) ?>">
        <input type="hidden" name="payload_json" value="" data-import-payload-json>

        <section class="section" aria-label="Import-Übernahme">
            <div class="card import-apply-bar">
                <div>
                    <strong>Schritt 2: Auswahl prüfen &amp; übernehmen</strong>
                    <p class="form-help" data-import-selection-summary aria-live="polite">
                        Noch keine Änderungen ausgewählt (alle Konflikte stehen standardmäßig auf „WMS beibehalten“).
                    </p>
                </div>
                <button type="submit" class="btn btn--primary" data-import-apply-btn>
                    Ausgewählte Änderungen übernehmen
                </button>
            </div>
        </section>

        <!-- 1. ITEM-ABWEICHUNGEN (KONFLIKTE) -->
        <section class="section" aria-labelledby="item-conflicts-heading">
            <div class="card">
                <div class="card-header">
                    <div>
                        <h2 id="item-conflicts-heading" class="card-title">
                            Item-Abweichungen bei bestehenden WMS-Daten
                        </h2>
                        <p class="form-help">
                            Entscheide pro Eintrag: Bestehenden WMS-Stand beibehalten oder Online-Daten einpflegen.
                        </p>
                    </div>
                    <div class="row-actions">
                        <span class="badge <?= $itemConflicts !== [] ? 'badge--warning' : 'badge--success' ?>">
                            <?= $view->e(count($itemConflicts)) ?> Abweichung(en)
                        </span>
                        <?php if ($itemConflicts !== []): ?>
                            <button
                                type="button"
                                class="btn btn--secondary btn--sm"
                                data-import-conflict-bulk="item:wms"
                            >
                                Alle: WMS behalten
                            </button>
                            <button
                                type="button"
                                class="btn btn--secondary btn--sm"
                                data-import-conflict-bulk="item:online"
                            >
                                Alle: Online übernehmen
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($itemConflicts === []): ?>
                    <div class="empty-state">
                        <p>Keine Abweichungen bei bestehenden Items – alle im WMS vorhandenen Items stimmen überein.</p>
                    </div>
                <?php else: ?>
                    <div class="table-wrap import-table-scroll">
                        <table class="data-table data-table--compact">
                            <thead>
                                <tr>
                                    <th scope="col">Item &amp; Abweichung</th>
                                    <th scope="col">WMS aktuell</th>
                                    <th scope="col">Online-Daten</th>
                                    <th scope="col">Entscheidung</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($itemConflicts as $idx => $conflict): ?>
                                    <?php
                                    $cKey = (string) $conflict['key'];
                                    $wms = $conflict['wms'];
                                    $online = $conflict['online'];
                                    /** @var list<string> $diffs */
                                    $diffs = is_array($conflict['diffs'] ?? null) ? $conflict['diffs'] : [];
                                    ?>
                                    <tr>
                                        <td>
                                            <div class="table-cell-title">
                                                <strong><?= $view->e((string) $conflict['name']) ?></strong>
                                                <?php if (!$wms['isActive']): ?>
                                                    <span class="badge badge--neutral">Inaktiv</span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="ingredient-pill-list form-section-gap--xs">
                                                <?php foreach ($diffs as $diffLabel): ?>
                                                    <span class="badge badge--warning"><?= $view->e($diffLabel) ?></span>
                                                <?php endforeach; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="diff-cell">
                                                <span>Kategorie: <strong><?= $view->e((string) $wms['categoryLabel']) ?></strong></span>
                                                <span>Stack: <strong><?= $view->e((int) $wms['stackSize']) ?></strong></span>
                                                <span>Notiz: <span class="text-muted"><?= $view->e($wms['notes'] !== '' ? (string) $wms['notes'] : '–') ?></span></span>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="diff-cell">
                                                <span>Kategorie: <strong><?= $view->e((string) $online['categoryLabel']) ?></strong></span>
                                                <span>
                                                    Stack: <strong><?= $view->e((int) $online['stackSize']) ?></strong>
                                                    <span class="badge badge--neutral"><?= $view->e((string) $online['stackSource']) ?></span>
                                                </span>
                                                <span>Notiz: <span class="text-muted"><?= $view->e((string) $online['notes']) ?></span></span>
                                            </div>
                                        </td>
                                        <td class="text-nowrap">
                                            <fieldset class="conflict-radio-group">
                                                <legend class="sr-only">
                                                    Entscheidung für <?= $view->e((string) $conflict['name']) ?>
                                                </legend>
                                                <label class="checkbox-label" for="ic-wms-<?= $view->e($idx) ?>">
                                                    <input
                                                        id="ic-wms-<?= $view->e($idx) ?>"
                                                        type="radio"
                                                        name="item_conflicts[<?= $view->e($cKey) ?>]"
                                                        value="wms"
                                                        checked
                                                        data-import-conflict-radio="item"
                                                        data-conflict-key="<?= $view->e($cKey) ?>"
                                                    >
                                                    <span>WMS beibehalten</span>
                                                </label>
                                                <label class="checkbox-label" for="ic-online-<?= $view->e($idx) ?>">
                                                    <input
                                                        id="ic-online-<?= $view->e($idx) ?>"
                                                        type="radio"
                                                        name="item_conflicts[<?= $view->e($cKey) ?>]"
                                                        value="online"
                                                        data-import-conflict-radio="item"
                                                        data-conflict-key="<?= $view->e($cKey) ?>"
                                                    >
                                                    <span>Online übernehmen</span>
                                                </label>
                                            </fieldset>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <!-- 2. REZEPT-ABWEICHUNGEN (KONFLIKTE) -->
        <section class="section" aria-labelledby="recipe-conflicts-heading">
            <div class="card">
                <div class="card-header">
                    <div>
                        <h2 id="recipe-conflicts-heading" class="card-title">
                            Rezept-Abweichungen bei bestehenden WMS-Daten
                        </h2>
                        <p class="form-help">
                            Vergleicht Typ, Station, Level, Ertrag und Zutatenliste gegen deine bestehenden Rezepte.
                        </p>
                    </div>
                    <div class="row-actions">
                        <span class="badge <?= $recipeConflicts !== [] ? 'badge--warning' : 'badge--success' ?>">
                            <?= $view->e(count($recipeConflicts)) ?> Abweichung(en)
                        </span>
                        <?php if ($recipeConflicts !== []): ?>
                            <button
                                type="button"
                                class="btn btn--secondary btn--sm"
                                data-import-conflict-bulk="recipe:wms"
                            >
                                Alle: WMS behalten
                            </button>
                            <button
                                type="button"
                                class="btn btn--secondary btn--sm"
                                data-import-conflict-bulk="recipe:online"
                            >
                                Alle: Online übernehmen
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($recipeConflicts === []): ?>
                    <div class="empty-state">
                        <p>Keine Abweichungen bei bestehenden Rezepten.</p>
                    </div>
                <?php else: ?>
                    <div class="table-wrap import-table-scroll">
                        <table class="data-table data-table--compact">
                            <thead>
                                <tr>
                                    <th scope="col">Rezept &amp; Abweichung</th>
                                    <th scope="col">WMS aktuell</th>
                                    <th scope="col">Online-Daten</th>
                                    <th scope="col">Entscheidung</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recipeConflicts as $idx => $conflict): ?>
                                    <?php
                                    $cKey = (string) $conflict['key'];
                                    $wms = $conflict['wms'];
                                    $online = $conflict['online'];
                                    /** @var list<string> $diffs */
                                    $diffs = is_array($conflict['diffs'] ?? null) ? $conflict['diffs'] : [];
                                    $onlineStationLabel = (string) ($online['stationName'] ?? 'Ohne Station')
                                        . ((int) ($online['stationLevel'] ?? 1) > 1 ? ' (St. ' . (int) $online['stationLevel'] . ')' : '');
                                    ?>
                                    <tr>
                                        <td>
                                            <div class="table-cell-title">
                                                <strong><?= $view->e((string) $conflict['name']) ?></strong>
                                                <?php if (!$wms['isActive']): ?>
                                                    <span class="badge badge--neutral">Inaktiv</span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="ingredient-pill-list form-section-gap--xs">
                                                <?php foreach ($diffs as $diffLabel): ?>
                                                    <span class="badge badge--warning"><?= $view->e($diffLabel) ?></span>
                                                <?php endforeach; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="diff-cell">
                                                <span><?= $view->e((string) $wms['recipeTypeLabel']) ?> · <strong><?= $view->e((string) $wms['stationName']) ?></strong></span>
                                                <span>Ertrag: <?= $view->e((string) $wms['outputDisplay']) ?></span>
                                                <span class="text-muted">Zutaten: <?= $view->e($formatIngredients($wms['ingredients'])) ?></span>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="diff-cell">
                                                <span><?= $view->e((string) $online['recipeTypeLabel']) ?> · <strong><?= $view->e($onlineStationLabel) ?></strong></span>
                                                <span>Ertrag: <?= $view->e((int) $online['outputQuantity']) ?>× <?= $view->e((string) $online['outputItemName']) ?></span>
                                                <span class="text-muted">Zutaten: <?= $view->e($formatIngredients($online['ingredients'])) ?></span>
                                            </div>
                                        </td>
                                        <td class="text-nowrap">
                                            <fieldset class="conflict-radio-group">
                                                <legend class="sr-only">
                                                    Entscheidung für Rezept <?= $view->e((string) $conflict['name']) ?>
                                                </legend>
                                                <label class="checkbox-label" for="rc-wms-<?= $view->e($idx) ?>">
                                                    <input
                                                        id="rc-wms-<?= $view->e($idx) ?>"
                                                        type="radio"
                                                        name="recipe_conflicts[<?= $view->e($cKey) ?>]"
                                                        value="wms"
                                                        checked
                                                        data-import-conflict-radio="recipe"
                                                        data-conflict-key="<?= $view->e($cKey) ?>"
                                                    >
                                                    <span>WMS beibehalten</span>
                                                </label>
                                                <label class="checkbox-label" for="rc-online-<?= $view->e($idx) ?>">
                                                    <input
                                                        id="rc-online-<?= $view->e($idx) ?>"
                                                        type="radio"
                                                        name="recipe_conflicts[<?= $view->e($cKey) ?>]"
                                                        value="online"
                                                        data-import-conflict-radio="recipe"
                                                        data-conflict-key="<?= $view->e($cKey) ?>"
                                                    >
                                                    <span>Online übernehmen</span>
                                                </label>
                                            </fieldset>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <!-- 3. NEUE ITEMS -->
        <section class="section" aria-labelledby="new-items-heading">
            <div class="card">
                <div class="card-header">
                    <div>
                        <h2 id="new-items-heading" class="card-title">Neue Items zum Import</h2>
                        <p class="form-help">
                            Englische Spielnamen werden automatisch im Feld „Notiz“ hinterlegt (für zweisprachige Suche).
                        </p>
                    </div>
                    <span class="badge badge--info">
                        <?= $view->e(number_format(count($newItems), 0, ',', '.')) ?> neu
                    </span>
                </div>

                <?php if ($newItems === []): ?>
                    <div class="empty-state">
                        <p>Alle Items aus dem Snapshot sind bereits in deinem Valheim WMS vorhanden.</p>
                    </div>
                <?php else: ?>
                    <div class="import-toolbar">
                        <input
                            type="search"
                            class="form-control form-control--compact"
                            placeholder="Neue Items filtern (Deutsch / Englisch) …"
                            aria-label="Neue Items filtern"
                            data-import-filter-text="new-items"
                        >
                        <select
                            class="form-control form-control--compact"
                            aria-label="Neue Items nach Kategorie filtern"
                            data-import-filter-cat="new-items"
                        >
                            <option value="">Alle Kategorien</option>
                            <?php foreach ($itemCategoryOptions as $catVal => $catLabel): ?>
                                <option value="<?= $view->e($catVal) ?>"><?= $view->e($catLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="row-actions">
                            <button
                                type="button"
                                class="btn btn--secondary btn--sm"
                                data-import-bulk-select="new-items:1"
                            >
                                Alle sichtbaren wählen
                            </button>
                            <button
                                type="button"
                                class="btn btn--secondary btn--sm"
                                data-import-bulk-select="new-items:0"
                            >
                                Sichtbare abwählen
                            </button>
                        </div>
                    </div>

                    <div class="table-wrap import-table-scroll">
                        <table class="data-table data-table--compact">
                            <thead>
                                <tr>
                                    <th scope="col">Import</th>
                                    <th scope="col">Item (Deutsch)</th>
                                    <th scope="col">Englischer Name (Notiz)</th>
                                    <th scope="col">Kategorie</th>
                                    <th scope="col" class="text-right">Stackgröße</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($newItems as $itemRow): ?>
                                    <?php
                                    $itemKey = (string) $itemRow['key'];
                                    $searchHaystack = mb_strtolower(
                                        (string) $itemRow['name'] . ' ' . (string) $itemRow['englishName'],
                                        'UTF-8'
                                    );
                                    ?>
                                    <tr
                                        data-import-row="new-items"
                                        data-filter-text="<?= $view->e($searchHaystack) ?>"
                                        data-filter-cat="<?= $view->e((string) $itemRow['category']) ?>"
                                    >
                                        <td>
                                            <input
                                                type="checkbox"
                                                name="new_items[]"
                                                value="<?= $view->e($itemKey) ?>"
                                                aria-label="Item <?= $view->e((string) $itemRow['name']) ?> importieren"
                                                data-import-new-item
                                            >
                                        </td>
                                        <td><strong><?= $view->e((string) $itemRow['name']) ?></strong></td>
                                        <td class="text-muted"><?= $view->e((string) $itemRow['englishName']) ?></td>
                                        <td class="text-nowrap">
                                            <span class="badge badge--neutral">
                                                <?= $view->e((string) $itemRow['categoryLabel']) ?>
                                            </span>
                                        </td>
                                        <td class="text-right text-nowrap">
                                            <strong><?= $view->e((int) $itemRow['stackSize']) ?></strong>
                                            <span class="badge badge--neutral">
                                                <?= $view->e((string) $itemRow['stackSource']) ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <!-- 4. NEUE REZEPTE -->
        <section class="section" aria-labelledby="new-recipes-heading">
            <div class="card">
                <div class="card-header">
                    <div>
                        <h2 id="new-recipes-heading" class="card-title">Neue Rezepte zum Import</h2>
                        <p class="form-help">
                            Hinweis: Für ein ausgewähltes Rezept müssen dessen Zutaten-Items entweder bereits im WMS sein oder oben mit ausgewählt werden.
                        </p>
                    </div>
                    <span class="badge badge--info">
                        <?= $view->e(number_format(count($newRecipes), 0, ',', '.')) ?> neu
                    </span>
                </div>

                <?php if ($newRecipes === []): ?>
                    <div class="empty-state">
                        <p>Alle Rezepte aus dem Snapshot sind bereits in deinem Valheim WMS vorhanden.</p>
                    </div>
                <?php else: ?>
                    <div class="import-toolbar import-toolbar--recipes">
                        <input
                            type="search"
                            class="form-control form-control--compact"
                            placeholder="Neue Rezepte oder Zutaten filtern …"
                            aria-label="Neue Rezepte filtern"
                            data-import-filter-text="new-recipes"
                        >
                        <select
                            class="form-control form-control--compact"
                            aria-label="Neue Rezepte nach Typ filtern"
                            data-import-filter-cat="new-recipes"
                        >
                            <option value="">Alle Rezepttypen</option>
                            <?php foreach ($recipeTypeOptions as $typeVal => $typeLabel): ?>
                                <option value="<?= $view->e($typeVal) ?>"><?= $view->e($typeLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select
                            class="form-control form-control--compact"
                            aria-label="Nach Basis oder Upgrade filtern"
                            data-import-filter-upgrade="new-recipes"
                        >
                            <option value="">Alle Stufen</option>
                            <option value="0">Nur Basis (Level 1)</option>
                            <option value="1">Nur Upgrades (Level 2–4)</option>
                        </select>
                        <div class="row-actions">
                            <button
                                type="button"
                                class="btn btn--secondary btn--sm"
                                data-import-bulk-select="new-recipes:1"
                            >
                                Alle sichtbaren wählen
                            </button>
                            <button
                                type="button"
                                class="btn btn--secondary btn--sm"
                                data-import-bulk-select="new-recipes:0"
                            >
                                Sichtbare abwählen
                            </button>
                        </div>
                    </div>

                    <div class="table-wrap import-table-scroll">
                        <table class="data-table data-table--compact">
                            <thead>
                                <tr>
                                    <th scope="col">Import</th>
                                    <th scope="col">Rezept</th>
                                    <th scope="col">Typ &amp; Station</th>
                                    <th scope="col">Basis-Ertrag</th>
                                    <th scope="col">Zutaten</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($newRecipes as $recipeRow): ?>
                                    <?php
                                    $recipeKey = (string) $recipeRow['key'];
                                    $isUpgrade = (bool) ($recipeRow['isUpgrade'] ?? false);
                                    $ingText = $formatIngredients($recipeRow['ingredients']);
                                    $searchHaystack = mb_strtolower(
                                        (string) $recipeRow['name'] . ' ' . $ingText . ' ' . (string) ($recipeRow['stationName'] ?? ''),
                                        'UTF-8'
                                    );
                                    $stationLabel = (string) ($recipeRow['stationName'] ?? 'Ohne Station')
                                        . ((int) ($recipeRow['stationLevel'] ?? 1) > 1 ? ' (St. ' . (int) $recipeRow['stationLevel'] . ')' : '');
                                    /** @var list<string> $missingIngs */
                                    $missingIngs = is_array($recipeRow['missingIngredientNames'] ?? null)
                                        ? $recipeRow['missingIngredientNames']
                                        : [];
                                    ?>
                                    <tr
                                        data-import-row="new-recipes"
                                        data-filter-text="<?= $view->e($searchHaystack) ?>"
                                        data-filter-cat="<?= $view->e((string) $recipeRow['recipeType']) ?>"
                                        data-filter-upgrade="<?= $isUpgrade ? '1' : '0' ?>"
                                    >
                                        <td>
                                            <input
                                                type="checkbox"
                                                name="new_recipes[]"
                                                value="<?= $view->e($recipeKey) ?>"
                                                aria-label="Rezept <?= $view->e((string) $recipeRow['name']) ?> importieren"
                                                data-import-new-recipe
                                            >
                                        </td>
                                        <td>
                                            <div class="table-cell-title">
                                                <strong><?= $view->e((string) $recipeRow['name']) ?></strong>
                                                <?php if ($isUpgrade): ?>
                                                    <span class="badge badge--info">Upgrade</span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td class="text-nowrap">
                                            <div>
                                                <span class="badge badge--neutral">
                                                    <?= $view->e((string) $recipeRow['recipeTypeLabel']) ?>
                                                </span>
                                            </div>
                                            <div class="table-cell-sub text-muted">
                                                <?= $view->e($stationLabel) ?>
                                            </div>
                                        </td>
                                        <td class="text-nowrap">
                                            <?= $view->e((int) $recipeRow['outputQuantity']) ?>×
                                            <?= $view->e((string) $recipeRow['outputItemName']) ?>
                                        </td>
                                        <td>
                                            <span><?= $view->e($ingText) ?></span>
                                            <?php if ($missingIngs !== []): ?>
                                                <div class="table-cell-sub">
                                                    <span class="badge badge--warning">
                                                        Unbekannte Zutat: <?= $view->e(implode(', ', $missingIngs)) ?>
                                                    </span>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <section class="section" aria-label="Import absenden">
            <div class="card import-apply-bar">
                <p class="form-help" data-import-selection-summary aria-live="polite">
                    Noch keine Änderungen ausgewählt.
                </p>
                <button type="submit" class="btn btn--primary" data-import-apply-btn>
                    Ausgewählte Änderungen übernehmen
                </button>
            </div>
        </section>
    </form>
<?php endif; ?>