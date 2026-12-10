<?php

declare(strict_types=1);

/**
 * Kisten-Schnellinventur (/inventory).
 *
 * @var \ValheimWms\Core\View $view
 * @var string $csrfToken
 * @var list<\ValheimWms\Model\Chest> $activeChests
 * @var \ValheimWms\Model\Chest|null $selectedChest
 * @var string $chestSearchLabel
 * @var list<array{
 *     itemId: int,
 *     itemName: string,
 *     categoryLabel: string,
 *     stackSize: int,
 *     expectedQty: int,
 *     countedQty: string,
 *     lastInventoryAt: ?string,
 *     isNew: bool
 * }> $rows
 * @var string $referenceNote
 * @var array{id: string, label: string, qty: string} $newItemDraft
 * @var array<string, string> $errors
 */

$formatDateTime = static function (?string $raw): string {
    if ($raw === null || $raw === '') {
        return 'Noch nie';
    }

    $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw);

    return $parsed instanceof \DateTimeImmutable ? $parsed->format('d.m.Y H:i') : $raw;
};

$formatDelta = static function (int $delta): string {
    if ($delta > 0) {
        return '+' . number_format($delta, 0, ',', '.');
    }
    if ($delta < 0) {
        return '-' . number_format(abs($delta), 0, ',', '.');
    }

    return '±0';
};

$deltaClass = static function (int $delta): string {
    return match (true) {
        $delta > 0 => 'delta-positive',
        $delta < 0 => 'delta-negative',
        default    => 'delta-neutral',
    };
};
?>

<section class="page-header" aria-labelledby="inventory-heading">
    <div class="page-header-text">
        <h1 id="inventory-heading">
            <?= $view->e($selectedChest !== null ? 'Inventur: ' . $selectedChest->name : 'Inventur') ?>
        </h1>
        <p class="page-subtitle">
            Soll-/Ist-Abgleich pro Lagerplatz – Differenzen werden automatisch als Inventurbuchung protokolliert
        </p>
    </div>
    <div class="row-actions">
        <nav class="mode-tabs" aria-label="Inventur-Modus wählen">
            <a class="mode-tab is-active" href="<?= $view->e($view->url('/inventory')) ?>" aria-current="page">
                Standard-Inventur
            </a>
            <a class="mode-tab" href="<?= $view->e($view->url('/inventory/rapid')) ?>">
                Schnell-Inventur
            </a>
        </nav>
        <?php if ($selectedChest !== null): ?>
            <a
                class="btn btn--secondary btn--sm"
                href="<?= $view->e($view->url('/chests/' . $selectedChest->id)) ?>"
            >
                Zum Kisten-Konto
            </a>
        <?php endif; ?>
        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/bookings')) ?>">
            Zum Buchungsjournal
        </a>
    </div>
</section>

<section class="section" aria-label="Lagerplatz für Inventur auswählen">
    <form
        class="card filter-bar"
        method="get"
        action="<?= $view->e($view->url('/inventory')) ?>"
        data-inventory-chest-picker
    >
        <div class="inventory-picker-grid">
            <div class="form-group">
                <label class="form-label" for="inventory-chest-search">Lagerplatz wählen</label>
                <div
                    class="smart-search"
                    data-smart-search
                    data-endpoint="<?= $view->e($view->url('/api/search/chests')) ?>"
                    data-mode="select"
                    data-min-chars="0"
                >
                    <input
                        type="hidden"
                        name="chest_id"
                        value="<?= $view->e($selectedChest !== null ? (string) $selectedChest->id : '') ?>"
                        data-smart-search-value
                    >
                    <input
                        id="inventory-chest-search"
                        name="chest_label"
                        type="text"
                        class="form-control<?= isset($errors['chest_select']) ? ' is-invalid' : '' ?>"
                        value="<?= $view->e($chestSearchLabel) ?>"
                        placeholder="Lagerplatz suchen (z. B. Steine, 3-2-2 oder 322) …"
                        autocomplete="off"
                        role="combobox"
                        aria-autocomplete="list"
                        aria-expanded="false"
                        aria-controls="inventory-chest-listbox"
                        data-smart-search-input
                    >
                    <ul
                        id="inventory-chest-listbox"
                        class="smart-search__list"
                        role="listbox"
                        aria-label="Lagerplatz-Vorschläge"
                        hidden
                        data-smart-search-list
                    ></ul>
                </div>
                <?php if (isset($errors['chest_select'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['chest_select']) ?></p>
                <?php endif; ?>
            </div>

            <div class="form-group filter-bar__actions">
                <div class="row-actions">
                    <button type="submit" class="btn btn--primary btn--sm">Lagerplatz laden</button>
                    <?php if ($selectedChest !== null): ?>
                        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/inventory')) ?>">
                            Alle Lagerplätze
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </form>
</section>

<?php if ($selectedChest === null): ?>
    <section class="section" aria-labelledby="inventory-quicklist-heading">
        <div class="card">
            <div class="card-header">
                <h2 id="inventory-quicklist-heading" class="card-title">Aktive Lagerplätze (Schnellauswahl)</h2>
                <span class="badge badge--neutral">
                    <?= $view->e(count($activeChests)) ?> aktiv
                </span>
            </div>

            <?php if ($activeChests === []): ?>
                <div class="empty-state">
                    <p>Noch keine aktiven Lagerplätze vorhanden.</p>
                    <a class="btn btn--primary btn--sm" href="<?= $view->e($view->url('/chests/create')) ?>">
                        Ersten Lagerplatz anlegen
                    </a>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table data-table--compact">
                        <thead>
                            <tr>
                                <th scope="col">Lagerplatz</th>
                                <th scope="col">Standort</th>
                                <th scope="col">Kistentyp</th>
                                <th scope="col" class="text-right">Bestand</th>
                                <th scope="col">Letzte Inventur</th>
                                <th scope="col" class="text-right">Aktion</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($activeChests as $chest): ?>
                                <tr>
                                    <td>
                                        <div class="table-cell-title">
                                            <strong><?= $view->e($chest->name) ?></strong>
                                            <?php if ($chest->code !== null): ?>
                                                <code class="code-inline"><?= $view->e($chest->code) ?></code>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <?= $chest->location !== null
                                            ? $view->e($chest->location)
                                            : '<span class="text-muted">–</span>' ?>
                                    </td>
                                    <td class="text-nowrap"><?= $view->e($chest->typeSummary()) ?></td>
                                    <td class="text-right text-nowrap">
                                        <strong><?= $view->e(number_format($chest->totalUnits, 0, ',', '.')) ?></strong>
                                        <span class="text-muted">(<?= $view->e($chest->itemPositions) ?> Pos.)</span>
                                    </td>
                                    <td class="text-nowrap text-muted">
                                        <?= $view->e($formatDateTime($chest->lastInventoryAt)) ?>
                                    </td>
                                    <td class="text-right text-nowrap">
                                        <a
                                            class="btn btn--primary btn--sm"
                                            href="<?= $view->e($view->url('/inventory') . '?chest_id=' . $chest->id) ?>"
                                        >
                                            Inventur öffnen
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php else: ?>
    <section class="section" aria-labelledby="inventory-sheet-heading">
        <div class="card">
            <div class="card-header">
                <div>
                    <h2 id="inventory-sheet-heading" class="card-title">
                        Zählliste: <?= $view->e($selectedChest->name) ?>
                    </h2>
                    <p class="form-help">
                        <?= $view->e($selectedChest->typeSummary()) ?>
                        <?php if ($selectedChest->location !== null): ?>
                            · <?= $view->e($selectedChest->location) ?>
                        <?php endif; ?>
                        · <?= $view->e($selectedChest->usedSlots) ?> / <?= $view->e($selectedChest->slotCapacity) ?> Slots
                        · Letzte Inventur: <?= $view->e($formatDateTime($selectedChest->lastInventoryAt)) ?>
                    </p>
                </div>
                <span class="badge badge--neutral" data-inventory-summary>
                    <?= $view->e(count($rows)) ?> Position(en)
                </span>
            </div>

            <?php if (isset($errors['general'])): ?>
                <div class="alert alert--error" role="alert">
                    <?= $view->e($errors['general']) ?>
                </div>
            <?php elseif ($errors !== []): ?>
                <div class="alert alert--error" role="alert">
                    Bitte prüfe die markierten Inventur-Eingaben.
                </div>
            <?php endif; ?>

            <form
                method="post"
                action="<?= $view->e($view->url('/inventory/book')) ?>"
                data-inventory-form
            >
                <input type="hidden" name="_csrf_token" value="<?= $view->e($csrfToken) ?>">
                <input type="hidden" name="chest_id" value="<?= $view->e($selectedChest->id) ?>">

                <div class="table-wrap">
                    <table class="data-table data-table--compact" data-inventory-table>
                        <thead>
                            <tr>
                                <th scope="col">Item</th>
                                <th scope="col">Kategorie</th>
                                <th scope="col" class="text-right">Soll</th>
                                <th scope="col" class="text-right">Ist (gezählt)</th>
                                <th scope="col" class="text-right">Delta</th>
                                <th scope="col">Zuletzt gezählt</th>
                                <th scope="col" class="text-right">Aktion</th>
                            </tr>
                        </thead>
                        <tbody data-inventory-tbody>
                            <?php if ($rows === []): ?>
                                <tr data-inventory-empty-row>
                                    <td colspan="7" class="text-muted empty-table-cell">
                                        Dieser Lagerplatz ist aktuell leer – füge unten ein vorgefundenes Item hinzu.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($rows as $row): ?>
                                    <?php
                                    $rowErrorKey = 'row_' . $row['itemId'];
                                    $hasRowError = isset($errors[$rowErrorKey]);
                                    $parsedCounted = ctype_digit($row['countedQty'])
                                        ? (int) $row['countedQty']
                                        : $row['expectedQty'];
                                    $rowDelta = $parsedCounted - $row['expectedQty'];
                                    ?>
                                    <tr data-inventory-row data-item-id="<?= $view->e($row['itemId']) ?>">
                                        <td>
                                            <div class="table-cell-title">
                                                <a href="<?= $view->e($view->url('/items/' . $row['itemId'])) ?>">
                                                    <strong><?= $view->e($row['itemName']) ?></strong>
                                                </a>
                                                <?php if ($row['isNew']): ?>
                                                    <span class="badge badge--info">Neu</span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td class="text-nowrap">
                                            <span class="badge badge--neutral">
                                                <?= $view->e($row['categoryLabel']) ?>
                                            </span>
                                        </td>
                                        <td
                                            class="text-right text-nowrap"
                                            data-expected-qty="<?= $view->e($row['expectedQty']) ?>"
                                        >
                                            <?= $view->e(number_format($row['expectedQty'], 0, ',', '.')) ?>
                                        </td>
                                        <td class="text-right">
                                            <input
                                                type="number"
                                                name="counted[<?= $view->e($row['itemId']) ?>]"
                                                min="0"
                                                max="1000000000"
                                                step="1"
                                                required
                                                class="form-control form-control--compact inventory-qty-input<?= $hasRowError ? ' is-invalid' : '' ?>"
                                                value="<?= $view->e($row['countedQty']) ?>"
                                                aria-label="Gezählter Ist-Bestand für <?= $view->e($row['itemName']) ?>"
                                                aria-invalid="<?= $hasRowError ? 'true' : 'false' ?>"
                                                data-inventory-qty-input
                                            >
                                            <?php if ($hasRowError): ?>
                                                <p class="field-error" role="alert">
                                                    <?= $view->e($errors[$rowErrorKey]) ?>
                                                </p>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-right text-nowrap">
                                            <strong
                                                class="<?= $view->e($deltaClass($rowDelta)) ?>"
                                                data-inventory-delta
                                            >
                                                <?= $view->e($formatDelta($rowDelta)) ?>
                                            </strong>
                                        </td>
                                        <td class="text-nowrap text-muted">
                                            <?= $view->e($formatDateTime($row['lastInventoryAt'])) ?>
                                        </td>
                                        <td class="text-right text-nowrap">
                                            <?php if ($row['isNew']): ?>
                                                <button
                                                    type="button"
                                                    class="btn btn--danger btn--sm"
                                                    data-inventory-remove-row
                                                >
                                                    Entfernen
                                                </button>
                                            <?php else: ?>
                                                <button
                                                    type="button"
                                                    class="btn btn--secondary btn--sm"
                                                    title="Auf 0 setzen (Item nicht mehr in dieser Kiste)"
                                                    data-inventory-zero-row
                                                >
                                                    Auf 0
                                                </button>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <div class="inventory-add-box" data-inventory-add-box>
                    <h3 class="inventory-add-box__title">Neu vorgefundenes Item hinzufügen</h3>
                    <div class="inventory-add-grid">
                        <div class="form-group">
                            <label class="form-label" for="inventory-add-item">Item suchen</label>
                            <div
                                class="smart-search"
                                data-smart-search
                                data-inventory-add-search
                                data-endpoint="<?= $view->e($view->url('/api/search/items')) ?>"
                                data-mode="select"
                                data-min-chars="0"
                                data-quick-create="item"
                            >
                                <input
                                    type="hidden"
                                    name="new_item_id"
                                    value="<?= $view->e($newItemDraft['id']) ?>"
                                    data-smart-search-value
                                >
                                <input
                                    id="inventory-add-item"
                                    name="new_item_label"
                                    type="text"
                                    class="form-control<?= isset($errors['new_item']) ? ' is-invalid' : '' ?>"
                                    value="<?= $view->e($newItemDraft['label']) ?>"
                                    placeholder="Item eintippen (z. B. auge, Stein, Feuerstein) …"
                                    autocomplete="off"
                                    role="combobox"
                                    aria-autocomplete="list"
                                    aria-expanded="false"
                                    aria-controls="inventory-add-item-list"
                                    data-smart-search-input
                                >
                                <ul
                                    id="inventory-add-item-list"
                                    class="smart-search__list"
                                    role="listbox"
                                    aria-label="Item-Vorschläge"
                                    hidden
                                    data-smart-search-list
                                ></ul>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="form-label" for="inventory-add-qty">Gezählte Menge</label>
                            <input
                                id="inventory-add-qty"
                                name="new_item_qty"
                                type="number"
                                min="0"
                                max="1000000000"
                                step="1"
                                class="form-control"
                                value="<?= $view->e($newItemDraft['qty']) ?>"
                                placeholder="z. B. 25"
                                data-inventory-add-qty
                            >
                        </div>

                        <div class="form-group filter-bar__actions">
                            <button
                                type="button"
                                class="btn btn--secondary btn--sm"
                                data-inventory-add-btn
                            >
                                + Zeile hinzufügen
                            </button>
                        </div>
                    </div>

                    <?php if (isset($errors['new_item'])): ?>
                        <p class="field-error" role="alert"><?= $view->e($errors['new_item']) ?></p>
                    <?php endif; ?>
                    <p class="form-help" data-inventory-add-feedback aria-live="polite"></p>
                </div>

                <div class="form-grid form-section-gap">
                    <div class="form-group">
                        <label class="form-label" for="inventory-note">Buchungstext / Anlass (optional)</label>
                        <input
                            id="inventory-note"
                            name="reference_note"
                            type="text"
                            maxlength="255"
                            class="form-control<?= isset($errors['reference_note']) ? ' is-invalid' : '' ?>"
                            value="<?= $view->e($referenceNote) ?>"
                            placeholder="z. B. Abend-Inventur nach Sumpf-Tour"
                        >
                        <?php if (isset($errors['reference_note'])): ?>
                            <p class="field-error" role="alert"><?= $view->e($errors['reference_note']) ?></p>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn--primary">
                        Inventur verbuchen
                    </button>
                    <a class="btn btn--secondary" href="<?= $view->e($view->url('/inventory')) ?>">
                        Andere Kiste wählen
                    </a>
                </div>
            </form>
        </div>
    </section>
<?php endif; ?>