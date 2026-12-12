<?php

declare(strict_types=1);

namespace ValheimWms\Controller;

use ValheimWms\Core\Session;
use ValheimWms\Core\View;
use ValheimWms\Model\Chest;
use ValheimWms\Model\ChestType;
use ValheimWms\Model\ItemCategory;
use ValheimWms\Model\StorageType\AbstractStorageType;
use ValheimWms\Model\StorageType\StandardStorageType;
use ValheimWms\Model\StorageType\StorageTypeRegistry;
use ValheimWms\Repository\BookingRepository;
use ValheimWms\Repository\ChestRepository;
use ValheimWms\Service\SmartSearchService;

/**
 * Controller für die Verwaltung von Lagerplätzen / Kisten (`/chests`).
 */
final class ChestController
{
    public const LOCATION_NONE_TOKEN = '__NONE__';
    private const LEDGER_PAGE_SIZE = 20;

    public function __construct(
        private readonly ChestRepository $chestRepository,
        private readonly BookingRepository $bookingRepository,
        private readonly SmartSearchService $smartSearch,
        private readonly Session $session,
        private readonly View $view
    ) {
    }

    /**
     * Zeigt die kompakte Tabellenübersicht aller Lagerplätze mit intelligenter Suche & Filtern.
     *
     * GET /chests
     */
    public function index(): void
    {
        $query = trim((string) ($_GET['q'] ?? ''));
        $locationFilter = isset($_GET['location']) && is_string($_GET['location'])
            ? trim($_GET['location'])
            : '';
        $showInactive = ((string) ($_GET['inactive'] ?? '0')) === '1';

        $repoLocation = match ($locationFilter) {
            ''                        => null,
            self::LOCATION_NONE_TOKEN => '',
            default                   => $locationFilter,
        };

        $chests = $this->chestRepository->findAll($showInactive, $repoLocation);
        $rankedChests = $this->smartSearch->rank(
            $chests,
            $query,
            static fn (Chest $chest): string => $chest->name,
            static fn (Chest $chest): array => $chest->searchableSecondaryTexts()
        );

        $locations = $this->chestRepository->findDistinctLocations($showInactive);

        $this->view->renderResponse('chests/index', [
            'pageTitle'         => 'Lagerplätze',
            'flash'             => $this->session->consumeFlash(),
            'csrfToken'         => $this->session->getCsrfToken(),
            'chests'            => $rankedChests,
            'locations'         => $locations,
            'locationNoneToken' => self::LOCATION_NONE_TOKEN,
            'filters'           => [
                'q'        => $query,
                'location' => $locationFilter,
                'inactive' => $showInactive,
            ],
        ]);
    }

    /**
     * Zeigt das Kisten-Konto: aktueller Inhalt (aus `v_chest_stock`) und paginierter Kontoauszug.
     *
     * GET /chests/{id}
     *
     * @param array<string, string> $params
     */
    public function show(array $params): void
    {
        $id = $this->parsePositiveId($params['id'] ?? '');
        $chest = $id !== null ? $this->chestRepository->findById($id) : null;

        if ($chest === null) {
            $this->session->setFlash('error', 'Der angeforderte Lagerplatz wurde nicht gefunden.');
            $this->redirect('/chests');
            return;
        }

        $rawStockItems = $this->chestRepository->findStockItemsByChestId($chest->id);
        usort(
            $rawStockItems,
            fn (array $a, array $b): int => $this->smartSearch->compareNatural($a['itemName'], $b['itemName'])
        );

        $stockItems = [];
        foreach ($rawStockItems as $row) {
            $categoryLabel = ItemCategory::tryFrom($row['itemCategory'])?->label() ?? $row['itemCategory'];
            $usedSlots = (int) ceil($row['stockQty'] / max(1, $row['stackSize']));

            $stockItems[] = [
                'itemId'          => $row['itemId'],
                'itemName'        => $row['itemName'],
                'categoryLabel'   => $categoryLabel,
                'stackSize'       => $row['stackSize'],
                'stockQty'        => $row['stockQty'],
                'usedSlots'       => $usedSlots,
                'lastInventoryAt' => $row['lastInventoryAt'],
                'lastMovementAt'  => $row['lastMovementAt'],
            ];
        }

        $totalEntries = $this->bookingRepository->countJournal(null, $chest->id, null);
        $totalPages = max(1, (int) ceil($totalEntries / self::LEDGER_PAGE_SIZE));
        $requestedPage = $this->parsePositiveId((string) ($_GET['page'] ?? '')) ?? 1;
        $currentPage = min($requestedPage, $totalPages);
        $offset = ($currentPage - 1) * self::LEDGER_PAGE_SIZE;

        $ledgerEntries = $this->bookingRepository->findJournal(
            limit: self::LEDGER_PAGE_SIZE,
            offset: $offset,
            type: null,
            chestId: $chest->id,
            itemId: null
        );

        $this->view->renderResponse('chests/show', [
            'pageTitle'     => 'Kisten-Konto: ' . $chest->name,
            'flash'         => $this->session->consumeFlash(),
            'csrfToken'     => $this->session->getCsrfToken(),
            'chest'         => $chest,
            'stockItems'    => $stockItems,
            'ledgerEntries' => $ledgerEntries,
            'pagination'    => [
                'currentPage'  => $currentPage,
                'totalPages'   => $totalPages,
                'totalEntries' => $totalEntries,
                'pageSize'     => self::LEDGER_PAGE_SIZE,
            ],
        ]);
    }

    /**
     * Zeigt das Formular zum Anlegen eines neuen Lagerplatzes.
     *
     * GET /chests/create
     */
    public function create(): void
    {
        $this->renderForm(
            isEdit: false,
            chest: null,
            formData: [
                'name'          => '',
                'code'          => '',
                'location'      => '',
                'storage_type'  => (string) StandardStorageType::ID,
                'chest_type'    => ChestType::HOLZ->value,
                'chest_count'   => '1',
                'slot_capacity' => '',
                'notes'         => '',
            ],
            errors: [],
            statusCode: 200
        );
    }

    /**
     * Validiert und speichert einen neuen Lagerplatz.
     *
     * POST /chests/create
     */
    public function store(): void
    {
        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        if (!$this->session->validateCsrfToken($token)) {
            $this->session->setFlash('error', 'Ungültiges Sicherheitstoken (CSRF). Bitte Formular erneut absenden.');
            $this->redirect('/chests/create');
            return;
        }

        $validation = $this->validateFormInput($_POST, null);
        if ($validation['errors'] !== [] || $validation['validated'] === null) {
            $this->renderForm(
                isEdit: false,
                chest: null,
                formData: $validation['formData'],
                errors: $validation['errors'],
                statusCode: 422
            );
            return;
        }

        $data = $validation['validated'];
        $this->chestRepository->create(
            name: $data['name'],
            code: $data['code'],
            location: $data['location'],
            chestType: $data['chestType'],
            chestCount: $data['chestCount'],
            slotCapacity: $data['slotCapacity'],
            notes: $data['notes'],
            storageType: $data['storageType']
        );

        $this->session->setFlash(
            'success',
            sprintf(
                'Lagerplatz "%s" (%d× %s, %d Slots) wurde angelegt.',
                $data['name'],
                $data['chestCount'],
                $data['chestType']->label(),
                $data['slotCapacity']
            )
        );
        $this->redirect('/chests');
    }

    /**
     * Zeigt das Bearbeitungsformular für einen bestehenden Lagerplatz.
     *
     * GET /chests/{id}/edit
     *
     * @param array<string, string> $params
     */
    public function edit(array $params): void
    {
        $id = $this->parsePositiveId($params['id'] ?? '');
        $chest = $id !== null ? $this->chestRepository->findById($id) : null;

        if ($chest === null) {
            $this->session->setFlash('error', 'Der angeforderte Lagerplatz wurde nicht gefunden.');
            $this->redirect('/chests');
            return;
        }

        $this->renderForm(
            isEdit: true,
            chest: $chest,
            formData: [
                'name'          => $chest->name,
                'code'          => $chest->code ?? '',
                'location'      => $chest->location ?? '',
                'storage_type'  => (string) $chest->storageType->id(),
                'chest_type'    => $chest->chestType->value,
                'chest_count'   => (string) $chest->chestCount,
                'slot_capacity' => (string) $chest->slotCapacity,
                'notes'         => $chest->notes ?? '',
            ],
            errors: [],
            statusCode: 200
        );
    }

    /**
     * Validiert und speichert Änderungen an einem bestehenden Lagerplatz.
     *
     * POST /chests/{id}/edit
     *
     * @param array<string, string> $params
     */
    public function update(array $params): void
    {
        $id = $this->parsePositiveId($params['id'] ?? '');
        $chest = $id !== null ? $this->chestRepository->findById($id) : null;

        if ($chest === null) {
            $this->session->setFlash('error', 'Der angeforderte Lagerplatz wurde nicht gefunden.');
            $this->redirect('/chests');
            return;
        }

        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        if (!$this->session->validateCsrfToken($token)) {
            $this->session->setFlash('error', 'Ungültiges Sicherheitstoken (CSRF). Bitte Formular erneut absenden.');
            $this->redirect('/chests/' . $chest->id . '/edit');
            return;
        }

        $validation = $this->validateFormInput($_POST, $chest->id);
        if ($validation['errors'] !== [] || $validation['validated'] === null) {
            $this->renderForm(
                isEdit: true,
                chest: $chest,
                formData: $validation['formData'],
                errors: $validation['errors'],
                statusCode: 422
            );
            return;
        }

        $data = $validation['validated'];
        $this->chestRepository->update(
            id: $chest->id,
            name: $data['name'],
            code: $data['code'],
            location: $data['location'],
            chestType: $data['chestType'],
            chestCount: $data['chestCount'],
            slotCapacity: $data['slotCapacity'],
            notes: $data['notes'],
            storageType: $data['storageType']
        );

        $this->session->setFlash(
            'success',
            sprintf('Lagerplatz "%s" wurde aktualisiert.', $data['name'])
        );
        $this->redirect('/chests');
    }

    /**
     * Aktiviert oder deaktiviert einen Lagerplatz (Soft-Toggle ohne Hard-Delete).
     *
     * POST /chests/{id}/toggle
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
            $this->redirect('/chests');
            return;
        }

        $id = $this->parsePositiveId($params['id'] ?? '');
        $chest = $id !== null ? $this->chestRepository->findById($id) : null;

        if ($chest === null) {
            $this->session->setFlash('error', 'Der angeforderte Lagerplatz wurde nicht gefunden.');
            $this->redirect('/chests');
            return;
        }

        $targetState = !$chest->isActive;
        if (!$targetState && $this->chestRepository->hasPositiveStock($chest->id)) {
            $this->session->setFlash(
                'error',
                sprintf(
                    'Lagerplatz "%s" enthält noch %s Stück Bestand und kann erst deaktiviert werden, wenn er leer ist.',
                    $chest->name,
                    number_format($chest->totalUnits, 0, ',', '.')
                )
            );
            $this->redirect('/chests');
            return;
        }

        $this->chestRepository->setActive($chest->id, $targetState);
        $this->session->setFlash(
            'success',
            sprintf(
                'Lagerplatz "%s" wurde %s.',
                $chest->name,
                $targetState ? 'reaktiviert' : 'deaktiviert'
            )
        );
        $this->redirect('/chests');
    }

    /**
     * Legt einen vollständigen neuen Lagerplatz inline per JSON-Request an (ADR-0006).
     *
     * POST /api/chests/quick-create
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
        $newId = $this->chestRepository->create(
            name: $data['name'],
            code: $data['code'],
            location: $data['location'],
            chestType: $data['chestType'],
            chestCount: $data['chestCount'],
            slotCapacity: $data['slotCapacity'],
            notes: $data['notes'],
            storageType: $data['storageType']
        );

        $subParts = [];
        if ($data['code'] !== null) {
            $subParts[] = '[' . $data['code'] . ']';
        }
        if ($data['location'] !== null) {
            $subParts[] = $data['location'];
        }
        if (!$data['storageType']->isStandard()) {
            $subParts[] = $data['storageType']->label();
        }
        $typeSummary = $data['chestCount'] > 1
            ? sprintf('%d× %s', $data['chestCount'], $data['chestType']->label())
            : $data['chestType']->label();
        $subParts[] = $typeSummary;
        $subParts[] = sprintf('0/%d Slots', $data['slotCapacity']);

        $this->sendJson([
            'ok'    => true,
            'chest' => [
                'id'                  => $newId,
                'type'                => 'chest',
                'typeLabel'           => 'Lagerplatz',
                'label'               => $data['name'],
                'sublabel'            => implode(' · ', $subParts),
                'meta'                => '0 Stk.',
                'url'                 => $this->view->url('/chests/' . $newId),
                'storageTypeId'       => $data['storageType']->id(),
                'allowsDirectPutaway' => $data['storageType']->allowsDirectPutaway(),
                'slotCapacity'        => $data['slotCapacity'],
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
     *         code: string,
     *         location: string,
     *         storage_type: string,
     *         chest_type: string,
     *         chest_count: string,
     *         slot_capacity: string,
     *         notes: string
     *     },
     *     errors: array<string, string>,
     *     validated: array{
     *         name: string,
     *         code: ?string,
     *         location: ?string,
     *         storageType: AbstractStorageType,
     *         chestType: ChestType,
     *         chestCount: int,
     *         slotCapacity: int,
     *         notes: ?string
     *     }|null
     * }
     */
    private function validateFormInput(array $post, ?int $excludeId): array
    {
        $formData = [
            'name'          => trim((string) ($post['name'] ?? '')),
            'code'          => trim((string) ($post['code'] ?? '')),
            'location'      => trim((string) ($post['location'] ?? '')),
            'storage_type'  => trim((string) ($post['storage_type'] ?? (string) StandardStorageType::ID)),
            'chest_type'    => trim((string) ($post['chest_type'] ?? ChestType::HOLZ->value)),
            'chest_count'   => trim((string) ($post['chest_count'] ?? '1')),
            'slot_capacity' => trim((string) ($post['slot_capacity'] ?? '')),
            'notes'         => trim((string) ($post['notes'] ?? '')),
        ];

        $errors = [];

        if ($formData['name'] === '') {
            $errors['name'] = 'Bitte gib einen Lagerplatznamen an (z. B. "Steine" oder "3-2-2").';
        } elseif (mb_strlen($formData['name'], 'UTF-8') > 100) {
            $errors['name'] = 'Der Lagerplatzname darf maximal 100 Zeichen lang sein.';
        } elseif ($this->chestRepository->nameExists($formData['name'], $excludeId)) {
            $errors['name'] = sprintf('Ein Lagerplatz mit dem Namen "%s" existiert bereits.', $formData['name']);
        }

        if ($formData['code'] !== '') {
            if (mb_strlen($formData['code'], 'UTF-8') > 20) {
                $errors['code'] = 'Das optionale Kurzzeichen darf maximal 20 Zeichen lang sein.';
            } elseif ($this->chestRepository->codeExists($formData['code'], $excludeId)) {
                $errors['code'] = sprintf('Das Kurzzeichen "%s" ist bereits vergeben.', $formData['code']);
            }
        }

        if ($formData['location'] !== '' && mb_strlen($formData['location'], 'UTF-8') > 100) {
            $errors['location'] = 'Der Standort darf maximal 100 Zeichen lang sein.';
        }

        $storageType = StorageTypeRegistry::tryFromInput($formData['storage_type']);
        if ($storageType === null) {
            $errors['storage_type'] = 'Bitte wähle einen gültigen Lagerplatz-Typ aus.';
        }

        $chestType = ChestType::tryFromInput($formData['chest_type']);
        if ($chestType === null) {
            $errors['chest_type'] = 'Bitte wähle einen gültigen Kistentyp aus.';
        }

        $chestCount = null;
        if ($formData['chest_count'] === '' || !ctype_digit($formData['chest_count'])) {
            $errors['chest_count'] = 'Bitte gib eine ganze Zahl ab 1 für die Anzahl der Kisten an.';
        } else {
            $parsedCount = (int) $formData['chest_count'];
            if ($parsedCount < 1 || $parsedCount > 1000) {
                $errors['chest_count'] = 'Die Kistenanzahl muss zwischen 1 und 1.000 liegen.';
            } else {
                $chestCount = $parsedCount;
            }
        }

        $slotCapacity = null;
        if ($formData['slot_capacity'] === '') {
            if ($chestType !== null && $chestCount !== null) {
                $slotCapacity = $chestType->calculateSlots($chestCount);
            }
        } elseif (!ctype_digit($formData['slot_capacity'])) {
            $errors['slot_capacity'] = 'Die Slot-Kapazität muss eine ganze Zahl sein (oder leer für Automatik).';
        } else {
            $parsedSlots = (int) $formData['slot_capacity'];
            if ($parsedSlots < 1 || $parsedSlots > 65535) {
                $errors['slot_capacity'] = 'Die Slot-Kapazität muss zwischen 1 und 65.535 liegen.';
            } else {
                $slotCapacity = $parsedSlots;
            }
        }

        if ($formData['notes'] !== '' && mb_strlen($formData['notes'], 'UTF-8') > 2000) {
            $errors['notes'] = 'Die Notiz darf maximal 2.000 Zeichen lang sein.';
        }

        if (
            $errors !== []
            || $storageType === null
            || $chestType === null
            || $chestCount === null
            || $slotCapacity === null
        ) {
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
                'name'         => $formData['name'],
                'code'         => $formData['code'] !== '' ? $formData['code'] : null,
                'location'     => $formData['location'] !== '' ? $formData['location'] : null,
                'storageType'  => $storageType,
                'chestType'    => $chestType,
                'chestCount'   => $chestCount,
                'slotCapacity' => $slotCapacity,
                'notes'        => $formData['notes'] !== '' ? $formData['notes'] : null,
            ],
        ];
    }

    /**
     * Rendert das gemeinsame Lagerplatz-Formular für Anlegen und Bearbeiten.
     *
     * @param array{
     *     name: string,
     *     code: string,
     *     location: string,
     *     storage_type: string,
     *     chest_type: string,
     *     chest_count: string,
     *     slot_capacity: string,
     *     notes: string
     * } $formData
     * @param array<string, string> $errors
     */
    private function renderForm(
        bool $isEdit,
        ?Chest $chest,
        array $formData,
        array $errors,
        int $statusCode
    ): void {
        $this->view->renderResponse('chests/form', [
            'pageTitle'          => $isEdit ? 'Lagerplatz bearbeiten' : 'Neuer Lagerplatz',
            'flash'              => $this->session->consumeFlash(),
            'csrfToken'          => $this->session->getCsrfToken(),
            'isEdit'             => $isEdit,
            'chest'              => $chest,
            'formData'           => $formData,
            'errors'             => $errors,
            'storageTypeOptions' => StorageTypeRegistry::options(),
            'storageTypeDetails' => StorageTypeRegistry::detailedOptions(),
            'chestTypeOptions'   => ChestType::options(),
            'existingLocations'  => $this->chestRepository->findDistinctLocations(true),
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