<?php

declare(strict_types=1);

/**
 * Dashboard-Startseite für Valheim WMS (v0.1.0).
 *
 * @var \ValheimWms\Core\View $view
 * @var array{
 *     connected: bool,
 *     databaseName: string,
 *     serverVersion: ?string,
 *     error: ?string,
 *     schemaComplete: bool,
 *     schemaObjects: list<array{
 *         name: string,
 *         expectedType: string,
 *         actualType: ?string,
 *         ok: bool
 *     }>,
 *     stats: array{
 *         chests: int,
 *         items: int,
 *         bookings: int,
 *         recipes: int,
 *         stations: int,
 *         totalUnits: int
 *     }
 * } $dbStatus
 * @var array{
 *     phpVersion: string,
 *     baseUrl: string,
 *     scriptName: string,
 *     requestUri: string,
 *     serverTime: string
 * } $environment
 */

$systemReady = $dbStatus['connected'] && $dbStatus['schemaComplete'];
$stats = $dbStatus['stats'];
$schemaTotalCount = count($dbStatus['schemaObjects']);
$schemaOkCount = 0;
foreach ($dbStatus['schemaObjects'] as $schemaObj) {
    if ($schemaObj['ok']) {
        $schemaOkCount++;
    }
}

/** @var list<array{label: string, value: int}> $kpiCards */
$kpiCards = [
    ['label' => 'Aktive Kisten',        'value' => $stats['chests']],
    ['label' => 'Aktive Items',         'value' => $stats['items']],
    ['label' => 'Gesamtbestand (Stk.)', 'value' => $stats['totalUnits']],
    ['label' => 'Buchungsbelege',       'value' => $stats['bookings']],
    ['label' => 'Aktive Rezepte',       'value' => $stats['recipes']],
    ['label' => 'Stationen',            'value' => $stats['stations']],
];
?>

<section class="page-header" aria-labelledby="page-heading">
    <div class="page-header-text">
        <h1 id="page-heading">Dashboard</h1>
        <p class="page-subtitle">Lagerübersicht, Kontoführung und Systemstatus</p>
    </div>
    <div>
        <?php if ($systemReady): ?>
            <span class="badge badge--success">System bereit</span>
        <?php elseif ($dbStatus['connected']): ?>
            <span class="badge badge--warning">Schema unvollständig</span>
        <?php else: ?>
            <span class="badge badge--error">Datenbank nicht erreichbar</span>
        <?php endif; ?>
    </div>
</section>

<?php if (!$dbStatus['connected']): ?>
    <div class="alert alert--error" role="alert">
        <strong>Datenbankfehler:</strong>
        <?= $view->e($dbStatus['error'] ?? 'Unbekannter Verbindungsfehler.') ?>
    </div>
<?php elseif (!$dbStatus['schemaComplete']): ?>
    <div class="alert alert--warning" role="alert">
        <strong>Hinweis:</strong>
        Die Datenbankverbindung steht, aber mindestens eine Tabelle oder View aus
        <code class="code-inline">database/schema.sql</code> fehlt.
    </div>
<?php endif; ?>

<section class="section" aria-labelledby="kpi-heading">
    <h2 id="kpi-heading" class="section-title">Lager-Kennzahlen</h2>
    <div class="kpi-grid">
        <?php foreach ($kpiCards as $kpi): ?>
            <article class="kpi-card">
                <span class="kpi-label"><?= $view->e($kpi['label']) ?></span>
                <strong class="kpi-value">
                    <?= $view->e(number_format($kpi['value'], 0, ',', '.')) ?>
                </strong>
            </article>
        <?php endforeach; ?>
    </div>
</section>

<section class="section grid-two-col" aria-label="Systemdiagnose und Datenbankschema">
    <article class="card" aria-labelledby="env-heading">
        <div class="card-header">
            <h2 id="env-heading" class="card-title">Laufzeit &amp; Verbindung</h2>
            <?php if ($dbStatus['connected']): ?>
                <span class="badge badge--success">Verbunden</span>
            <?php else: ?>
                <span class="badge badge--error">Offline</span>
            <?php endif; ?>
        </div>

        <dl class="meta-list">
            <div class="meta-row">
                <dt>Datenbank</dt>
                <dd><code class="code-inline"><?= $view->e($dbStatus['databaseName']) ?></code></dd>
            </div>
            <div class="meta-row">
                <dt>DB-Server</dt>
                <dd><?= $view->e($dbStatus['serverVersion'] ?? '–') ?></dd>
            </div>
            <div class="meta-row">
                <dt>PHP-Version</dt>
                <dd><?= $view->e($environment['phpVersion']) ?></dd>
            </div>
            <div class="meta-row">
                <dt>Erkannte Base-URL</dt>
                <dd><code class="code-inline"><?= $view->e($environment['baseUrl']) ?></code></dd>
            </div>
            <div class="meta-row">
                <dt>SCRIPT_NAME</dt>
                <dd><code class="code-inline"><?= $view->e($environment['scriptName']) ?></code></dd>
            </div>
            <div class="meta-row">
                <dt>REQUEST_URI</dt>
                <dd><code class="code-inline"><?= $view->e($environment['requestUri']) ?></code></dd>
            </div>
            <div class="meta-row">
                <dt>Serverzeit</dt>
                <dd><?= $view->e($environment['serverTime']) ?></dd>
            </div>
        </dl>
    </article>

    <article class="card" aria-labelledby="schema-heading">
        <div class="card-header">
            <h2 id="schema-heading" class="card-title">Datenbank-Schema</h2>
            <?php if ($dbStatus['schemaComplete']): ?>
                <span class="badge badge--success">
                    <?= $view->e($schemaOkCount) ?> / <?= $view->e($schemaTotalCount) ?> OK
                </span>
            <?php elseif ($schemaTotalCount > 0): ?>
                <span class="badge badge--warning">
                    <?= $view->e($schemaOkCount) ?> / <?= $view->e($schemaTotalCount) ?> OK
                </span>
            <?php else: ?>
                <span class="badge badge--warning">Prüfen</span>
            <?php endif; ?>
        </div>

        <?php if ($dbStatus['schemaObjects'] === []): ?>
            <p class="text-muted">Keine Schema-Informationen verfügbar.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th scope="col">Objekt</th>
                            <th scope="col">Typ</th>
                            <th scope="col">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($dbStatus['schemaObjects'] as $obj): ?>
                            <?php
                            $typeLabel = $obj['expectedType'] === 'VIEW' ? 'View' : 'Tabelle';
                            ?>
                            <tr>
                                <td><code class="code-inline"><?= $view->e($obj['name']) ?></code></td>
                                <td><?= $view->e($typeLabel) ?></td>
                                <td>
                                    <?php if ($obj['ok']): ?>
                                        <span class="badge badge--success">OK</span>
                                    <?php elseif ($obj['actualType'] === null): ?>
                                        <span class="badge badge--error">Fehlt</span>
                                    <?php else: ?>
                                        <span class="badge badge--warning">
                                            <?= $view->e($obj['actualType']) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </article>
</section>