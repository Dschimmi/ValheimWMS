<?php

declare(strict_types=1);

namespace ValheimWms\Controller;

use ValheimWms\Core\Session;
use ValheimWms\Core\View;
use ValheimWms\Model\Item;
use ValheimWms\Model\ItemCategory;
use ValheimWms\Model\StorageType\StandardStorageType;
use ValheimWms\Model\StorageType\StorageTypeRegistry;
use ValheimWms\Repository\BookingRepository;
use ValheimWms\Repository\ItemRepository;
use ValheimWms\Service\SmartSearchService;

/**
 * Controller für den Item-Katalog (`/items`).
 */
final class ItemController
{
    private const LEDGER_PAGE_SIZE = 20;

    public function __construct(
        private readonly ItemRepository $itemRepository,
        private readonly BookingRepository $bookingRepository,
        private readonly SmartSearchService $smartSearch,
        private readonly Session $session,
        private readonly View $view
    ) {
    }

    /**
     * Zeigt den kompakten Item-Katalog mit intelligenter Suche, Kategorie-Filter & Fundorten.
     *
     * GET /items
     */
    public function index(): void
    {
        $query = trim((string) ($_GET['q'] ?? ''));
        $categoryRaw = isset($_GET['category']) && is_string($_GET['category'])
            ? trim($_GET['category'])
            : '';
        $categoryFilter = $categoryRaw !== '' ? ItemCategory::tryFromInput($categoryRaw) : null;
        $showInactive = ((string) ($_GET['inactive'] ?? '0')) === '1';
        $stockStatus = match (strtolower(trim((string) ($_GET['stock_status'] ?? 'all')))) {
            'low'  => 'low',
            'full' => 'full',
            default => 'all',
        };

        $items = $this->itemRepository->findAll($showInactive, $categoryFilter, true);

        $lowStockTotal = 0;
        $fullStockTotal = 0;
        $statusFiltered = [];

        foreach ($items as $item) {
            $isLow = $item->isActive && $item->isBelowMinStock();
            $isFull = $item->isActive && $item->isAtOrAboveMaxStock();

            if ($isLow) {
                $lowStockTotal++;
            }
            if ($isFull) {
                $fullStockTotal++;
            }

            if ($stockStatus === 'low' && !$isLow) {
                continue;
            }
            if ($stockStatus === 'full' && !$isFull) {
                continue;
            }

            $statusFiltered[] = $item;
        }

        $rankedItems = $this->smartSearch->rank(
            $statusFiltered,
            $query,
            static fn (Item $item): string => $item->name,
            static fn (Item $item): array => $item->searchableSecondaryTexts()
        );

        $this->view->renderResponse('items/index', [
            'pageTitle'       => 'Items',
            'flash'           => $this->session->consumeFlash(),
            'csrfToken'       => $this->session->getCsrfToken(),
            'items'           => $rankedItems,
            'lowStockTotal'   => $lowStockTotal,
            'fullStockTotal'  => $fullStockTotal,
            'categoryOptions' => ItemCategory::options(),
            'filters'         => [
                'q'            => $query,
                'category'     => $categoryFilter?->value ?? '',
                'stock_status' => $stockStatus,
                'inactive'     => $showInactive,
            ],
        ]);
    }

    /**
     * Zeigt das Item-Konto: Bestandsverteilung über alle Lagerplätze und paginierter Kontoauszug.
     *
     * GET /items/{id}
     *
     * @param array<string, string> $params
     */
    public function show(array $params): void
    {
        $id = $this->parsePositiveId($params['id'] ?? '');
        $item = $id !== null ? $this->itemRepository->findById($id, false) : null;

        if ($item === null) {
            $this->session->setFlash('error', 'Das angeforderte Item wurde nicht gefunden.');
            $this->redirect('/items');
            return;
        }

        $stockLocations = $this->itemRepository->findStockLocationsByItemId($item->id);

        $totalEntries = $this->bookingRepository->countJournal(null, null, $item->id);
        $totalPages = max(1, (int) ceil($totalEntries / self::LEDGER_PAGE_SIZE));
        $requestedPage = $this->parsePositiveId((string) ($_GET['page'] ?? '')) ?? 1;
        $currentPage = min($requestedPage, $totalPages);
        $offset = ($currentPage - 1) * self::LEDGER_PAGE_SIZE;

        $ledgerEntries = $this->bookingRepository->findJournal(
            limit: self::LEDGER_PAGE_SIZE,
            offset: $offset,
            type: null,
            chestId: null,
            itemId: $item->id
        );

        $this->view->renderResponse('items/show', [
            'pageTitle'      => 'Item-Konto: ' . $item->name,
            'flash'          => $this->session->consumeFlash(),
            'csrfToken'      => $this->session->getCsrfToken(),
            'item'           => $item,
            'stockLocations' => $stockLocations,
            'ledgerEntries'  => $ledgerEntries,
            'pagination'     => [
                'currentPage'  => $currentPage,
                'totalPages'   => $totalPages,
                'totalEntries' => $totalEntries,
                'pageSize'     => self::LEDGER_PAGE_SIZE,
            ],
        ]);
    }

    /**
     * Zeigt das Formular zum Anlegen eines neuen Items.
     *
     * GET /items/create
     */
    public function create(): void
    {
        $this->renderForm(
            isEdit: false,
            item: null,
            formData: [
                'name'           => '',
                'category'       => ItemCategory::ROHSTOFF->value,
                'stack_size'     => '',
                'min_stock'      => '',
                'max_stock'      => '',
                'storage_limits' => $this->buildDefaultStorageLimitsFormData(),
                'notes'          => '',
            ],
            errors: [],
            statusCode: 200
        );
    }

    /**
     * Validiert und speichert ein neues Item.
     *
     * POST /items/create
     */
    public function store(): void
    {
        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        if (!$this->session->validateCsrfToken($token)) {
            $this->session->setFlash('error', 'Ungültiges Sicherheitstoken (CSRF). Bitte Formular erneut absenden.');
            $this->redirect('/items/create');
            return;
        }

        $validation = $this->validateFormInput($_POST, null);
        if ($validation['errors'] !== [] || $validation['validated'] === null) {
            $this->renderForm(
                isEdit: false,
                item: null,
                formData: $validation['formData'],
                errors: $validation['errors'],
                statusCode: 422
            );
            return;
        }

        $data = $validation['validated'];
        $this->itemRepository->create(
            name: $data['name'],
            category: $data['category'],
            stackSize: $data['stackSize'],
            notes: $data['notes'],
            minStock: $data['minStock'],
            maxStock: $data['maxStock'],
            storageLimits: $data['storageLimits']
        );

        $this->session->setFlash(
            'success',
            sprintf(
                'Item "%s" (%s, Stackgröße %d) wurde angelegt.',
                $data['name'],
                $data['category']->label(),
                $data['stackSize']
            )
        );
        $this->redirect('/items');
    }

    /**
     * Zeigt das Bearbeitungsformular für ein bestehendes Item.
     *
     * GET /items/{id}/edit
     *
     * @param array<string, string> $params
     */
    public function edit(array $params): void
    {
        $id = $this->parsePositiveId($params['id'] ?? '');
        $item = $id !== null ? $this->itemRepository->findById($id, false) : null;

        if ($item === null) {
            $this->session->setFlash('error', 'Das angeforderte Item wurde nicht gefunden.');
            $this->redirect('/items');
            return;
        }

        $this->renderForm(
            isEdit: true,
            item: $item,
            formData: [
                'name'           => $item->name,
                'category'       => $item->category->value,
                'stack_size'     => (string) $item->stackSize,
                'min_stock'      => $item->minStock !== null ? (string) $item->minStock : '',
                'max_stock'      => $item->maxStock !== null ? (string) $item->maxStock : '',
                'storage_limits' => $this->buildStorageLimitsFormDataFromItem($item),
                'notes'          => $item->notes ?? '',
            ],
            errors: [],
            statusCode: 200
        );
    }

    /**
     * Validiert und speichert Änderungen an einem bestehenden Item.
     *
     * POST /items/{id}/edit
     *
     * @param array<string, string> $params
     */
    public function update(array $params): void
    {
        $id = $this->parsePositiveId($params['id'] ?? '');
        $item = $id !== null ? $this->itemRepository->findById($id, false) : null;

        if ($item === null) {
            $this->session->setFlash('error', 'Das angeforderte Item wurde nicht gefunden.');
            $this->redirect('/items');
            return;
        }

        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        if (!$this->session->validateCsrfToken($token)) {
            $this->session->setFlash('error', 'Ungültiges Sicherheitstoken (CSRF). Bitte Formular erneut absenden.');
            $this->redirect('/items/' . $item->id . '/edit');
            return;
        }

        $validation = $this->validateFormInput($_POST, $item->id);
        if ($validation['errors'] !== [] || $validation['validated'] === null) {
            $this->renderForm(
                isEdit: true,
                item: $item,
                formData: $validation['formData'],
                errors: $validation['errors'],
                statusCode: 422
            );
            return;
        }

        $data = $validation['validated'];
        $this->itemRepository->update(
            id: $item->id,
            name: $data['name'],
            category: $data['category'],
            stackSize: $data['stackSize'],
            notes: $data['notes'],
            minStock: $data['minStock'],
            maxStock: $data['maxStock'],
            updateStockLimits: true,
            storageLimits: $data['storageLimits']
        );

        $this->session->setFlash(
            'success',
            sprintf('Item "%s" wurde aktualisiert.', $data['name'])
        );
        $this->redirect('/items');
    }

    /**
     * Aktiviert oder deaktiviert ein Item (Soft-Toggle ohne Hard-Delete).
     *
     * POST /items/{id}/toggle
     *
     * @param array<string, string> $params
     */
    public function toggleActive(array $params): void
    {
        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        if (!$this->session->validateCsrfToken($token)) {
            $this->session->setFlash('error', 'Ungültiges Sicherheitstoken (CSRF).');
            $this->redirect('/items');
            return;
        }

        $id = $this->parsePositiveId($params['id'] ?? '');
        $item = $id !== null ? $this->itemRepository->findById($id, false) : null;

        if ($item === null) {
            $this->session->setFlash('error', 'Das angeforderte Item wurde nicht gefunden.');
            $this->redirect('/items');
            return;
        }

        $targetState = !$item->isActive;
        if (!$targetState && $this->itemRepository->hasPositiveStock($item->id)) {
            $this->session->setFlash(
                'error',
                sprintf(
                    'Item "%s" hat noch %s Stück Lagerbestand und kann erst deaktiviert werden, wenn der Bestand 0 ist.',
                    $item->name,
                    number_format($item->totalQty, 0, ',', '.')
                )
            );
            $this->redirect('/items');
            return;
        }

        $this->itemRepository->setActive($item->id, $targetState);
        $this->session->setFlash(
            'success',
            sprintf(
                'Item "%s" wurde %s.',
                $item->name,
                $targetState ? 'reaktiviert' : 'deaktiviert'
            )
        );
        $this->redirect('/items');
    }

    /**
     * Legt ein fehlendes Item inline per JSON-Request an (ohne Verlassen der aktuellen Maske).
     *
     * POST /api/items/quick-create
     */
    public function quickCreate(): void
    {
        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        if (!$this->session->validateCsrfToken($token)) {
            $this->sendJson([
                'ok'      => false,
                'message' => 'Ungültiges Sicherheitstoken (CSRF). Bitte Seite neu laden.',
                'errors'  => [],
            ], 403);
            return;
        }

        $validation = $this->validateFormInput($_POST, null);
        if ($validation['errors'] !== [] || $validation['validated'] === null) {
            $this->sendJson([
                'ok'      => false,
                'message' => 'Bitte prüfe die markierten Eingaben.',
                'errors'  => $validation['errors'],
            ], 422);
            return;
        }

        $data = $validation['validated'];
        $newId = $this->itemRepository->create(
            name: $data['name'],
            category: $data['category'],
            stackSize: $data['stackSize'],
            notes: $data['notes'],
            minStock: $data['minStock'],
            maxStock: $data['maxStock']
        );

        $this->sendJson([
            'ok'   => true,
            'item' => [
                'id'        => $newId,
                'type'      => 'item',
                'typeLabel' => 'Item',
                'label'     => $data['name'],
                'sublabel'  => $data['category']->label() . ' · Nicht auf Lager',
                'meta'      => '0 Stk.',
                'url'       => $this->view->url('/items/' . $newId),
            ],
        ], 201);
    }

    /**
     * Sendet eine UTF-8-JSON-Antwort für Inline-API-Endpunkte.
     *
     * @param array<string, mixed> $payload
     */
    private function sendJson(array $payload, int $statusCode = 200): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, max-age=0');
        echo json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Validiert die POST-Eingaben gemeinsam für Anlegen, Bearbeiten und Inline-Quick-Create.
     *
     * @param array<string, mixed> $post
     * @return array{
     *     formData: array{
     *         name: string,
     *         category: string,
     *         stack_size: string,
     *         min_stock: string,
     *         max_stock: string,
     *         storage_limits: array<int, array{min_stock: string, max_stock: string}>,
     *         notes: string
     *     },
     *     errors: array<string, string>,
     *     validated: array{
     *         name: string,
     *         category: ItemCategory,
     *         stackSize: int,
     *         minStock: ?int,
     *         maxStock: ?int,
     *         storageLimits: array<int, array{minStock: ?int, maxStock: ?int}>,
     *         notes: ?string
     *     }|null
     * }
     */
    private function validateFormInput(array $post, ?int $excludeId): array
    {
        $storageLimitsForm = $this->buildDefaultStorageLimitsFormData();
        $hasMatrixLimits = isset($post['storage_limits']) && is_array($post['storage_limits']);

        if ($hasMatrixLimits) {
            foreach (StorageTypeRegistry::limitConfigurableTypes() as $storageType) {
                $typeId = $storageType->id();
                $rawPair = $post['storage_limits'][$typeId] ?? [];
                if (is_array($rawPair)) {
                    $storageLimitsForm[$typeId] = [
                        'min_stock' => trim((string) ($rawPair['min_stock'] ?? '')),
                        'max_stock' => trim((string) ($rawPair['max_stock'] ?? '')),
                    ];
                }
            }
        } else {
            // Kompatibel zu Inline-Quick-Create (flache Felder min_stock / max_stock)
            $storageLimitsForm[StandardStorageType::ID] = [
                'min_stock' => trim((string) ($post['min_stock'] ?? '')),
                'max_stock' => trim((string) ($post['max_stock'] ?? '')),
            ];
        }

        $formData = [
            'name'           => trim((string) ($post['name'] ?? '')),
            'category'       => trim((string) ($post['category'] ?? ItemCategory::ROHSTOFF->value)),
            'stack_size'     => trim((string) ($post['stack_size'] ?? '')),
            'min_stock'      => $storageLimitsForm[StandardStorageType::ID]['min_stock'] ?? '',
            'max_stock'      => $storageLimitsForm[StandardStorageType::ID]['max_stock'] ?? '',
            'storage_limits' => $storageLimitsForm,
            'notes'          => trim((string) ($post['notes'] ?? '')),
        ];

        $errors = [];

        if ($formData['name'] === '') {
            $errors['name'] = 'Bitte gib einen Item-Namen an (z. B. "Grauzwergen-Augen" oder "Holz").';
        } elseif (mb_strlen($formData['name'], 'UTF-8') > 120) {
            $errors['name'] = 'Der Item-Name darf maximal 120 Zeichen lang sein.';
        } elseif ($this->itemRepository->nameExists($formData['name'], $excludeId)) {
            $errors['name'] = sprintf('Ein Item mit dem Namen "%s" existiert bereits.', $formData['name']);
        }

        $category = ItemCategory::tryFromInput($formData['category']);
        if ($category === null) {
            $errors['category'] = 'Bitte wähle eine gültige Kategorie aus.';
        }

        $stackSize = null;
        if ($formData['stack_size'] === '') {
            if ($category !== null) {
                $stackSize = $category->defaultStackSize();
            }
        } elseif (!ctype_digit($formData['stack_size'])) {
            $errors['stack_size'] = 'Die Stackgröße muss eine ganze Zahl sein (oder leer für Kategorie-Standard).';
        } else {
            $parsedStack = (int) $formData['stack_size'];
            if ($parsedStack < 1 || $parsedStack > 65535) {
                $errors['stack_size'] = 'Die Stackgröße muss zwischen 1 und 65.535 liegen.';
            } else {
                $stackSize = $parsedStack;
            }
        }

        /** @var array<int, array{minStock: ?int, maxStock: ?int}> $validatedLimits */
        $validatedLimits = [];

        foreach (StorageTypeRegistry::limitConfigurableTypes() as $storageType) {
            $typeId = $storageType->id();
            $rawMin = $storageLimitsForm[$typeId]['min_stock'] ?? '';
            $rawMax = $storageLimitsForm[$typeId]['max_stock'] ?? '';

            $minErrKey = $hasMatrixLimits ? 'min_stock_' . $typeId : 'min_stock';
            $maxErrKey = $hasMatrixLimits ? 'max_stock_' . $typeId : 'max_stock';

            $minVal = null;
            if ($rawMin !== '') {
                if (!ctype_digit($rawMin)) {
                    $errors[$minErrKey] = 'Der Mindestbestand muss eine ganze Zahl ab 0 sein (oder leer).';
                } else {
                    $parsedMin = (int) $rawMin;
                    if ($parsedMin > 1_000_000_000) {
                        $errors[$minErrKey] = 'Der Mindestbestand darf maximal 1.000.000.000 betragen.';
                    } else {
                        $minVal = $parsedMin;
                    }
                }
            }

            $maxVal = null;
            if ($rawMax !== '') {
                if (!ctype_digit($rawMax)) {
                    $errors[$maxErrKey] = 'Der Maximalbestand muss eine ganze Zahl ab 0 sein (oder leer).';
                } else {
                    $parsedMax = (int) $rawMax;
                    if ($parsedMax > 1_000_000_000) {
                        $errors[$maxErrKey] = 'Der Maximalbestand darf maximal 1.000.000.000 betragen.';
                    } else {
                        $maxVal = $parsedMax;
                    }
                }
            }

            if ($minVal !== null && $maxVal !== null && $maxVal < $minVal) {
                $errors[$maxErrKey] = 'Der Maximalbestand darf nicht kleiner als der Mindestbestand sein.';
            }

            $validatedLimits[$typeId] = [
                'minStock' => $minVal,
                'maxStock' => $maxVal,
            ];
        }

        $minStock = $validatedLimits[StandardStorageType::ID]['minStock'] ?? null;
        $maxStock = $validatedLimits[StandardStorageType::ID]['maxStock'] ?? null;

        if ($formData['notes'] !== '' && mb_strlen($formData['notes'], 'UTF-8') > 255) {
            $errors['notes'] = 'Die Notiz darf maximal 255 Zeichen lang sein.';
        }

        if ($errors !== [] || $category === null || $stackSize === null) {
            return [
                'formData'  => $formData,
                'errors'    => $errors,
                'validated' => null,
            ];
        }

        return [
            'formData'  => $formData,
            'errors'    => [],
            'validated' => [
                'name'          => $formData['name'],
                'category'      => $category,
                'stackSize'     => $stackSize,
                'minStock'      => $minStock,
                'maxStock'      => $maxStock,
                'storageLimits' => $validatedLimits,
                'notes'         => $formData['notes'] !== '' ? $formData['notes'] : null,
            ],
        ];
    }

    /**
     * @return array<int, array{min_stock: string, max_stock: string}>
     */
    private function buildDefaultStorageLimitsFormData(): array
    {
        $map = [];
        foreach (StorageTypeRegistry::limitConfigurableTypes() as $storageType) {
            $map[$storageType->id()] = [
                'min_stock' => '',
                'max_stock' => '',
            ];
        }

        return $map;
    }

    /**
     * @return array<int, array{min_stock: string, max_stock: string}>
     */
    private function buildStorageLimitsFormDataFromItem(Item $item): array
    {
        $map = [];
        foreach (StorageTypeRegistry::limitConfigurableTypes() as $storageType) {
            $typeId = $storageType->id();
            $pair = $item->limitForStorageType($typeId);
            $map[$typeId] = [
                'min_stock' => $pair['minStock'] !== null ? (string) $pair['minStock'] : '',
                'max_stock' => $pair['maxStock'] !== null ? (string) $pair['maxStock'] : '',
            ];
        }

        return $map;
    }

    /**
     * Rendert das gemeinsame Item-Formular für Anlegen und Bearbeiten.
     *
     * @param array{
     *     name: string,
     *     category: string,
     *     stack_size: string,
     *     min_stock: string,
     *     max_stock: string,
     *     storage_limits: array<int, array{min_stock: string, max_stock: string}>,
     *     notes: string
     * } $formData
     * @param array<string, string> $errors
     */
    private function renderForm(
        bool $isEdit,
        ?Item $item,
        array $formData,
        array $errors,
        int $statusCode
    ): void {
        $this->view->renderResponse('items/form', [
            'pageTitle'         => $isEdit ? 'Item bearbeiten' : 'Neues Item',
            'flash'             => $this->session->consumeFlash(),
            'csrfToken'         => $this->session->getCsrfToken(),
            'isEdit'            => $isEdit,
            'item'              => $item,
            'formData'          => $formData,
            'errors'            => $errors,
            'categoryOptions'   => ItemCategory::options(),
            'limitStorageTypes' => StorageTypeRegistry::limitConfigurableTypes(),
        ], $statusCode);
    }

    private function parsePositiveId(string $raw): ?int
    {
        if ($raw === '' || !ctype_digit($raw)) {
            return null;
        }

        $id = (int) $raw;

        return $id > 0 ? $id : null;
    }

    private function redirect(string $path): void
    {
        http_response_code(303);
        header('Location: ' . $this->view->url($path));
    }
}