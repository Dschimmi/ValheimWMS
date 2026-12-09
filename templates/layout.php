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
    ['label' => 'Kisten',    'path' => '/chests',    'enabled' => true, 'milestone' => 'v0.2.0'],
    ['label' => 'Items',     'path' => '/items',     'enabled' => true, 'milestone' => 'v0.2.0'],
    ['label' => 'Buchungen', 'path' => '/bookings',  'enabled' => true, 'milestone' => 'v0.3.0'],
    ['label' => 'Inventur',  'path' => '/inventory', 'enabled' => true, 'milestone' => 'v0.3.0'],
    ['label' => 'Rezepte',   'path' => '/recipes',   'enabled' => true, 'milestone' => 'v0.4.0'],
    ['label' => 'Import',    'path' => '/import',    'enabled' => true,  'milestone' => 'v0.7.0'],
];
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $view->e($fullTitle) ?></title>
    <link rel="stylesheet" href="<?= $view->e($view->asset('css/style.css')) ?>">
    <script src="<?= $view->e($view->asset('js/smart-search.js')) ?>" defer></script>
    <script src="<?= $view->e($view->asset('js/inventory.js')) ?>" defer></script>
    <script src="<?= $view->e($view->asset('js/recipes.js')) ?>" defer></script>
    <script src="<?= $view->e($view->asset('js/import.js')) ?>" defer></script>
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
            <form
                class="header-search"
                role="search"
                method="get"
                action="<?= $view->e($view->url('/items')) ?>"
                aria-label="Globale Schnellsuche"
            >
                <label class="sr-only" for="global-smart-search">
                    Item, Lagerplatz oder Rezept schnell suchen
                </label>
                <div
                    class="smart-search"
                    data-smart-search
                    data-endpoint="<?= $view->e($view->url('/api/search/global')) ?>"
                    data-mode="navigate"
                    data-show-type="1"
                    data-limit="10"
                >
                    <input
                        id="global-smart-search"
                        name="q"
                        type="search"
                        class="form-control"
                        placeholder="Schnellsuche: Item, Lagerplatz oder Rezept …"
                        autocomplete="off"
                        role="combobox"
                        aria-autocomplete="list"
                        aria-expanded="false"
                        aria-controls="global-smart-search-listbox"
                        data-smart-search-input
                    >
                    <ul
                        id="global-smart-search-listbox"
                        class="smart-search__list"
                        role="listbox"
                        aria-label="Globale Suchvorschläge"
                        hidden
                        data-smart-search-list
                    ></ul>
                </div>
            </form>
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

    <?php if (isset($csrfToken) && is_string($csrfToken) && $csrfToken !== ''): ?>
        <dialog
            id="quick-create-item-dialog"
            class="modal-dialog"
            aria-labelledby="quick-create-item-title"
            data-quick-create-dialog="item"
            data-endpoint="<?= $view->e($view->url('/api/items/quick-create')) ?>"
        >
            <form class="modal-dialog__card" method="post" data-quick-create-form>
                <input type="hidden" name="_csrf_token" value="<?= $view->e($csrfToken) ?>">

                <div class="card-header">
                    <h2 id="quick-create-item-title" class="card-title">Neues Item schnell anlegen</h2>
                    <button
                        type="button"
                        class="btn btn--secondary btn--sm"
                        aria-label="Dialog schließen"
                        data-quick-create-close
                    >
                        ✕
                    </button>
                </div>

                <div class="alert alert--error" role="alert" hidden data-quick-create-error></div>

                <div class="form-group">
                    <label class="form-label" for="qc-item-name">
                        Item-Name <span class="required-mark" aria-hidden="true">*</span>
                    </label>
                    <input
                        id="qc-item-name"
                        name="name"
                        type="text"
                        maxlength="120"
                        required
                        class="form-control"
                        placeholder="z. B. Gefrorene Drüse"
                        data-quick-create-name
                    >
                    <p class="field-error" role="alert" hidden data-quick-create-field-error="name"></p>
                </div>

                <div class="form-grid form-section-gap">
                    <div class="form-group">
                        <label class="form-label" for="qc-item-category">
                            Kategorie <span class="required-mark" aria-hidden="true">*</span>
                        </label>
                        <select
                            id="qc-item-category"
                            name="category"
                            required
                            class="form-control"
                            data-quick-create-category
                        >
                            <?php foreach (\ValheimWms\Model\ItemCategory::options() as $catValue => $catLabel): ?>
                                <option value="<?= $view->e($catValue) ?>">
                                    <?= $view->e($catLabel) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="field-error" role="alert" hidden data-quick-create-field-error="category"></p>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="qc-item-stack">Stackgröße (optional)</label>
                        <input
                            id="qc-item-stack"
                            name="stack_size"
                            type="number"
                            min="1"
                            max="65535"
                            step="1"
                            class="form-control"
                            placeholder="Automatisch (Kategorie)"
                        >
                        <p class="field-error" role="alert" hidden data-quick-create-field-error="stack_size"></p>
                    </div>
                </div>

                <div class="form-group form-section-gap">
                    <label class="form-label" for="qc-item-notes">Notiz (optional)</label>
                    <input
                        id="qc-item-notes"
                        name="notes"
                        type="text"
                        maxlength="255"
                        class="form-control"
                        placeholder="z. B. Drop von Drachen im Gebirge"
                    >
                    <p class="field-error" role="alert" hidden data-quick-create-field-error="notes"></p>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn--primary" data-quick-create-submit>
                        Item anlegen &amp; übernehmen
                    </button>
                    <button type="button" class="btn btn--secondary" data-quick-create-close>
                        Abbrechen
                    </button>
                </div>
            </form>
        </dialog>
    <?php endif; ?>
</body>
</html>