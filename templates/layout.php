<?php

declare(strict_types=1);

/**
 * Basis-HTML5-Layout für Valheim WMS.
 *
 * @var \ValheimWms\Core\View $view
 * @var string $content
 * @var string|null $pageTitle
 * @var array{type: string, message: string}|null $flash
 */

$appName = $view->getAppName();
$appVersion = $view->getAppVersion();
$fullTitle = (isset($pageTitle) && $pageTitle !== '')
    ? $pageTitle . ' – ' . $appName
    : $appName;

/** @var list<array{label: string, path: string, enabled: bool, milestone: string}> $navItems */
$navItems = [
    ['label' => 'Dashboard', 'path' => '/',          'enabled' => true,  'milestone' => 'v0.1.0'],
    ['label' => 'Kisten',    'path' => '/chests',    'enabled' => false, 'milestone' => 'v0.2.0'],
    ['label' => 'Items',     'path' => '/items',     'enabled' => false, 'milestone' => 'v0.2.0'],
    ['label' => 'Buchungen', 'path' => '/bookings',  'enabled' => false, 'milestone' => 'v0.3.0'],
    ['label' => 'Inventur',  'path' => '/inventory', 'enabled' => false, 'milestone' => 'v0.3.0'],
    ['label' => 'Rezepte',   'path' => '/recipes',   'enabled' => false, 'milestone' => 'v0.4.0'],
];
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $view->e($fullTitle) ?></title>
    <link rel="stylesheet" href="<?= $view->e($view->asset('css/style.css')) ?>">
</head>
<body>
    <a class="skip-link" href="#main-content">Zum Hauptinhalt springen</a>

    <header class="site-header">
        <div class="container header-inner">
            <a class="brand" href="<?= $view->e($view->url('/')) ?>">
                <span class="brand-title"><?= $view->e($appName) ?></span>
                <span class="brand-version">v<?= $view->e($appVersion) ?></span>
            </a>

            <nav class="main-nav" aria-label="Hauptnavigation">
                <ul class="nav-list">
                    <?php foreach ($navItems as $item): ?>
                        <li class="nav-item">
                            <?php if ($item['enabled']): ?>
                                <?php $active = $view->isActive($item['path']); ?>
                                <a
                                    class="nav-link<?= $active ? ' is-active' : '' ?>"
                                    href="<?= $view->e($view->url($item['path'])) ?>"
                                    <?= $active ? 'aria-current="page"' : '' ?>
                                >
                                    <?= $view->e($item['label']) ?>
                                </a>
                            <?php else: ?>
                                <span
                                    class="nav-link is-disabled"
                                    aria-disabled="true"
                                    title="Geplant ab <?= $view->e($item['milestone']) ?>"
                                >
                                    <?= $view->e($item['label']) ?>
                                </span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </nav>
        </div>
    </header>

    <main id="main-content" class="site-main" tabindex="-1">
        <div class="container">
            <?php if (isset($flash) && is_array($flash) && isset($flash['message'])): ?>
                <?php
                $flashType = match ($flash['type'] ?? 'info') {
                    'success' => 'success',
                    'warning' => 'warning',
                    'error'   => 'error',
                    default   => 'info',
                };
                ?>
                <div class="alert alert--<?= $view->e($flashType) ?>" role="status">
                    <?= $view->e((string) $flash['message']) ?>
                </div>
            <?php endif; ?>

            <?= $content ?>
        </div>
    </main>

    <footer class="site-footer">
        <div class="container footer-inner">
            <span><?= $view->e($appName) ?> v<?= $view->e($appVersion) ?></span>
            <span>Lokale Lagerverwaltung &amp; Kontoführung</span>
        </div>
    </footer>
</body>
</html>