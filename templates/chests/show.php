<?php

declare(strict_types=1);

/**
 * Detailansicht: Kisten-Konto (/chests/{id}).
 *
 * @var \ValheimWms\Core\View $view
 * @var \ValheimWms\Model\Chest $chest
 * @var list<array{
 *     itemId: int,
 *     itemName: string,
 *     categoryLabel: string,
 *     stackSize: int,
 *     stockQty: int,
 *     usedSlots: int,
 *     lastInventoryAt: ?string,
 *     lastMovementAt: string
 * }> $stockItems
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

$subtitleParts = [$chest->typeSummary()];
if ($chest->location !== null) {
    $subtitleParts[] = 'Standort: ' . $chest->location;
}
$subtitle = implode(' · ', $subtitleParts);
?>

<section class="page-header" aria-labelledby="chest-show-heading">
    <div class="page-header-text">
        <div class="page-title-row">
            <h1 id="chest-show-heading"><?= $view->e($chest->name) ?></h1>
            <?php if ($chest->code !== null): ?>
                <code class="code-inline"><?= $view->e($chest->code) ?></code>
            <?php endif; ?>
            <?php if ($chest->isActive): ?>
                <span class="badge badge--success">Aktiv</span>
            <?php else: ?>
                <span class="badge badge--neutral">Inaktiv</span>
            <?php endif; ?>
        </div>
        <p class="page-subtitle"><?= $view->e($subtitle) ?></p>
        <?php if ($chest->notes !== null): ?>
            <p class="page-subtitle text-muted"><?= $view->e($chest->notes) ?></p>
        <?php endif; ?>
    </div>

    <div class="row-actions">
        <?php if ($chest->isActive): ?>
            <a
                class="btn btn--primary btn--sm"
                href="<?= $view->e($view->url('/inventory') . '?chest_id=' . $chest->id) ?>"
            >
                Inventur starten
            </a>
            <a
                class="btn btn--secondary btn--sm"
                href="<?= $view->e($view->url('/bookings') . '?mode=receipt&chest_id=' . $chest->id) ?>"
            >
                + Zugang
            </a>
            <a
                class="btn btn--secondary btn--sm"
                href="<?= $view->e($view->url('/bookings') . '?mode=issue&chest_id=' . $chest->id) ?>"
            >
                − Abgang
            </a>
            <a
                class="btn btn--secondary btn--sm"
                href="<?= $view->e($view->url('/bookings') . '?mode=transfer&from_chest_id=' . $chest->id) ?>"
            >
                ⇄ Umbuchen
            </a>
        <?php endif; ?>
        <a
            class="btn btn--secondary btn--sm"
            href="<?= $view->e($view->url('/chests/' . $chest->id . '/edit')) ?>"
        >
            Bearbeiten
        </a>
        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/chests')) ?>">
            Alle Lagerplätze
        </a>
    </div>
</section>

<section class="section" aria-label="Kennzahlen dieses Lagerplatzes">
    <div class="kpi-grid">
        <article class="kpi-card">
            <span class="kpi-label">Verschiedene Items</span>
            <strong class="kpi-value"><?= $view->e(number_format($chest->itemPositions, 0, ',', '.')) ?></strong>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Gesamtstückzahl</span>
            <strong class="kpi-value"><?= $view->e(number_format($chest->totalUnits, 0, ',', '.')) ?></strong>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Belegte Slots</span>
            <strong class="kpi-value">
                <?= $view->e($chest->usedSlots) ?> / <?= $view->e($chest->slotCapacity) ?>
            </strong>
            <?php if ($chest->isOverCapacity()): ?>
                <span class="badge badge--warning">Kapazität überschritten</span>
            <?php endif; ?>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Letzte Inventur</span>
            <strong class="kpi-value kpi-value--sm">
                <?= $view->e($chest->lastInventoryAt !== null ? $formatDateTime($chest->lastInventoryAt) : 'Noch nie') ?>
            </strong>
        </article>
    </div>
</section>

<section class="section" aria-labelledby="chest-content-heading">
    <div class="card">
        <div class="card-header">
            <h2 id="chest-content-heading" class="card-title">Aktueller Kisteninhalt</h2>
            <span class="badge badge--neutral">
                <?= $view->e(count($stockItems)) ?> Position(en)
            </span>
        </div>

        <?php if ($stockItems === []): ?>
            <div class="empty-state">
                <p>Dieser Lagerplatz ist aktuell leer.</p>
                <?php if ($chest->isActive): ?>
                    <div class="row-actions">
                        <a
                            class="btn btn--primary btn--sm"
                            href="<?= $view->e($view->url('/inventory') . '?chest_id=' . $chest->id) ?>"
                        >
                            Per Inventur befüllen
                        </a>
                        <a
                            class="btn btn--secondary btn--sm"
                            href="<?= $view->e($view->url('/bookings') . '?mode=receipt&chest_id=' . $chest->id) ?>"
                        >
                            + Zugang buchen
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table data-table--compact">
                    <thead>
                        <tr>
                            <th scope="col">Item</th>
                            <th scope="col">Kategorie</th>
                            <th scope="col" class="text-right">Bestand</th>
                            <th scope="col" class="text-right">Slots</th>
                            <th scope="col">Letzte Inventur</th>
                            <?php if ($chest->isActive): ?>
                                <th scope="col" class="text-right">Schnellaktionen</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($stockItems as $row): ?>
                            <tr>
                                <td>
                                    <a href="<?= $view->e($view->url('/items/' . $row['itemId'])) ?>">
                                        <strong><?= $view->e($row['itemName']) ?></strong>
                                    </a>
                                </td>
                                <td class="text-nowrap">
                                    <span class="badge badge--neutral">
                                        <?= $view->e($row['categoryLabel']) ?>
                                    </span>
                                </td>
                                <td class="text-right text-nowrap">
                                    <strong><?= $view->e(number_format($row['stockQty'], 0, ',', '.')) ?></strong>
                                    <span class="text-muted">Stk.</span>
                                </td>
                                <td class="text-right text-nowrap">
                                    <?= $view->e($row['usedSlots']) ?>
                                    <span class="text-muted">(à <?= $view->e($row['stackSize']) ?>)</span>
                                </td>
                                <td class="text-nowrap text-muted">
                                    <?= $view->e($formatDateTime($row['lastInventoryAt'])) ?>
                                </td>
                                <?php if ($chest->isActive): ?>
                                    <td class="text-right text-nowrap">
                                        <div class="row-actions row-actions--end">
                                            <a
                                                class="btn btn--secondary btn--sm"
                                                href="<?= $view->e($view->url('/bookings') . '?mode=receipt&chest_id=' . $chest->id . '&item_id=' . $row['itemId']) ?>"
                                            >
                                                + Zugang
                                            </a>
                                            <a
                                                class="btn btn--secondary btn--sm"
                                                href="<?= $view->e($view->url('/bookings') . '?mode=issue&chest_id=' . $chest->id . '&item_id=' . $row['itemId']) ?>"
                                            >
                                                − Abgang
                                            </a>
                                            <a
                                                class="btn btn--secondary btn--sm"
                                                href="<?= $view->e($view->url('/bookings') . '?mode=transfer&from_chest_id=' . $chest->id . '&item_id=' . $row['itemId']) ?>"
                                            >
                                                ⇄ Umbuchen
                                            </a>
                                        </div>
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

<section class="section" aria-labelledby="chest-ledger-heading">
    <div class="card">
        <div class="card-header">
            <h2 id="chest-ledger-heading" class="card-title">Kontoauszug (Buchungshistorie)</h2>
            <span class="badge badge--neutral">
                <?= $view->e(number_format($pagination['totalEntries'], 0, ',', '.')) ?> Bewegung(en)
            </span>
        </div>

        <?php if ($ledgerEntries === []): ?>
            <div class="empty-state">
                <p>Für diesen Lagerplatz liegen noch keine Buchungsbewegungen vor.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table data-table--compact">
                    <thead>
                        <tr>
                            <th scope="col">Datum</th>
                            <th scope="col">Beleg</th>
                            <th scope="col">Art</th>
                            <th scope="col">Item</th>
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
                <nav class="pagination" aria-label="Kontoauszug-Seiten">
                    <?php if ($pagination['currentPage'] > 1): ?>
                        <a
                            class="btn btn--secondary btn--sm"
                            href="<?= $view->e($view->url('/chests/' . $chest->id) . '?page=' . ($pagination['currentPage'] - 1)) ?>"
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
                            href="<?= $view->e($view->url('/chests/' . $chest->id) . '?page=' . ($pagination['currentPage'] + 1)) ?>"
                        >
                            Ältere →
                        </a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>