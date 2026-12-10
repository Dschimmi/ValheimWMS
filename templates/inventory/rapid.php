<?php

declare(strict_types=1);

/**
 * Schnell-Inventur mit Lagerbereichs-Auswahl, Tastatur-Erfassung & Einlagerungsvorschlägen (/inventory/rapid).
 *
 * @var \ValheimWms\Core\View $view
 * @var string $csrfToken
 * @var string $scope
 * @var string $scopeLabel
 * @var string $location
 * @var string $chestLabelInput
 * @var list<string> $locations
 * @var int $activeChestCount
 * @var list<\ValheimWms\Model\Chest> $queue
 * @var int $step
 * @var \ValheimWms\Model\Chest|null $currentChest
 * @var \ValheimWms\Model\Chest|null $nextChest
 * @var bool $isDoneView
 * @var list<array{
 *     itemId: int,
 *     itemName: string,
 *     itemCategory: string,
 *     categoryLabel: string,
 *     stackSize: int,
 *     quantity: int
 * }> $existingStockItems
 * @var list<array{itemId: int, itemName: string, categoryLabel: string, quantity: string}> $submittedRows
 * @var bool $zeroMissing
 * @var string $referenceNote
 * @var list<array{
 *     itemId: int,
 *     itemName: string,
 *     itemCategory: string,
 *     categoryLabel: string,
 *     stackSize: int,
 *     quantity: int
 * }> $putawayItems
 * @var array<int, list<array{
 *     chestId: int,
 *     chestName: string,
 *     chestLocation: ?string,
 *     matchType: 'same_item'|'same_category',
 *     targetCurrentQty: int,
 *     defaultTransferQty: int,
 *     defaultTargetAfter: int,
 *     usedSlots: int,
 *     slotCapacity: int,
 *     freeSlots: int
 * }>> $putawaySuggestions
 * @var list<\ValheimWms\Model\Chest> $otherActiveChests
 * @var array<string, string> $errors
 */

/**
 * Erzeugt eine /inventory/rapid-URL unter Beibehaltung des aktuellen Rundgangs.
 *
 * @param array<string, int|string|null> $overrides
 */
$buildRapidUrl = static function (array $overrides = []) use ($view, $scope, $location, $currentChest, $step): string {
    $params = [
        'scope'    => $scope !== '' ? $scope : null,
        'location' => ($scope === 'location' && $location !== '') ? $location : null,
        'chest_id' => ($scope === 'chest' && $currentChest !== null) ? $currentChest->id : null,
        'step'     => $step > 0 ? $step : null,
    ];

    foreach ($overrides as $k => $v) {
        $params[$k] = $v;
    }

    $filtered = array_filter(
        $params,
        static fn (mixed $v): bool => $v !== null && $v !== ''
    );

    $base = $view->url('/inventory/rapid');

    return $filtered === [] ? $base : $base . '?' . http_build_query($filtered);
};

$queueTotal = count($queue);
?>

<section class="page-header" aria-labelledby="rapid-inv-heading">
    <div class="page-header-text">
        <h1 id="rapid-inv-heading">
            <?= $view->e($currentChest !== null ? 'Schnell-Inventur: ' . $currentChest->name : 'Schnell-Inventur') ?>
        </h1>
        <p class="page-subtitle">
            Tastatur-Erfassung für Lagerbereiche, Kistencluster und Wareneingang inklusive Einlagerungsvorschlägen
        </p>
    </div>
    <div class="row-actions">
        <nav class="mode-tabs" aria-label="Inventur-Modus wählen">
            <a class="mode-tab" href="<?= $view->e($view->url('/inventory')) ?>">
                Standard-Inventur
            </a>
            <a class="mode-tab is-active" href="<?= $view->e($view->url('/inventory/rapid')) ?>" aria-current="page">
                Schnell-Inventur
            </a>
        </nav>
    </div>
</section>

<?php if ($currentChest === null): ?>
    <!-- SCHRITT A: Explizite Lagerbereichs-Abfrage -->
    <?php if (isset($errors['scope'])): ?>
        <div class="alert alert--error" role="alert">
            <?= $view->e($errors['scope']) ?>
        </div>
    <?php endif; ?>

    <section class="section" aria-labelledby="rapid-scope-heading">
        <h2 id="rapid-scope-heading" class="section-title">Zu zählenden Lagerbereich wählen</h2>

        <div class="rapid-scope-grid">
            <!-- 1. Einzelner Lagerplatz / Kistencluster -->
            <article class="card">
                <div class="card-header">
                    <h3 class="card-title">Einzelne Kiste / Kistencluster</h3>
                    <span class="badge badge--info">1 Konto</span>
                </div>
                <p class="form-help">
                    Ideal für eine einzelne Kiste (z. B. <code class="code-inline">3-2-2</code>) oder ein
                    Kistencluster (z. B. <code class="code-inline">Wareneingang</code> mit 8× Holzkiste).
                </p>
                <form method="get" action="<?= $view->e($view->url('/inventory/rapid')) ?>" class="form-section-gap">
                    <input type="hidden" name="scope" value="chest">
                    <div class="form-group">
                        <label class="form-label" for="rapid-scope-chest">Lagerplatz suchen</label>
                        <div
                            class="smart-search"
                            data-smart-search
                            data-endpoint="<?= $view->e($view->url('/api/search/chests')) ?>"
                            data-mode="select"
                            data-min-chars="0"
                        >
                            <input type="hidden" name="chest_id" value="" data-smart-search-value>
                            <input
                                id="rapid-scope-chest"
                                name="chest_label"
                                type="text"
                                class="form-control"
                                value="<?= $view->e($chestLabelInput) ?>"
                                placeholder="z. B. Wareneingang, Steine, 322 …"
                                autocomplete="off"
                                required
                                role="combobox"
                                aria-autocomplete="list"
                                aria-expanded="false"
                                aria-controls="rapid-scope-chest-list"
                                data-smart-search-input
                            >
                            <ul
                                id="rapid-scope-chest-list"
                                class="smart-search__list"
                                role="listbox"
                                aria-label="Lagerplatz-Vorschläge"
                                hidden
                                data-smart-search-list
                            ></ul>
                        </div>
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="btn btn--primary btn--sm">
                            Kiste / Cluster zählen
                        </button>
                    </div>
                </form>
            </article>

            <!-- 2. Ganzer Lagerort / Bereich -->
            <article class="card">
                <div class="card-header">
                    <h3 class="card-title">Ganzer Lagerort</h3>
                    <span class="badge badge--neutral"><?= $view->e(count($locations)) ?> Orte</span>
                </div>
                <p class="form-help">
                    Führt dich Kiste für Kiste durch alle aktiven Lagerplätze eines Standorts
                    (z. B. Hauptlager, Werkstatt, Küche).
                </p>
                <?php if ($locations === []): ?>
                    <p class="form-help form-section-gap text-muted">
                        Noch keine Standorte an Lagerplätzen hinterlegt.
                    </p>
                <?php else: ?>
                    <form method="get" action="<?= $view->e($view->url('/inventory/rapid')) ?>" class="form-section-gap">
                        <input type="hidden" name="scope" value="location">
                        <div class="form-group">
                            <label class="form-label" for="rapid-scope-location">Lagerort wählen</label>
                            <select id="rapid-scope-location" name="location" class="form-control" required>
                                <option value="">Bitte wählen …</option>
                                <?php foreach ($locations as $loc): ?>
                                    <option
                                        value="<?= $view->e($loc) ?>"
                                        <?= $location === $loc ? 'selected' : '' ?>
                                    >
                                        <?= $view->e($loc) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-actions">
                            <button type="submit" class="btn btn--primary btn--sm">
                                Lagerort-Rundgang starten
                            </button>
                        </div>
                    </form>
                <?php endif; ?>
            </article>

            <!-- 3. Komplettes Lager -->
            <article class="card">
                <div class="card-header">
                    <h3 class="card-title">Komplettes Lager</h3>
                    <span class="badge badge--neutral"><?= $view->e($activeChestCount) ?> Kisten</span>
                </div>
                <p class="form-help">
                    Geführter Inventur-Rundgang über sämtliche aktiven Lagerplätze im gesamten Lager
                    (sortiert nach Standort und Lagerplatzname).
                </p>
                <form method="get" action="<?= $view->e($view->url('/inventory/rapid')) ?>" class="form-section-gap">
                    <input type="hidden" name="scope" value="all">
                    <div class="form-actions">
                        <button
                            type="submit"
                            class="btn btn--primary btn--sm"
                            <?= $activeChestCount === 0 ? 'disabled' : '' ?>
                        >
                            Komplettes Lager zählen
                        </button>
                    </div>
                </form>
            </article>
        </div>
    </section>

<?php else: ?>
    <!-- Rundgangs-Statusleiste -->
    <section class="section" aria-label="Fortschritt der Schnell-Inventur">
        <div class="card rapid-progress-bar">
            <div>
                <div class="table-cell-title">
                    <span class="badge badge--info">
                        Kiste <?= $view->e($step + 1) ?> / <?= $view->e($queueTotal) ?>
                    </span>
                    <strong><?= $view->e($currentChest->name) ?></strong>
                    <span class="text-muted">
                        (<?= $view->e($currentChest->typeSummary()) ?>
                        <?php if ($currentChest->location !== null): ?>
                            · <?= $view->e($currentChest->location) ?>
                        <?php endif; ?>)
                    </span>
                </div>
                <p class="form-help">
                    Bereich: <?= $view->e($scopeLabel) ?>
                </p>
            </div>
            <div class="row-actions">
                <?php if ($isDoneView && $nextChest !== null): ?>
                    <a
                        class="btn btn--primary btn--sm"
                        href="<?= $view->e($buildRapidUrl(['step' => $step + 1, 'done' => null])) ?>"
                    >
                        Weiter zu „<?= $view->e($nextChest->name) ?>“ (<?= $view->e($step + 2) ?>/<?= $view->e($queueTotal) ?>) →
                    </a>
                <?php elseif (!$isDoneView && $nextChest !== null): ?>
                    <a
                        class="btn btn--secondary btn--sm"
                        href="<?= $view->e($buildRapidUrl(['step' => $step + 1, 'done' => null])) ?>"
                    >
                        Überspringen → <?= $view->e($nextChest->name) ?>
                    </a>
                <?php endif; ?>

                <?php if ($isDoneView): ?>
                    <a
                        class="btn btn--secondary btn--sm"
                        href="<?= $view->e($buildRapidUrl(['done' => null])) ?>"
                    >
                        Erneut zählen
                    </a>
                <?php endif; ?>

                <a
                    class="btn btn--secondary btn--sm"
                    href="<?= $view->e($view->url('/chests/' . $currentChest->id)) ?>"
                >
                    Kisten-Konto
                </a>
                <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/inventory/rapid')) ?>">
                    Bereich wechseln
                </a>
            </div>
        </div>
    </section>

    <?php if (!$isDoneView): ?>
        <!-- SCHRITT B: High-Speed Tastatur-Erfassungsdialog -->
        <section class="section" aria-labelledby="rapid-entry-heading">
            <div class="card">
                <div class="card-header">
                    <div>
                        <h2 id="rapid-entry-heading" class="card-title">
                            Schnellerfassung: <?= $view->e($currentChest->name) ?>
                        </h2>
                        <p class="form-help">
                            <strong>Tastaturfluss:</strong>
                            Item tippen → <kbd class="kbd-key">TAB</kbd> / <kbd class="kbd-key">ENTER</kbd> → Menge tippen →
                            <kbd class="kbd-key">TAB</kbd> (Position erfassen &amp; nächstes Item) oder
                            <kbd class="kbd-key">ENTER</kbd> (Inventur abschließen &amp; Einlagerungsvorschläge anzeigen).
                        </p>
                    </div>
                    <span class="badge badge--neutral" data-rapid-count>
                        <?= $view->e(count($submittedRows)) ?> Position(en)
                    </span>
                </div>

                <?php if (isset($errors['general'])): ?>
                    <div class="alert alert--error" role="alert">
                        <?= $view->e($errors['general']) ?>
                    </div>
                <?php elseif ($errors !== []): ?>
                    <div class="alert alert--error" role="alert">
                        Bitte prüfe die markierten Eingaben.
                    </div>
                <?php endif; ?>

                <form
                    method="post"
                    action="<?= $view->e($view->url('/inventory/rapid')) ?>"
                    data-rapid-inventory-form
                >
                    <input type="hidden" name="_csrf_token" value="<?= $view->e($csrfToken) ?>">
                    <input type="hidden" name="scope" value="<?= $view->e($scope) ?>">
                    <input type="hidden" name="location" value="<?= $view->e($location) ?>">
                    <input type="hidden" name="step" value="<?= $view->e($step) ?>">
                    <input type="hidden" name="chest_id" value="<?= $view->e($currentChest->id) ?>">

                    <div class="inventory-add-box">
                        <div class="rapid-entry-grid">
                            <div class="form-group">
                                <label class="form-label" for="rapid-item-input">Item suchen</label>
                                <div
                                    class="smart-search"
                                    data-smart-search
                                    data-rapid-item-search
                                    data-endpoint="<?= $view->e($view->url('/api/search/items')) ?>"
                                    data-mode="select"
                                    data-min-chars="0"
                                    data-quick-create="item"
                                >
                                    <input
                                        type="hidden"
                                        name="rapid_current_item_id"
                                        value=""
                                        data-smart-search-value
                                    >
                                    <input
                                        id="rapid-item-input"
                                        name="rapid_current_item_label"
                                        type="text"
                                        class="form-control"
                                        placeholder="Item eintippen → TAB oder ENTER …"
                                        autocomplete="off"
                                        role="combobox"
                                        aria-autocomplete="list"
                                        aria-expanded="false"
                                        aria-controls="rapid-item-listbox"
                                        data-smart-search-input
                                        data-rapid-item-input
                                    >
                                    <ul
                                        id="rapid-item-listbox"
                                        class="smart-search__list"
                                        role="listbox"
                                        aria-label="Item-Vorschläge"
                                        hidden
                                        data-smart-search-list
                                    ></ul>
                                </div>
                            </div>

                            <div class="form-group">
                                <label class="form-label" for="rapid-qty-input">Menge</label>
                                <input
                                    id="rapid-qty-input"
                                    name="rapid_current_qty"
                                    type="number"
                                    min="0"
                                    max="1000000000"
                                    step="1"
                                    class="form-control"
                                    placeholder="TAB = nächste · ENTER = fertig"
                                    data-rapid-qty-input
                                >
                            </div>

                            <div class="form-group filter-bar__actions">
                                <button
                                    type="button"
                                    class="btn btn--secondary btn--sm"
                                    data-rapid-add-btn
                                >
                                    + Position (TAB)
                                </button>
                            </div>
                        </div>

                        <p class="form-help form-section-gap--xs" data-rapid-feedback aria-live="polite"></p>
                    </div>

                    <div class="table-wrap form-section-gap">
                        <table class="data-table data-table--compact" data-rapid-table>
                            <thead>
                                <tr>
                                    <th scope="col">Erfasstes Item</th>
                                    <th scope="col">Kategorie</th>
                                    <th scope="col" class="text-right">Erfasste Menge (Ist)</th>
                                    <th scope="col" class="text-right">Aktion</th>
                                </tr>
                            </thead>
                            <tbody data-rapid-tbody>
                                <?php if ($submittedRows === []): ?>
                                    <tr data-rapid-empty-row>
                                        <td colspan="4" class="text-muted empty-table-cell">
                                            Noch keine Positionen erfasst – tippe oben dein erstes Item ein.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($submittedRows as $row): ?>
                                        <?php $rowErr = $errors['row_' . $row['itemId']] ?? null; ?>
                                        <tr data-rapid-row data-item-id="<?= $view->e($row['itemId']) ?>">
                                            <td><strong><?= $view->e($row['itemName']) ?></strong></td>
                                            <td class="text-nowrap">
                                                <span class="badge badge--neutral">
                                                    <?= $view->e($row['categoryLabel']) ?>
                                                </span>
                                            </td>
                                            <td class="text-right">
                                                <input
                                                    type="number"
                                                    name="rapid_items[<?= $view->e($row['itemId']) ?>]"
                                                    min="0"
                                                    max="1000000000"
                                                    step="1"
                                                    required
                                                    class="form-control form-control--compact inventory-qty-input<?= $rowErr !== null ? ' is-invalid' : '' ?>"
                                                    value="<?= $view->e($row['quantity']) ?>"
                                                    aria-label="Erfasste Menge für <?= $view->e($row['itemName']) ?>"
                                                >
                                                <?php if ($rowErr !== null): ?>
                                                    <p class="field-error" role="alert"><?= $view->e($rowErr) ?></p>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-right text-nowrap">
                                                <button
                                                    type="button"
                                                    class="btn btn--danger btn--sm"
                                                    data-rapid-remove-row
                                                >
                                                    Entfernen
                                                </button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if ($existingStockItems !== []): ?>
                        <div class="alert alert--info form-section-gap" role="status">
                            <strong>Bisheriger Soll-Bestand in „<?= $view->e($currentChest->name) ?>“:</strong>
                            <?php
                            $existingLabels = [];
                            foreach ($existingStockItems as $ex) {
                                $existingLabels[] = $ex['itemName'] . ' (' . number_format($ex['quantity'], 0, ',', '.') . ')';
                            }
                            ?>
                            <?= $view->e(implode(', ', $existingLabels)) ?>
                        </div>
                    <?php endif; ?>

                    <div class="form-grid form-section-gap">
                        <div class="form-group">
                            <label class="checkbox-label" for="rapid-zero-missing">
                                <input
                                    id="rapid-zero-missing"
                                    type="checkbox"
                                    name="zero_missing"
                                    value="1"
                                    <?= $zeroMissing ? 'checked' : '' ?>
                                >
                                <span>Nicht erfasste Altbestände dieser Kiste auf 0 setzen (Vollinventur)</span>
                            </label>
                            <span class="form-help">
                                Aktivieren, wenn du die Kiste vollständig durchgezählt hast und nicht genannte Items leer sind.
                            </span>
                        </div>

                        <div class="form-group">
                            <label class="form-label" for="rapid-note">Buchungstext (optional)</label>
                            <input
                                id="rapid-note"
                                name="reference_note"
                                type="text"
                                maxlength="255"
                                class="form-control<?= isset($errors['reference_note']) ? ' is-invalid' : '' ?>"
                                value="<?= $view->e($referenceNote) ?>"
                                placeholder="z. B. Loot-Run Sumpf / Wareneingang"
                            >
                            <?php if (isset($errors['reference_note'])): ?>
                                <p class="field-error" role="alert"><?= $view->e($errors['reference_note']) ?></p>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn btn--primary" data-rapid-submit-btn>
                            Inventur abschließen &amp; Einlagerungsvorschläge anzeigen (ENTER)
                        </button>
                    </div>
                </form>
            </div>
        </section>

    <?php else: ?>
        <!-- SCHRITT C: Ergebnis & Einlagerungsvorschläge mit 2 editierbaren Feldern -->
        <section class="section" aria-labelledby="putaway-heading">
            <div class="card">
                <div class="card-header">
                    <div>
                        <h2 id="putaway-heading" class="card-title">
                            Einlagerungsvorschläge für „<?= $view->e($currentChest->name) ?>“
                        </h2>
                        <p class="form-help">
                            Prüfe beim Einlagern beide Felder: <strong>Umbuchen</strong> (Menge aus dieser Kiste) und
                            <strong>Bestand Ziel danach</strong> (Soll nach Umbuchung – bei Abweichung durch Koop-Entnahmen einfach überschreiben).
                        </p>
                    </div>
                    <span class="badge badge--neutral">
                        <?= $view->e(count($putawayItems)) ?> Position(en) in Kiste
                    </span>
                </div>

                <?php if ($putawayItems === []): ?>
                    <div class="empty-state">
                        <p>
                            Lagerplatz „<?= $view->e($currentChest->name) ?>“ enthält aktuell keine Items mehr – alles erledigt!
                        </p>
                        <div class="row-actions">
                            <?php if ($nextChest !== null): ?>
                                <a
                                    class="btn btn--primary btn--sm"
                                    href="<?= $view->e($buildRapidUrl(['step' => $step + 1, 'done' => null])) ?>"
                                >
                                    Weiter zur nächsten Kiste: <?= $view->e($nextChest->name) ?> →
                                </a>
                            <?php else: ?>
                                <a class="btn btn--primary btn--sm" href="<?= $view->e($view->url('/inventory/rapid')) ?>">
                                    Neuen Lagerbereich zählen
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="crafting-ingredients-stack">
                        <?php foreach ($putawayItems as $pItem): ?>
                            <?php
                            $suggestions = $putawaySuggestions[$pItem['itemId']] ?? [];
                            ?>
                            <div class="crafting-ingredient">
                                <div class="crafting-ingredient__header">
                                    <div class="table-cell-title">
                                        <a href="<?= $view->e($view->url('/items/' . $pItem['itemId'])) ?>">
                                            <strong><?= $view->e($pItem['itemName']) ?></strong>
                                        </a>
                                        <span class="badge badge--neutral">
                                            <?= $view->e($pItem['categoryLabel']) ?>
                                        </span>
                                    </div>
                                    <span class="badge badge--info">
                                        In „<?= $view->e($currentChest->name) ?>“:
                                        <?= $view->e(number_format($pItem['quantity'], 0, ',', '.')) ?> Stk.
                                    </span>
                                </div>

                                <?php if ($suggestions === []): ?>
                                    <p class="form-help">
                                        Noch in keinem anderen Lagerplatz vorhanden – wähle unten eine freie Zielkiste aus.
                                    </p>
                                <?php else: ?>
                                    <div class="putaway-list">
                                        <?php foreach ($suggestions as $sug): ?>
                                            <form
                                                method="post"
                                                action="<?= $view->e($view->url('/inventory/rapid/transfer')) ?>"
                                                class="putaway-row-form"
                                                data-putaway-form
                                                data-target-current-qty="<?= $view->e($sug['targetCurrentQty']) ?>"
                                            >
                                                <input type="hidden" name="_csrf_token" value="<?= $view->e($csrfToken) ?>">
                                                <input type="hidden" name="scope" value="<?= $view->e($scope) ?>">
                                                <input type="hidden" name="location" value="<?= $view->e($location) ?>">
                                                <input type="hidden" name="step" value="<?= $view->e($step) ?>">
                                                <input type="hidden" name="from_chest_id" value="<?= $view->e($currentChest->id) ?>">
                                                <input type="hidden" name="to_chest_id" value="<?= $view->e($sug['chestId']) ?>">
                                                <input type="hidden" name="item_id" value="<?= $view->e($pItem['itemId']) ?>">

                                                <div class="putaway-row__target">
                                                    <div class="table-cell-title">
                                                        <a href="<?= $view->e($view->url('/chests/' . $sug['chestId'])) ?>">
                                                            <strong><?= $view->e($sug['chestName']) ?></strong>
                                                        </a>
                                                        <?php if ($sug['matchType'] === 'same_item'): ?>
                                                            <span class="badge badge--success">Liegt dort bereits</span>
                                                        <?php else: ?>
                                                            <span class="badge badge--warning">Gleiche Kategorie</span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <span class="form-help">
                                                        <?php if ($sug['chestLocation'] !== null): ?>
                                                            <?= $view->e($sug['chestLocation']) ?> ·
                                                        <?php endif; ?>
                                                        Ziel vorher: <?= $view->e(number_format($sug['targetCurrentQty'], 0, ',', '.')) ?> Stk.
                                                        · <?= $view->e($sug['usedSlots']) ?>/<?= $view->e($sug['slotCapacity']) ?> Slots
                                                    </span>
                                                </div>

                                                <div class="putaway-row__field">
                                                    <label class="form-label">Umbuchen</label>
                                                    <input
                                                        type="number"
                                                        name="transfer_qty"
                                                        min="1"
                                                        max="<?= $view->e($pItem['quantity']) ?>"
                                                        step="1"
                                                        required
                                                        class="form-control form-control--compact inventory-qty-input"
                                                        value="<?= $view->e($sug['defaultTransferQty']) ?>"
                                                        aria-label="Umbuchungsmenge für <?= $view->e($pItem['itemName']) ?> nach <?= $view->e($sug['chestName']) ?>"
                                                        data-putaway-transfer-input
                                                    >
                                                </div>

                                                <div class="putaway-row__field">
                                                    <label class="form-label">Bestand Ziel danach</label>
                                                    <input
                                                        type="number"
                                                        name="target_final_qty"
                                                        min="0"
                                                        max="1000000000"
                                                        step="1"
                                                        required
                                                        class="form-control form-control--compact inventory-qty-input"
                                                        value="<?= $view->e($sug['defaultTargetAfter']) ?>"
                                                        aria-label="Tatsächlicher Bestand in <?= $view->e($sug['chestName']) ?> nach Umbuchung"
                                                        data-putaway-target-after-input
                                                    >
                                                    <span class="form-help putaway-corr-hint" data-putaway-corr-hint>
                                                        Soll danach: <?= $view->e(number_format($sug['defaultTargetAfter'], 0, ',', '.')) ?> Stk.
                                                    </span>
                                                </div>

                                                <div class="putaway-row__action">
                                                    <button type="submit" class="btn btn--primary btn--sm">
                                                        Umbuchen
                                                    </button>
                                                </div>
                                            </form>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>

                                <?php if ($otherActiveChests !== []): ?>
                                    <form
                                        method="post"
                                        action="<?= $view->e($view->url('/inventory/rapid/transfer')) ?>"
                                        class="putaway-row-form putaway-row-form--custom"
                                        data-putaway-custom-form
                                        data-stock-endpoint="<?= $view->e($view->url('/api/stock')) ?>"
                                        data-item-id="<?= $view->e($pItem['itemId']) ?>"
                                        data-target-current-qty="0"
                                    >
                                        <input type="hidden" name="_csrf_token" value="<?= $view->e($csrfToken) ?>">
                                        <input type="hidden" name="scope" value="<?= $view->e($scope) ?>">
                                        <input type="hidden" name="location" value="<?= $view->e($location) ?>">
                                        <input type="hidden" name="step" value="<?= $view->e($step) ?>">
                                        <input type="hidden" name="from_chest_id" value="<?= $view->e($currentChest->id) ?>">
                                        <input type="hidden" name="item_id" value="<?= $view->e($pItem['itemId']) ?>">

                                        <div class="putaway-row__target">
                                            <label class="form-label">Andere Zielkiste wählen</label>
                                            <select
                                                name="to_chest_id"
                                                required
                                                class="form-control form-control--compact"
                                                data-putaway-custom-chest
                                            >
                                                <option value="">Zielkiste wählen …</option>
                                                <?php foreach ($otherActiveChests as $otherChest): ?>
                                                    <option value="<?= $view->e($otherChest->id) ?>">
                                                        <?= $view->e($otherChest->name) ?>
                                                        <?php if ($otherChest->location !== null): ?>
                                                            (<?= $view->e($otherChest->location) ?>)
                                                        <?php endif; ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>

                                        <div class="putaway-row__field">
                                            <label class="form-label">Umbuchen</label>
                                            <input
                                                type="number"
                                                name="transfer_qty"
                                                min="1"
                                                max="<?= $view->e($pItem['quantity']) ?>"
                                                step="1"
                                                required
                                                class="form-control form-control--compact inventory-qty-input"
                                                value="<?= $view->e($pItem['quantity']) ?>"
                                                data-putaway-transfer-input
                                            >
                                        </div>

                                        <div class="putaway-row__field">
                                            <label class="form-label">Bestand Ziel danach</label>
                                            <input
                                                type="number"
                                                name="target_final_qty"
                                                min="0"
                                                max="1000000000"
                                                step="1"
                                                required
                                                class="form-control form-control--compact inventory-qty-input"
                                                value="<?= $view->e($pItem['quantity']) ?>"
                                                data-putaway-target-after-input
                                            >
                                            <span class="form-help putaway-corr-hint" data-putaway-corr-hint>
                                                Nach Kistenwahl wird Soll danach geladen.
                                            </span>
                                        </div>

                                        <div class="putaway-row__action">
                                            <button type="submit" class="btn btn--secondary btn--sm">
                                                Umbuchen
                                            </button>
                                        </div>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>
<?php endif; ?>