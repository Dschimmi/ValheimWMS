<?php

declare(strict_types=1);

/**
 * Detailansicht: Item-Konto (/items/{id}).
 *
 * @var \ValheimWms\Core\View $view
 * @var \ValheimWms\Model\Item $item
 * @var list<array{
 *     chestId: int,
 *     chestName: string,
 *     chestCode: ?string,
 *     chestLocation: ?string,
 *     chestIsActive: bool,
 *     stockQty: int,
 *     lastInventoryAt: ?string,
 *     lastMovementAt: string
 * }> $stockLocations
 * @var list<\ValheimWms\Model\BookingJournalEntry> $ledgerEntries
 * @var array{
 *     currentPage: int,
 *     totalPages: int,
 *     totalEntries: int,
 *     pageSize: int
 * } $pagination
 */

$formatDateTime = static function (?string $raw): string {
    if ($raw === null || $raw === '') {
        return '–';
    }

    $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw);

    return $parsed instanceof \DateTimeImmutable ? $parsed->format('d.m.Y H:i') : $raw;
};
?>

<section class="page-header" aria-labelledby="item-show-heading">
    <div class="page-header-text">
        <div class="page-title-row">
            <h1 id="item-show-heading"><?= $view->e($item->name) ?></h1>
            <span class="badge badge--neutral"><?= $view->e($item->category->label()) ?></span>
            <?php if ($item->isActive): ?>
                <span class="badge badge--success">Aktiv</span>
            <?php else: ?>
                <span class="badge badge--neutral">Inaktiv</span>
            <?php endif; ?>
        </div>
        <p class="page-subtitle">
            Stackgröße: <?= $view->e(number_format($item->stackSize, 0, ',', '.')) ?> Stk. pro Slot
        </p>
        <?php if ($item->notes !== null): ?>
            <p class="page-subtitle text-muted"><?= $view->e($item->notes) ?></p>
        <?php endif; ?>
    </div>

    <div class="row-actions">
        <?php if ($item->isActive): ?>
            <a
                class="btn btn--primary btn--sm"
                href="<?= $view->e($view->url('/bookings') . '?mode=receipt&item_id=' . $item->id) ?>"
            >
                + Zugang buchen
            </a>
            <a
                class="btn btn--secondary btn--sm"
                href="<?= $view->e($view->url('/bookings') . '?mode=issue&item_id=' . $item->id) ?>"
            >
                − Abgang
            </a>
            <a
                class="btn btn--secondary btn--sm"
                href="<?= $view->e($view->url('/bookings') . '?mode=transfer&item_id=' . $item->id) ?>"
            >
                ⇄ Umbuchen
            </a>
        <?php endif; ?>
        <a
            class="btn btn--secondary btn--sm"
            href="<?= $view->e($view->url('/items/' . $item->id . '/edit')) ?>"
        >
            Bearbeiten
        </a>
        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/items')) ?>">
            Alle Items
        </a>
    </div>
</section>

<section class="section" aria-label="Bestandskennzahlen dieses Items">
    <div class="kpi-grid">
        <article class="kpi-card">
            <span class="kpi-label">Gesamtbestand</span>
            <strong class="kpi-value"><?= $view->e(number_format($item->totalQty, 0, ',', '.')) ?></strong>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Belegte Lagerplätze</span>
            <strong class="kpi-value"><?= $view->e(number_format($item->chestCount, 0, ',', '.')) ?></strong>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Benötigte Slots</span>
            <strong class="kpi-value"><?= $view->e(number_format($item->calculateRequiredSlots(), 0, ',', '.')) ?></strong>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Stackgröße</span>
            <strong class="kpi-value"><?= $view->e(number_format($item->stackSize, 0, ',', '.')) ?></strong>
        </article>
    </div>
</section>

<section class="section" aria-labelledby="item-locations-heading">
    <div class="card">
        <div class="card-header">
            <h2 id="item-locations-heading" class="card-title">Bestandsverteilung (Fundorte)</h2>
            <span class="badge badge--neutral">
                <?= $view->e(count($stockLocations)) ?> Lagerplatz / Lagerplätze
            </span>
        </div>

        <?php if ($stockLocations === []): ?>
            <div class="empty-state">
                <p>Dieses Item ist aktuell in keinem Lagerplatz vorrätig.</p>
                <?php if ($item->isActive): ?>
                    <a
                        class="btn btn--primary btn--sm"
                        href="<?= $view->e($view->url('/bookings') . '?mode=receipt&item_id=' . $item->id) ?>"
                    >
                        + Zugang einbuchen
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
                            <th scope="col" class="text-right">Bestand</th>
                            <th scope="col" class="text-right">Slots</th>
                            <th scope="col">Letzte Inventur</th>
                            <?php if ($item->isActive): ?>
                                <th scope="col" class="text-right">Schnellaktionen</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($stockLocations as $loc): ?>
                            <tr class="<?= $loc['chestIsActive'] ? '' : 'is-inactive' ?>">
                                <td>
                                    <div class="table-cell-title">
                                        <a href="<?= $view->e($view->url('/chests/' . $loc['chestId'])) ?>">
                                            <strong><?= $view->e($loc['chestName']) ?></strong>
                                        </a>
                                        <?php if ($loc['chestCode'] !== null): ?>
                                            <code class="code-inline"><?= $view->e($loc['chestCode']) ?></code>
                                        <?php endif; ?>
                                        <?php if (!$loc['chestIsActive']): ?>
                                            <span class="badge badge--neutral">Inaktiv</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <?php if ($loc['chestLocation'] !== null): ?>
                                        <?= $view->e($loc['chestLocation']) ?>
                                    <?php else: ?>
                                        <span class="text-muted">–</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right text-nowrap">
                                    <strong><?= $view->e(number_format($loc['stockQty'], 0, ',', '.')) ?></strong>
                                    <span class="text-muted">Stk.</span>
                                </td>
                                <td class="text-right text-nowrap">
                                    <?= $view->e($item->calculateRequiredSlots($loc['stockQty'])) ?>
                                </td>
                                <td class="text-nowrap text-muted">
                                    <?= $view->e($formatDateTime($loc['lastInventoryAt'])) ?>
                                </td>
                                <?php if ($item->isActive): ?>
                                    <td class="text-right text-nowrap">
                                        <?php if ($loc['chestIsActive']): ?>
                                            <div class="row-actions row-actions--end">
                                                <a
                                                    class="btn btn--secondary btn--sm"
                                                    href="<?= $view->e($view->url('/inventory') . '?chest_id=' . $loc['chestId']) ?>"
                                                >
                                                    Inventur
                                                </a>
                                                <a
                                                    class="btn btn--secondary btn--sm"
                                                    href="<?= $view->e($view->url('/bookings') . '?mode=receipt&chest_id=' . $loc['chestId'] . '&item_id=' . $item->id) ?>"
                                                >
                                                    + Zugang
                                                </a>
                                                <a
                                                    class="btn btn--secondary btn--sm"
                                                    href="<?= $view->e($view->url('/bookings') . '?mode=issue&chest_id=' . $loc['chestId'] . '&item_id=' . $item->id) ?>"
                                                >
                                                    − Abgang
                                                </a>
                                                <a
                                                    class="btn btn--secondary btn--sm"
                                                    href="<?= $view->e($view->url('/bookings') . '?mode=transfer&from_chest_id=' . $loc['chestId'] . '&item_id=' . $item->id) ?>"
                                                >
                                                    ⇄ Umbuchen
                                                </a>
                                            </div>
                                        <?php else: ?>
                                            <span class="text-muted">Lagerplatz inaktiv</span>
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="section" aria-labelledby="item-ledger-heading">
    <div class="card">
        <div class="card-header">
            <h2 id="item-ledger-heading" class="card-title">Kontoauszug (Alle Lagerplätze)</h2>
            <span class="badge badge--neutral">
                <?= $view->e(number_format($pagination['totalEntries'], 0, ',', '.')) ?> Bewegung(en)
            </span>
        </div>

        <?php if ($ledgerEntries === []): ?>
            <div class="empty-state">
                <p>Für dieses Item liegen noch keine Buchungsbewegungen vor.</p>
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
                            <th scope="col" class="text-right">Delta</th>
                            <th scope="col">Details / Buchungstext</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ledgerEntries as $entry): ?>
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
                <nav class="pagination" aria-label="Kontoauszug-Seiten">
                    <?php if ($pagination['currentPage'] > 1): ?>
                        <a
                            class="btn btn--secondary btn--sm"
                            href="<?= $view->e($view->url('/items/' . $item->id) . '?page=' . ($pagination['currentPage'] - 1)) ?>"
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
                            href="<?= $view->e($view->url('/items/' . $item->id) . '?page=' . ($pagination['currentPage'] + 1)) ?>"
                        >
                            Ältere →
                        </a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>