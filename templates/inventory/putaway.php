<?php

declare(strict_types=1);

/**
 * Einstiegsübersicht für Einlagerungen (/putaway, v0.7.3.2).
 *
 * @var \ValheimWms\Core\View $view
 * @var list<\ValheimWms\Model\Chest> $inboundChests
 * @var list<\ValheimWms\Model\Chest> $otherStockedChests
 */

$formatDateTime = static function (?string $raw): string {
    if ($raw === null || $raw === '') {
        return '–';
    }

    $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw);

    return $parsed instanceof \DateTimeImmutable ? $parsed->format('d.m.Y H:i') : $raw;
};

$inboundCount = count($inboundChests);
$otherCount = count($otherStockedChests);
?>

<section class="page-header" aria-labelledby="putaway-overview-heading">
    <div class="page-header-text">
        <h1 id="putaway-overview-heading">Einlagerungen</h1>
        <p class="page-subtitle">
            Offene Wareneingänge und befüllte Lagerplätze gezielt ins Ziel-Lager einsortieren
        </p>
    </div>
    <div class="row-actions">
        <a class="btn btn--primary btn--sm" href="<?= $view->e($view->url('/inventory/rapid')) ?>">
            Schnell-Inventur starten
        </a>
        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/bookings')) ?>">
            Buchungsjournal
        </a>
    </div>
</section>

<section class="section" aria-labelledby="putaway-inbound-heading">
    <div class="card">
        <div class="card-header">
            <div>
                <h2 id="putaway-inbound-heading" class="card-title">Offene Wareneingänge</h2>
                <p class="form-help">
                    Lagerplätze vom Typ <strong>Wareneingang</strong> mit aktuellem Bestand – hier kannst du
                    unterbrochene Einlagerungen jederzeit fortsetzen.
                </p>
            </div>
            <span class="badge <?= $inboundCount > 0 ? 'badge--info' : 'badge--success' ?>">
                <?= $view->e($inboundCount > 0 ? $inboundCount . ' offen' : 'Alle leer') ?>
            </span>
        </div>

        <?php if ($inboundChests === []): ?>
            <div class="empty-state">
                <p>Alle Wareneingangskisten sind aktuell leer.</p>
                <a class="btn btn--primary btn--sm" href="<?= $view->e($view->url('/inventory/rapid')) ?>">
                    Neue Schnell-Inventur starten
                </a>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table data-table--compact">
                    <thead>
                        <tr>
                            <th scope="col">Wareneingang</th>
                            <th scope="col">Standort</th>
                            <th scope="col">Kistentyp</th>
                            <th scope="col" class="text-right">Positionen</th>
                            <th scope="col" class="text-right">Bestand</th>
                            <th scope="col">Letzte Inventur</th>
                            <th scope="col" class="text-right">Aktionen</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($inboundChests as $chest): ?>
                            <tr>
                                <td>
                                    <div class="table-cell-title">
                                        <a href="<?= $view->e($view->url('/chests/' . $chest->id)) ?>">
                                            <strong><?= $view->e($chest->name) ?></strong>
                                        </a>
                                        <?php if ($chest->code !== null): ?>
                                            <code class="code-inline"><?= $view->e($chest->code) ?></code>
                                        <?php endif; ?>
                                        <span class="badge <?= $view->e($chest->storageType->badgeClass()) ?>">
                                            <?= $view->e($chest->storageType->label()) ?>
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <?= $chest->location !== null
                                        ? $view->e($chest->location)
                                        : '<span class="text-muted">–</span>' ?>
                                </td>
                                <td class="text-nowrap"><?= $view->e($chest->typeSummary()) ?></td>
                                <td class="text-right text-nowrap">
                                    <?= $view->e(number_format($chest->itemPositions, 0, ',', '.')) ?>
                                </td>
                                <td class="text-right text-nowrap">
                                    <strong><?= $view->e(number_format($chest->totalUnits, 0, ',', '.')) ?></strong>
                                    <span class="text-muted">Stk.</span>
                                </td>
                                <td class="text-nowrap text-muted">
                                    <?= $view->e($formatDateTime($chest->lastInventoryAt)) ?>
                                </td>
                                <td class="text-right text-nowrap">
                                    <div class="row-actions row-actions--end">
                                        <a
                                            class="btn btn--primary btn--sm"
                                            href="<?= $view->e($view->url('/inventory/rapid') . '?scope=chest&chest_id=' . $chest->id . '&done=1') ?>"
                                        >
                                            Einlagern öffnen →
                                        </a>
                                        <a
                                            class="btn btn--secondary btn--sm"
                                            href="<?= $view->e($view->url('/inventory/rapid') . '?scope=chest&chest_id=' . $chest->id) ?>"
                                        >
                                            Neu zählen
                                        </a>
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

<section class="section" aria-labelledby="putaway-other-heading">
    <div class="card">
        <div class="card-header">
            <div>
                <h2 id="putaway-other-heading" class="card-title">Weitere befüllte Lagerplätze</h2>
                <p class="form-help">
                    Falls du Material aus einer bestehenden Standard-, Vernichter- oder Sperrlager-Kiste
                    umsortieren möchtest.
                </p>
            </div>
            <span class="badge badge--neutral">
                <?= $view->e(number_format($otherCount, 0, ',', '.')) ?> Kiste(n)
            </span>
        </div>

        <?php if ($otherStockedChests === []): ?>
            <div class="empty-state">
                <p>Keine weiteren befüllten Lagerplätze vorhanden.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table data-table--compact">
                    <thead>
                        <tr>
                            <th scope="col">Lagerplatz</th>
                            <th scope="col">Standort</th>
                            <th scope="col">Kistentyp</th>
                            <th scope="col" class="text-right">Positionen</th>
                            <th scope="col" class="text-right">Bestand</th>
                            <th scope="col">Letzte Inventur</th>
                            <th scope="col" class="text-right">Aktion</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($otherStockedChests as $chest): ?>
                            <tr>
                                <td>
                                    <div class="table-cell-title">
                                        <a href="<?= $view->e($view->url('/chests/' . $chest->id)) ?>">
                                            <strong><?= $view->e($chest->name) ?></strong>
                                        </a>
                                        <?php if ($chest->code !== null): ?>
                                            <code class="code-inline"><?= $view->e($chest->code) ?></code>
                                        <?php endif; ?>
                                        <?php if (!$chest->storageType->isStandard()): ?>
                                            <span class="badge <?= $view->e($chest->storageType->badgeClass()) ?>">
                                                <?= $view->e($chest->storageType->label()) ?>
                                            </span>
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
                                    <?= $view->e(number_format($chest->itemPositions, 0, ',', '.')) ?>
                                </td>
                                <td class="text-right text-nowrap">
                                    <strong><?= $view->e(number_format($chest->totalUnits, 0, ',', '.')) ?></strong>
                                    <span class="text-muted">Stk.</span>
                                </td>
                                <td class="text-nowrap text-muted">
                                    <?= $view->e($formatDateTime($chest->lastInventoryAt)) ?>
                                </td>
                                <td class="text-right text-nowrap">
                                    <a
                                        class="btn btn--secondary btn--sm"
                                        href="<?= $view->e($view->url('/inventory/rapid') . '?scope=chest&chest_id=' . $chest->id . '&done=1') ?>"
                                    >
                                        Einlagern öffnen →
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