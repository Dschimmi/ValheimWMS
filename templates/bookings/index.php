<?php

declare(strict_types=1);

/**
 * Buchungszentrale (/bookings): Zugang, Abgang, Umbuchung & paginiertes Journal.
 *
 * @var \ValheimWms\Core\View $view
 * @var string $csrfToken
 * @var 'receipt'|'issue'|'transfer' $activeMode
 * @var array{
 *     chest_id: string,
 *     chest_label: string,
 *     from_chest_id: string,
 *     from_chest_label: string,
 *     to_chest_id: string,
 *     to_chest_label: string,
 *     item_id: string,
 *     item_label: string,
 *     quantity: string,
 *     reference_note: string
 * } $formData
 * @var array<string, string> $errors
 * @var int|null $availableStock
 * @var list<\ValheimWms\Model\BookingJournalEntry> $entries
 * @var list<\ValheimWms\Model\Chest> $chests
 * @var list<\ValheimWms\Model\Item> $items
 * @var array<string, string> $bookingTypeOptions
 * @var bool $reconciliationOk
 * @var int $discrepancyCount
 * @var array{
 *     type: string,
 *     filter_chest_id: ?int,
 *     filter_item_id: ?int
 * } $filters
 * @var array{
 *     currentPage: int,
 *     totalPages: int,
 *     totalEntries: int,
 *     pageSize: int
 * } $pagination
 */

$actionPath = match ($activeMode) {
    'issue'    => '/bookings/issue',
    'transfer' => '/bookings/transfer',
    default    => '/bookings/receipt',
};

$submitLabel = match ($activeMode) {
    'issue'    => '− Abgang verbuchen',
    'transfer' => '⇄ Umbuchung verbuchen',
    default    => '+ Zugang verbuchen',
};

$hasJournalFilter = $filters['type'] !== ''
    || $filters['filter_chest_id'] !== null
    || $filters['filter_item_id'] !== null;

/**
 * Erzeugt eine /bookings-URL unter Beibehaltung der übrigen Query-Parameter.
 *
 * @param array<string, int|string|null> $overrides
 */
$buildBookingsUrl = static function (array $overrides = []) use ($view, $activeMode, $filters): string {
    $query = [
        'mode'            => $activeMode,
        'type'            => $filters['type'] !== '' ? $filters['type'] : null,
        'filter_chest_id' => $filters['filter_chest_id'],
        'filter_item_id'  => $filters['filter_item_id'],
    ];

    foreach ($overrides as $key => $val) {
        $query[$key] = $val;
    }

    $filtered = array_filter(
        $query,
        static fn (mixed $v): bool => $v !== null && $v !== ''
    );

    $base = $view->url('/bookings');

    return $filtered === [] ? $base : $base . '?' . http_build_query($filtered);
};
?>

<section class="page-header" aria-labelledby="bookings-heading">
    <div class="page-header-text">
        <h1 id="bookings-heading">Buchungen</h1>
        <p class="page-subtitle">Explizite Zugänge, Abgänge, Umbuchungen und lückenloses Buchungsjournal</p>
    </div>
    <div class="row-actions">
        <?php if ($reconciliationOk): ?>
            <span class="badge badge--success">Salden &amp; Journal synchron</span>
        <?php else: ?>
            <span class="badge badge--error">
                Salden-Abweichung (<?= $view->e($discrepancyCount) ?>)
            </span>
        <?php endif; ?>
        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/inventory')) ?>">
            Zur Inventur
        </a>
    </div>
</section>

<section class="section" aria-labelledby="booking-form-heading">
    <div class="card">
        <div class="card-header">
            <h2 id="booking-form-heading" class="card-title">Lagerbewegung verbuchen</h2>
            <nav class="mode-tabs" aria-label="Buchungsart wählen">
                <a
                    class="mode-tab<?= $activeMode === 'receipt' ? ' is-active' : '' ?>"
                    href="<?= $view->e($buildBookingsUrl(['mode' => 'receipt', 'page' => null])) ?>"
                    <?= $activeMode === 'receipt' ? 'aria-current="page"' : '' ?>
                >
                    + Zugang
                </a>
                <a
                    class="mode-tab<?= $activeMode === 'issue' ? ' is-active' : '' ?>"
                    href="<?= $view->e($buildBookingsUrl(['mode' => 'issue', 'page' => null])) ?>"
                    <?= $activeMode === 'issue' ? 'aria-current="page"' : '' ?>
                >
                    − Abgang
                </a>
                <a
                    class="mode-tab<?= $activeMode === 'transfer' ? ' is-active' : '' ?>"
                    href="<?= $view->e($buildBookingsUrl(['mode' => 'transfer', 'page' => null])) ?>"
                    <?= $activeMode === 'transfer' ? 'aria-current="page"' : '' ?>
                >
                    ⇄ Umbuchung
                </a>
            </nav>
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
            action="<?= $view->e($view->url($actionPath)) ?>"
            data-booking-stock-form
            data-stock-endpoint="<?= $view->e($view->url('/api/stock')) ?>"
            data-booking-mode="<?= $view->e($activeMode) ?>"
        >
            <input type="hidden" name="_csrf_token" value="<?= $view->e($csrfToken) ?>">

            <div class="form-grid">
                <?php if ($activeMode === 'transfer'): ?>
                    <div class="form-group">
                        <label class="form-label" for="booking-from-chest">
                            Quell-Lagerplatz <span class="required-mark" aria-hidden="true">*</span>
                        </label>
                        <div
                            class="smart-search"
                            data-smart-search
                            data-endpoint="<?= $view->e($view->url('/api/search/chests')) ?>"
                            data-mode="select"
                            data-min-chars="0"
                            data-quick-create="chest"
                        >
                            <input
                                type="hidden"
                                name="from_chest_id"
                                value="<?= $view->e($formData['from_chest_id']) ?>"
                                data-smart-search-value
                                data-stock-chest-id
                            >
                            <input
                                id="booking-from-chest"
                                name="from_chest_label"
                                type="text"
                                class="form-control<?= isset($errors['from_chest_id']) ? ' is-invalid' : '' ?>"
                                value="<?= $view->e($formData['from_chest_label']) ?>"
                                placeholder="Quell-Kiste suchen (z. B. Steine, 322) …"
                                autocomplete="off"
                                required
                                role="combobox"
                                aria-autocomplete="list"
                                aria-expanded="false"
                                aria-controls="booking-from-chest-list"
                                aria-invalid="<?= isset($errors['from_chest_id']) ? 'true' : 'false' ?>"
                                data-smart-search-input
                            >
                            <ul
                                id="booking-from-chest-list"
                                class="smart-search__list"
                                role="listbox"
                                aria-label="Quell-Lagerplatz-Vorschläge"
                                hidden
                                data-smart-search-list
                            ></ul>
                        </div>
                        <?php if (isset($errors['from_chest_id'])): ?>
                            <p class="field-error" role="alert"><?= $view->e($errors['from_chest_id']) ?></p>
                        <?php endif; ?>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="booking-to-chest">
                            Ziel-Lagerplatz <span class="required-mark" aria-hidden="true">*</span>
                        </label>
                        <div
                            class="smart-search"
                            data-smart-search
                            data-endpoint="<?= $view->e($view->url('/api/search/chests')) ?>"
                            data-mode="select"
                            data-min-chars="0"
                            data-quick-create="chest"
                        >
                            <input
                                type="hidden"
                                name="to_chest_id"
                                value="<?= $view->e($formData['to_chest_id']) ?>"
                                data-smart-search-value
                            >
                            <input
                                id="booking-to-chest"
                                name="to_chest_label"
                                type="text"
                                class="form-control<?= isset($errors['to_chest_id']) ? ' is-invalid' : '' ?>"
                                value="<?= $view->e($formData['to_chest_label']) ?>"
                                placeholder="Ziel-Kiste suchen …"
                                autocomplete="off"
                                required
                                role="combobox"
                                aria-autocomplete="list"
                                aria-expanded="false"
                                aria-controls="booking-to-chest-list"
                                aria-invalid="<?= isset($errors['to_chest_id']) ? 'true' : 'false' ?>"
                                data-smart-search-input
                            >
                            <ul
                                id="booking-to-chest-list"
                                class="smart-search__list"
                                role="listbox"
                                aria-label="Ziel-Lagerplatz-Vorschläge"
                                hidden
                                data-smart-search-list
                            ></ul>
                        </div>
                        <?php if (isset($errors['to_chest_id'])): ?>
                            <p class="field-error" role="alert"><?= $view->e($errors['to_chest_id']) ?></p>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="form-group">
                        <label class="form-label" for="booking-chest">
                            Lagerplatz <span class="required-mark" aria-hidden="true">*</span>
                        </label>
                        <div
                            class="smart-search"
                            data-smart-search
                            data-endpoint="<?= $view->e($view->url('/api/search/chests')) ?>"
                            data-mode="select"
                            data-min-chars="0"
                            data-quick-create="chest"
                        >
                            <input
                                type="hidden"
                                name="chest_id"
                                value="<?= $view->e($formData['chest_id']) ?>"
                                data-smart-search-value
                                data-stock-chest-id
                            >
                            <input
                                id="booking-chest"
                                name="chest_label"
                                type="text"
                                class="form-control<?= isset($errors['chest_id']) ? ' is-invalid' : '' ?>"
                                value="<?= $view->e($formData['chest_label']) ?>"
                                placeholder="Lagerplatz suchen (z. B. Steine, 322) …"
                                autocomplete="off"
                                required
                                role="combobox"
                                aria-autocomplete="list"
                                aria-expanded="false"
                                aria-controls="booking-chest-list"
                                aria-invalid="<?= isset($errors['chest_id']) ? 'true' : 'false' ?>"
                                data-smart-search-input
                            >
                            <ul
                                id="booking-chest-list"
                                class="smart-search__list"
                                role="listbox"
                                aria-label="Lagerplatz-Vorschläge"
                                hidden
                                data-smart-search-list
                            ></ul>
                        </div>
                        <?php if (isset($errors['chest_id'])): ?>
                            <p class="field-error" role="alert"><?= $view->e($errors['chest_id']) ?></p>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <div class="form-group">
                    <label class="form-label" for="booking-item">
                        Item <span class="required-mark" aria-hidden="true">*</span>
                    </label>
                    <div
                        class="smart-search"
                        data-smart-search
                        data-endpoint="<?= $view->e($view->url('/api/search/items')) ?>"
                        data-mode="select"
                        data-min-chars="0"
                        data-quick-create="item"
                    >
                        <input
                            type="hidden"
                            name="item_id"
                            value="<?= $view->e($formData['item_id']) ?>"
                            data-smart-search-value
                            data-stock-item-id
                        >
                        <input
                            id="booking-item"
                            name="item_label"
                            type="text"
                            class="form-control<?= isset($errors['item_id']) ? ' is-invalid' : '' ?>"
                            value="<?= $view->e($formData['item_label']) ?>"
                            placeholder="Item suchen (z. B. auge, Stein) …"
                            autocomplete="off"
                            required
                            role="combobox"
                            aria-autocomplete="list"
                            aria-expanded="false"
                            aria-controls="booking-item-list"
                            aria-invalid="<?= isset($errors['item_id']) ? 'true' : 'false' ?>"
                            data-smart-search-input
                        >
                        <ul
                            id="booking-item-list"
                            class="smart-search__list"
                            role="listbox"
                            aria-label="Item-Vorschläge"
                            hidden
                            data-smart-search-list
                        ></ul>
                    </div>
                    <?php if (isset($errors['item_id'])): ?>
                        <p class="field-error" role="alert"><?= $view->e($errors['item_id']) ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="form-grid form-section-gap">
                <div class="form-group">
                    <label class="form-label" for="booking-quantity">
                        Menge <span class="required-mark" aria-hidden="true">*</span>
                    </label>
                    <input
                        id="booking-quantity"
                        name="quantity"
                        type="number"
                        min="1"
                        max="1000000000"
                        step="1"
                        class="form-control<?= isset($errors['quantity']) ? ' is-invalid' : '' ?>"
                        value="<?= $view->e($formData['quantity']) ?>"
                        placeholder="z. B. 50"
                        required
                        aria-invalid="<?= isset($errors['quantity']) ? 'true' : 'false' ?>"
                    >
                    <?php if (isset($errors['quantity'])): ?>
                        <p class="field-error" role="alert"><?= $view->e($errors['quantity']) ?></p>
                    <?php else: ?>
                        <span
                            class="form-help stock-hint<?= $availableStock === 0 ? ' stock-hint--zero' : '' ?>"
                            data-stock-hint
                        >
                            <?php if ($availableStock !== null): ?>
                                Aktueller Bestand am Lagerplatz: <?= $view->e(number_format($availableStock, 0, ',', '.')) ?> Stk.
                            <?php else: ?>
                                Nach Auswahl von Lagerplatz und Item wird der aktuelle Bestand angezeigt.
                            <?php endif; ?>
                        </span>
                    <?php endif; ?>
                </div>

                <div class="form-group">
                    <label class="form-label" for="booking-note">Buchungstext / Anlass (optional)</label>
                    <input
                        id="booking-note"
                        name="reference_note"
                        type="text"
                        maxlength="255"
                        class="form-control<?= isset($errors['reference_note']) ? ' is-invalid' : '' ?>"
                        value="<?= $view->e($formData['reference_note']) ?>"
                        placeholder="z. B. Sumpf-Expedition, Umzug ins Langhaus"
                        aria-invalid="<?= isset($errors['reference_note']) ? 'true' : 'false' ?>"
                    >
                    <?php if (isset($errors['reference_note'])): ?>
                        <p class="field-error" role="alert"><?= $view->e($errors['reference_note']) ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn--primary">
                    <?= $view->e($submitLabel) ?>
                </button>
            </div>
        </form>
    </div>
</section>

<section class="section" aria-labelledby="journal-heading">
    <div class="card">
        <div class="card-header">
            <h2 id="journal-heading" class="card-title">Buchungsjournal</h2>
            <span class="badge badge--neutral">
                <?= $view->e(number_format($pagination['totalEntries'], 0, ',', '.')) ?> Bewegung(en)
            </span>
        </div>

        <form class="journal-filter-form" method="get" action="<?= $view->e($view->url('/bookings')) ?>">
            <input type="hidden" name="mode" value="<?= $view->e($activeMode) ?>">
            <div class="journal-filter-grid">
                <div class="form-group">
                    <label class="form-label" for="journal-filter-type">Buchungsart</label>
                    <select id="journal-filter-type" name="type" class="form-control">
                        <option value="">Alle Arten</option>
                        <?php foreach ($bookingTypeOptions as $value => $label): ?>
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
                    <label class="form-label" for="journal-filter-chest">Lagerplatz</label>
                    <select id="journal-filter-chest" name="filter_chest_id" class="form-control">
                        <option value="">Alle Lagerplätze</option>
                        <?php foreach ($chests as $chest): ?>
                            <option
                                value="<?= $view->e($chest->id) ?>"
                                <?= $filters['filter_chest_id'] === $chest->id ? 'selected' : '' ?>
                            >
                                <?= $view->e($chest->name) ?><?= $chest->isActive ? '' : ' (inaktiv)' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label class="form-label" for="journal-filter-item">Item</label>
                    <select id="journal-filter-item" name="filter_item_id" class="form-control">
                        <option value="">Alle Items</option>
                        <?php foreach ($items as $item): ?>
                            <option
                                value="<?= $view->e($item->id) ?>"
                                <?= $filters['filter_item_id'] === $item->id ? 'selected' : '' ?>
                            >
                                <?= $view->e($item->name) ?><?= $item->isActive ? '' : ' (inaktiv)' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group filter-bar__actions">
                    <div class="row-actions">
                        <button type="submit" class="btn btn--primary btn--sm">Filtern</button>
                        <?php if ($hasJournalFilter): ?>
                            <a
                                class="btn btn--secondary btn--sm"
                                href="<?= $view->e($view->url('/bookings') . '?mode=' . rawurlencode($activeMode)) ?>"
                            >
                                Zurücksetzen
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </form>

        <?php if ($entries === []): ?>
            <div class="empty-state">
                <p>
                    <?= $view->e($hasJournalFilter
                        ? 'Keine Buchungen für die aktuelle Filterung gefunden.'
                        : 'Es wurden noch keine Lagerbewegungen verbucht.') ?>
                </p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table data-table--compact">
                    <thead>
                        <tr>
                            <th scope="col">Datum</th>
                            <th scope="col">Beleg</th>
                            <th scope="col">Art</th>
                            <th scope="col">Lagerplatz</th>
                            <th scope="col">Item</th>
                            <th scope="col" class="text-right">Delta</th>
                            <th scope="col">Details / Buchungstext</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($entries as $entry): ?>
                            <?php $invDetail = $entry->inventoryDetail(); ?>
                            <tr>
                                <td class="text-nowrap text-muted"><?= $view->e($entry->formattedBookedAt()) ?></td>
                                <td class="text-nowrap">
                                    <code class="code-inline">#<?= $view->e($entry->bookingId) ?></code>
                                </td>
                                <td class="text-nowrap">
                                    <span class="badge <?= $view->e($entry->bookingType->badgeClass()) ?>">
                                        <?= $view->e($entry->bookingType->label()) ?>
                                    </span>
                                </td>
                                <td>
                                    <a href="<?= $view->e($view->url('/chests/' . $entry->chestId)) ?>">
                                        <?= $view->e($entry->chestName) ?>
                                    </a>
                                </td>
                                <td>
                                    <a href="<?= $view->e($view->url('/items/' . $entry->itemId)) ?>">
                                        <?= $view->e($entry->itemName) ?>
                                    </a>
                                </td>
                                <td class="text-right text-nowrap <?= $view->e($entry->deltaCssClass()) ?>">
                                    <strong><?= $view->e($entry->formattedDelta()) ?></strong>
                                </td>
                                <td>
                                    <?php if ($invDetail !== null): ?>
                                        <span class="text-muted"><?= $view->e($invDetail) ?></span>
                                        <?php if ($entry->referenceNote !== null): ?>
                                            <span> · <?= $view->e($entry->referenceNote) ?></span>
                                        <?php endif; ?>
                                    <?php elseif ($entry->referenceNote !== null): ?>
                                        <?= $view->e($entry->referenceNote) ?>
                                    <?php else: ?>
                                        <span class="text-muted">–</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($pagination['totalPages'] > 1): ?>
                <nav class="pagination" aria-label="Journal-Seiten">
                    <?php if ($pagination['currentPage'] > 1): ?>
                        <a
                            class="btn btn--secondary btn--sm"
                            href="<?= $view->e($buildBookingsUrl(['page' => $pagination['currentPage'] - 1])) ?>"
                        >
                            ← Neuere
                        </a>
                    <?php endif; ?>
                    <span class="pagination__info">
                        Seite <?= $view->e($pagination['currentPage']) ?> von <?= $view->e($pagination['totalPages']) ?>
                    </span>
                    <?php if ($pagination['currentPage'] < $pagination['totalPages']): ?>
                        <a
                            class="btn btn--secondary btn--sm"
                            href="<?= $view->e($buildBookingsUrl(['page' => $pagination['currentPage'] + 1])) ?>"
                        >
                            Ältere →
                        </a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>