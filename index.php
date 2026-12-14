<?php

declare(strict_types=1);

/**
 * Front-Controller für Valheim WMS.
 *
 * Initialisiert Konfiguration, Security-/CSP-Header, Autoloading, Core-Dienste
 * und verteilt eingehende HTTP-Anfragen über den Router.
 */

use ValheimWms\Controller\BookingController;
use ValheimWms\Controller\ChestController;
use ValheimWms\Controller\DashboardController;
use ValheimWms\Controller\ImportController;
use ValheimWms\Controller\InventoryController;
use ValheimWms\Controller\ItemController;
use ValheimWms\Controller\RecipeController;
use ValheimWms\Controller\SearchController;
use ValheimWms\Core\Autoloader;
use ValheimWms\Core\Database;
use ValheimWms\Core\HttpClient;
use ValheimWms\Core\Router;
use ValheimWms\Core\Session;
use ValheimWms\Core\View;
use ValheimWms\Repository\BookingRepository;
use ValheimWms\Repository\ChestRepository;
use ValheimWms\Repository\ItemRepository;
use ValheimWms\Repository\RecipeRepository;
use ValheimWms\Service\CraftingService;
use ValheimWms\Service\ExternalDataParser;
use ValheimWms\Service\InventoryService;
use ValheimWms\Service\MasterDataImportService;
use ValheimWms\Service\PutawaySuggestionService;
use ValheimWms\Service\RecipeCraftabilityService;
use ValheimWms\Service\SmartSearchService;

// 1. Konfiguration & Laufzeit-Einstellungen laden
/** @var array{
 *     app: array{name: string, version: string, timezone: string, debug: bool, base_url: ?string},
 *     db: array{host: string, port: int, database: string, username: string, password: string, charset: string}
 * } $config
 */
$config = require __DIR__ . '/config/config.php';

$debug = (bool) $config['app']['debug'];
date_default_timezone_set((string) $config['app']['timezone']);
error_reporting(E_ALL);
ini_set('display_errors', $debug ? '1' : '0');

// 2. Strikte Security- und Content-Security-Policy-Header setzen
header(
    "Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; "
    . "img-src 'self' data:; font-src 'self'; object-src 'none'; base-uri 'self'; "
    . "form-action 'self'; frame-ancestors 'none'"
);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

// 3. PSR-4-Autoloader initialisieren
require_once __DIR__ . '/src/Core/Autoloader.php';

(new Autoloader())
    ->addNamespace('ValheimWms', __DIR__ . '/src')
    ->register();

// 4. Core-Komponenten instanziieren
$baseUrl = View::detectBaseUrl($config['app']['base_url']);

$view = new View(
    __DIR__ . '/templates',
    $baseUrl,
    (string) $config['app']['name'],
    (string) $config['app']['version']
);

$db = new Database($config['db']);
$router = new Router($baseUrl);
$session = new Session($baseUrl);

// 5. Fehler-Handler für 404 & 405 registrieren
$router->setNotFoundHandler(static function (string $path) use ($view): void {
    $errorHtml = '<article class="card error-box" role="alert">'
        . '<div class="card-header">'
        . '<h1 class="card-title">Seite nicht gefunden</h1>'
        . '<span class="badge badge--warning">HTTP 404</span>'
        . '</div>'
        . '<p>Die angeforderte Route <code class="code-inline">' . $view->e($path) . '</code> existiert nicht.</p>'
        . '<div class="form-actions">'
        . '<a class="btn btn--primary" href="' . $view->e($view->url('/')) . '">Zurück zum Dashboard</a>'
        . '</div>'
        . '</article>';

    $view->renderResponse('layout', [
        'pageTitle' => '404 – Nicht gefunden',
        'content'   => $errorHtml,
    ], 404, null);
});

$router->setMethodNotAllowedHandler(static function (string $path, array $allowedMethods) use ($view): void {
    $allowedList = implode(', ', $allowedMethods);
    $errorHtml = '<article class="card error-box" role="alert">'
        . '<div class="card-header">'
        . '<h1 class="card-title">Methode nicht erlaubt</h1>'
        . '<span class="badge badge--warning">HTTP 405</span>'
        . '</div>'
        . '<p>Die Route <code class="code-inline">' . $view->e($path) . '</code> akzeptiert nur: '
        . '<code class="code-inline">' . $view->e($allowedList) . '</code>.</p>'
        . '<div class="form-actions">'
        . '<a class="btn btn--primary" href="' . $view->e($view->url('/')) . '">Zurück zum Dashboard</a>'
        . '</div>'
        . '</article>';

    $view->renderResponse('layout', [
        'pageTitle' => '405 – Methode nicht erlaubt',
        'content'   => $errorHtml,
    ], 405, null);
});

// 6. Services, Repositories, Controller & Routen registrieren
$smartSearch = new SmartSearchService();
$chestRepository = new ChestRepository($db);
$itemRepository = new ItemRepository($db);
$bookingRepository = new BookingRepository($db);
$recipeRepository = new RecipeRepository($db);
$inventoryService = new InventoryService($db, $bookingRepository, $chestRepository, $itemRepository);
$craftingService = new CraftingService($recipeRepository, $inventoryService);
$craftabilityService = new RecipeCraftabilityService();

$dashboardController = new DashboardController($db, $view, $debug);
$searchController = new SearchController(
    $chestRepository,
    $itemRepository,
    $recipeRepository,
    $craftabilityService,
    $smartSearch,
    $view
);
$chestController = new ChestController($chestRepository, $bookingRepository, $smartSearch, $session, $view);
$itemController = new ItemController($itemRepository, $bookingRepository, $smartSearch, $session, $view);
$recipeController = new RecipeController(
    $recipeRepository,
    $itemRepository,
    $craftingService,
    $craftabilityService,
    $smartSearch,
    $session,
    $view
);
$bookingController = new BookingController(
    $inventoryService,
    $bookingRepository,
    $chestRepository,
    $itemRepository,
    $smartSearch,
    $session,
    $view
);
$putawayService = new PutawaySuggestionService($db, $chestRepository);
$inventoryController = new InventoryController(
    $inventoryService,
    $putawayService,
    $chestRepository,
    $itemRepository,
    $smartSearch,
    $session,
    $view
);

$httpClient = new HttpClient();
$externalDataParser = new ExternalDataParser();
$importService = new MasterDataImportService(
    $httpClient,
    $externalDataParser,
    $itemRepository,
    $recipeRepository,
    __DIR__ . '/logs/import_cache.json'
);
$importController = new ImportController($importService, $session, $view);

// Dashboard
$router->get('/', static function () use ($dashboardController): void {
    $dashboardController->index();
});

// Intelligente Live-Suche & Bestandsabfrage (JSON-API)
$router->get('/api/search/global', static function () use ($searchController): void {
    $searchController->global();
});
$router->get('/api/search/chests', static function () use ($searchController): void {
    $searchController->chests();
});
$router->get('/api/search/items', static function () use ($searchController): void {
    $searchController->items();
});
$router->get('/api/search/recipes', static function () use ($searchController): void {
    $searchController->recipes();
});
$router->get('/api/stock', static function () use ($bookingController): void {
    $bookingController->stockLookup();
});
$router->post('/api/items/quick-create', static function () use ($itemController): void {
    $itemController->quickCreate();
});
$router->post('/api/chests/quick-create', static function () use ($chestController): void {
    $chestController->quickCreate();
});

// Lagerplätze / Kisten (statische Routen vor {id} registrieren!)
$router->get('/chests', static function () use ($chestController): void {
    $chestController->index();
});
$router->get('/chests/create', static function () use ($chestController): void {
    $chestController->create();
});
$router->post('/chests/create', static function () use ($chestController): void {
    $chestController->store();
});
$router->get('/chests/matrix', static function () use ($chestController): void {
    $chestController->createMatrix();
});
$router->post('/chests/matrix', static function () use ($chestController): void {
    $chestController->storeMatrix();
});
$router->get('/chests/{id}', static function (array $params) use ($chestController): void {
    $chestController->show($params);
});
$router->get('/chests/{id}/edit', static function (array $params) use ($chestController): void {
    $chestController->edit($params);
});
$router->post('/chests/{id}/edit', static function (array $params) use ($chestController): void {
    $chestController->update($params);
});
$router->post('/chests/{id}/toggle', static function (array $params) use ($chestController): void {
    $chestController->toggleActive($params);
});

// Items / Artikelstamm (statische Routen vor {id} registrieren!)
$router->get('/items', static function () use ($itemController): void {
    $itemController->index();
});
$router->get('/items/create', static function () use ($itemController): void {
    $itemController->create();
});
$router->post('/items/create', static function () use ($itemController): void {
    $itemController->store();
});
$router->get('/items/{id}', static function (array $params) use ($itemController): void {
    $itemController->show($params);
});
$router->get('/items/{id}/edit', static function (array $params) use ($itemController): void {
    $itemController->edit($params);
});
$router->post('/items/{id}/edit', static function (array $params) use ($itemController): void {
    $itemController->update($params);
});
$router->post('/items/{id}/toggle', static function (array $params) use ($itemController): void {
    $itemController->toggleActive($params);
});

// Buchungszentrale (Zugang, Abgang, Umbuchung & Journal)
$router->get('/bookings', static function () use ($bookingController): void {
    $bookingController->index();
});
$router->post('/bookings/receipt', static function () use ($bookingController): void {
    $bookingController->storeReceipt();
});
$router->post('/bookings/issue', static function () use ($bookingController): void {
    $bookingController->storeIssue();
});
$router->post('/bookings/transfer', static function () use ($bookingController): void {
    $bookingController->storeTransfer();
});

// Kisten-Inventur & Schnell-Inventur (v0.7.3)
$router->get('/inventory', static function () use ($inventoryController): void {
    $inventoryController->index();
});
$router->post('/inventory/book', static function () use ($inventoryController): void {
    $inventoryController->book();
});
$router->get('/inventory/rapid', static function () use ($inventoryController): void {
    $inventoryController->rapid();
});
$router->post('/inventory/rapid', static function () use ($inventoryController): void {
    $inventoryController->bookRapid();
});
$router->post('/inventory/rapid/transfer', static function () use ($inventoryController): void {
    $inventoryController->quickTransfer();
});
$router->post('/inventory/rapid/correct', static function () use ($inventoryController): void {
    $inventoryController->correctRapidItem();
});
$router->get('/putaway', static function () use ($inventoryController): void {
    $inventoryController->putaway();
});

// Rezepte & Crafting-Abgleich (statische Routen vor {id} registrieren!)
$router->get('/recipes', static function () use ($recipeController): void {
    $recipeController->index();
});
$router->get('/recipes/create', static function () use ($recipeController): void {
    $recipeController->create();
});
$router->post('/recipes/create', static function () use ($recipeController): void {
    $recipeController->store();
});
$router->get('/recipes/{id}', static function (array $params) use ($recipeController): void {
    $recipeController->show($params);
});
$router->post('/recipes/{id}/consume', static function (array $params) use ($recipeController): void {
    $recipeController->consume($params);
});
$router->get('/recipes/{id}/edit', static function (array $params) use ($recipeController): void {
    $recipeController->edit($params);
});
$router->post('/recipes/{id}/edit', static function (array $params) use ($recipeController): void {
    $recipeController->update($params);
});
$router->post('/recipes/{id}/toggle', static function (array $params) use ($recipeController): void {
    $recipeController->toggleActive($params);
});

// Stammdaten-Importer (ADR-0005)
$router->get('/import', static function () use ($importController): void {
    $importController->index();
});
$router->post('/import/fetch', static function () use ($importController): void {
    $importController->fetch();
});
$router->post('/import/apply', static function () use ($importController): void {
    $importController->apply();
});

// 7. Anfrage ausführen
try {
    $router->dispatch(
        (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
        (string) ($_SERVER['REQUEST_URI'] ?? '/'),
        static function (string $resolvedPath) use ($view): void {
            $view->setCurrentRoute($resolvedPath);
        }
    );
} catch (Throwable $e) {
    $detailBlock = '';
    if ($debug) {
        $detailBlock = '<p class="text-muted">'
            . '<code class="code-inline">' . $view->e($e::class) . '</code>: '
            . $view->e($e->getMessage()) . ' ('
            . $view->e($e->getFile()) . ':' . $view->e($e->getLine()) . ')</p>';
    }

    try {
        $errorHtml = '<article class="card error-box" role="alert">'
            . '<div class="card-header">'
            . '<h1 class="card-title">Interner Serverfehler</h1>'
            . '<span class="badge badge--error">HTTP 500</span>'
            . '</div>'
            . '<p>Bei der Verarbeitung der Anfrage ist ein unerwarteter Fehler aufgetreten.</p>'
            . $detailBlock
            . '<div class="form-actions">'
            . '<a class="btn btn--primary" href="' . $view->e($view->url('/')) . '">Zurück zum Dashboard</a>'
            . '</div>'
            . '</article>';

        $view->renderResponse('layout', [
            'pageTitle' => '500 – Serverfehler',
            'content'   => $errorHtml,
        ], 500, null);
    } catch (Throwable) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo $debug
            ? '500 Internal Server Error: ' . $e->getMessage()
            : '500 Internal Server Error';
    }
}