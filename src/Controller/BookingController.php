<?php

declare(strict_types=1);

namespace ValheimWms\Controller;

use DomainException;
use ValheimWms\Core\Session;
use ValheimWms\Core\View;
use ValheimWms\Model\BookingType;
use ValheimWms\Model\Chest;
use ValheimWms\Model\Item;
use ValheimWms\Repository\BookingRepository;
use ValheimWms\Repository\ChestRepository;
use ValheimWms\Repository\ItemRepository;
use ValheimWms\Service\InventoryService;
use ValheimWms\Service\SmartSearchService;

/**
 * Controller für die Buchungszentrale (`/bookings`: Zugang, Abgang, Umbuchung & Journal).
 */
final class BookingController
{
    private const PAGE_SIZE = 25;

    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly BookingRepository $bookingRepository,
        private readonly ChestRepository $chestRepository,
        private readonly ItemRepository $itemRepository,
        private readonly SmartSearchService $smartSearch,
        private readonly Session $session,
        private readonly View $view
    ) {
    }

    /**
     * Zeigt die Buchungsformulare (Zugang/Abgang/Umbuchung) sowie das paginierte Journal.
     *
     * GET /bookings
     */
    public function index(): void
    {
        $activeMode = $this->normalizeMode((string) ($_GET['mode'] ?? 'receipt'));

        $prefillChestId = $this->parsePositiveInt($_GET['chest_id'] ?? null);
        $prefillFromChestId = $this->parsePositiveInt($_GET['from_chest_id'] ?? null) ?? $prefillChestId;
        $prefillToChestId = $this->parsePositiveInt($_GET['to_chest_id'] ?? null);
        $prefillItemId = $this->parsePositiveInt($_GET['item_id'] ?? null);

        $chestLabel = '';
        if ($prefillChestId !== null) {
            $chest = $this->chestRepository->findById($prefillChestId);
            if ($chest !== null && $chest->isActive) {
                $chestLabel = $chest->name;
            } else {
                $prefillChestId = null;
            }
        }

        $fromChestLabel = '';
        if ($prefillFromChestId !== null) {
            $fromChest = $this->chestRepository->findById($prefillFromChestId);
            if ($fromChest !== null && $fromChest->isActive) {
                $fromChestLabel = $fromChest->name;
            } else {
                $prefillFromChestId = null;
            }
        }

        $toChestLabel = '';
        if ($prefillToChestId !== null) {
            $toChest = $this->chestRepository->findById($prefillToChestId);
            if ($toChest !== null && $toChest->isActive) {
                $toChestLabel = $toChest->name;
            } else {
                $prefillToChestId = null;
            }
        }

        $itemLabel = '';
        if ($prefillItemId !== null) {
            $item = $this->itemRepository->findById($prefillItemId, false);
            if ($item !== null && $item->isActive) {
                $itemLabel = $item->name;
            } else {
                $prefillItemId = null;
            }
        }

        $formData = [
            'chest_id'         => $prefillChestId !== null ? (string) $prefillChestId : '',
            'chest_label'      => $chestLabel,
            'from_chest_id'    => $prefillFromChestId !== null ? (string) $prefillFromChestId : '',
            'from_chest_label' => $fromChestLabel,
            'to_chest_id'      => $prefillToChestId !== null ? (string) $prefillToChestId : '',
            'to_chest_label'   => $toChestLabel,
            'item_id'          => $prefillItemId !== null ? (string) $prefillItemId : '',
            'item_label'       => $itemLabel,
            'quantity'         => '',
            'reference_note'   => '',
        ];

        $this->renderPage($activeMode, $formData, [], 200);
    }

    /**
     * Verbucht einen expliziten Zugang (+X).
     *
     * POST /bookings/receipt
     */
    public function storeReceipt(): void
    {
        $this->handleSingleChestMovement('receipt');
    }

    /**
     * Verbucht einen expliziten Abgang (-X).
     *
     * POST /bookings/issue
     */
    public function storeIssue(): void
    {
        $this->handleSingleChestMovement('issue');
    }

    /**
     * Verbucht eine atomare Umbuchung (Kiste A -> Kiste B).
     *
     * POST /bookings/transfer
     */
    public function storeTransfer(): void
    {
        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        if (!$this->session->validateCsrfToken($token)) {
            $this->session->setFlash('error', 'Ungültiges Sicherheitstoken (CSRF). Bitte Formular erneut absenden.');
            $this->redirect('/bookings?mode=transfer');
            return;
        }

        $formData = $this->extractFormData($_POST);
        $errors = [];

        $fromChest = $this->resolveActiveChest($formData['from_chest_id'], $formData['from_chest_label']);
        if ($fromChest === null) {
            $errors['from_chest_id'] = 'Bitte wähle einen gültigen aktiven Quell-Lagerplatz aus.';
        } else {
            $formData['from_chest_id'] = (string) $fromChest->id;
            $formData['from_chest_label'] = $fromChest->name;
        }

        $toChest = $this->resolveActiveChest($formData['to_chest_id'], $formData['to_chest_label']);
        if ($toChest === null) {
            $errors['to_chest_id'] = 'Bitte wähle einen gültigen aktiven Ziel-Lagerplatz aus.';
        } else {
            $formData['to_chest_id'] = (string) $toChest->id;
            $formData['to_chest_label'] = $toChest->name;
        }

        if ($fromChest !== null && $toChest !== null && $fromChest->id === $toChest->id) {
            $errors['to_chest_id'] = 'Quell- und Ziellagerplatz dürfen nicht identisch sein.';
        }

        $item = $this->resolveActiveItem($formData['item_id'], $formData['item_label']);
        if ($item === null) {
            $errors['item_id'] = 'Bitte wähle ein gültiges aktives Item aus.';
        } else {
            $formData['item_id'] = (string) $item->id;
            $formData['item_label'] = $item->name;
        }

        $quantity = $this->validateQuantity($formData['quantity'], $errors);
        $this->validateReferenceNote($formData['reference_note'], $errors);

        if ($errors !== [] || $fromChest === null || $toChest === null || $item === null || $quantity === null) {
            $this->renderPage('transfer', $formData, $errors, 422);
            return;
        }

        try {
            $bookingId = $this->inventoryService->bookTransfer(
                fromChestId: $fromChest->id,
                toChestId: $toChest->id,
                itemId: $item->id,
                quantity: $quantity,
                referenceNote: $formData['reference_note'] !== '' ? $formData['reference_note'] : null
            );
        } catch (DomainException $e) {
            $errors['general'] = $e->getMessage();
            $this->renderPage('transfer', $formData, $errors, 422);
            return;
        }

        $this->session->setFlash(
            'success',
            sprintf(
                'Umbuchung (Beleg #%d) verbucht: %s × "%s" von "%s" nach "%s".',
                $bookingId,
                number_format($quantity, 0, ',', '.'),
                $item->name,
                $fromChest->name,
                $toChest->name
            )
        );
        $this->redirect('/bookings?mode=transfer');
    }

    /**
     * Schlanker JSON-Endpunkt zur Live-Bestandsabfrage für ein `(chest_id, item_id)`-Paar.
     *
     * GET /api/stock?chest_id=X&item_id=Y
     */
    public function stockLookup(): void
    {
        $chestId = $this->parsePositiveInt($_GET['chest_id'] ?? null);
        $itemId = $this->parsePositiveInt($_GET['item_id'] ?? null);

        $quantity = ($chestId !== null && $itemId !== null)
            ? $this->inventoryService->getCurrentStock($chestId, $itemId)
            : 0;

        http_response_code(200);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, max-age=0');
        echo json_encode(
            [
                'chestId'  => $chestId,
                'itemId'   => $itemId,
                'quantity' => $quantity,
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Gemeinsame Verarbeitung für expliziten Zugang (`receipt`) und Abgang (`issue`).
     *
     * @param 'receipt'|'issue' $mode
     */
    private function handleSingleChestMovement(string $mode): void
    {
        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        if (!$this->session->validateCsrfToken($token)) {
            $this->session->setFlash('error', 'Ungültiges Sicherheitstoken (CSRF). Bitte Formular erneut absenden.');
            $this->redirect('/bookings?mode=' . $mode);
            return;
        }

        $formData = $this->extractFormData($_POST);
        $errors = [];

        $chest = $this->resolveActiveChest($formData['chest_id'], $formData['chest_label']);
        if ($chest === null) {
            $errors['chest_id'] = 'Bitte wähle einen gültigen aktiven Lagerplatz aus.';
        } else {
            $formData['chest_id'] = (string) $chest->id;
            $formData['chest_label'] = $chest->name;
        }

        $item = $this->resolveActiveItem($formData['item_id'], $formData['item_label']);
        if ($item === null) {
            $errors['item_id'] = 'Bitte wähle ein gültiges aktives Item aus.';
        } else {
            $formData['item_id'] = (string) $item->id;
            $formData['item_label'] = $item->name;
        }

        $quantity = $this->validateQuantity($formData['quantity'], $errors);
        $this->validateReferenceNote($formData['reference_note'], $errors);

        if ($errors !== [] || $chest === null || $item === null || $quantity === null) {
            $this->renderPage($mode, $formData, $errors, 422);
            return;
        }

        $note = $formData['reference_note'] !== '' ? $formData['reference_note'] : null;

        try {
            $bookingId = $mode === 'receipt'
                ? $this->inventoryService->bookReceipt($chest->id, $item->id, $quantity, $note)
                : $this->inventoryService->bookIssue($chest->id, $item->id, $quantity, $note);
        } catch (DomainException $e) {
            $errors['general'] = $e->getMessage();
            $this->renderPage($mode, $formData, $errors, 422);
            return;
        }

        $flashMessage = $mode === 'receipt'
            ? sprintf(
                'Zugang (Beleg #%d) verbucht: +%s × "%s" in "%s".',
                $bookingId,
                number_format($quantity, 0, ',', '.'),
                $item->name,
                $chest->name
            )
            : sprintf(
                'Abgang (Beleg #%d) verbucht: -%s × "%s" aus "%s".',
                $bookingId,
                number_format($quantity, 0, ',', '.'),
                $item->name,
                $chest->name
            );

        $this->session->setFlash('success', $flashMessage);
        $this->redirect('/bookings?mode=' . $mode);
    }

    /**
     * Rendert die vollständige Buchungsseite inklusive gefiltertem, paginiertem Journal.
     *
     * @param 'receipt'|'issue'|'transfer' $activeMode
     * @param array{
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
     * @param array<string, string> $errors
     */
    private function renderPage(
        string $activeMode,
        array $formData,
        array $errors,
        int $statusCode
    ): void {
        $filterTypeRaw = isset($_GET['type']) && is_string($_GET['type']) ? trim($_GET['type']) : '';
        $filterType = $filterTypeRaw !== '' ? BookingType::tryFromInput($filterTypeRaw) : null;
        $filterChestId = $this->parsePositiveInt($_GET['filter_chest_id'] ?? null);
        $filterItemId = array_key_exists('filter_item_id', $_GET)
            ? $this->parsePositiveInt($_GET['filter_item_id'])
            : $this->parsePositiveInt($formData['item_id']);

        $totalEntries = $this->bookingRepository->countJournal($filterType, $filterChestId, $filterItemId);
        $totalPages = max(1, (int) ceil($totalEntries / self::PAGE_SIZE));
        $requestedPage = $this->parsePositiveInt($_GET['page'] ?? null) ?? 1;
        $currentPage = min($requestedPage, $totalPages);
        $offset = ($currentPage - 1) * self::PAGE_SIZE;

        $entries = $this->bookingRepository->findJournal(
            limit: self::PAGE_SIZE,
            offset: $offset,
            type: $filterType,
            chestId: $filterChestId,
            itemId: $filterItemId
        );

        // Aktive Lagerplätze & Items natürlich sortiert für Journal-Filter
        $chests = $this->smartSearch->rank(
            $this->chestRepository->findAll(true),
            '',
            static fn (Chest $chest): string => $chest->name
        );
        $items = $this->smartSearch->rank(
            $this->itemRepository->findAll(true, null, false),
            '',
            static fn (Item $item): string => $item->name
        );

        // Live-Bestand vorbefüllen, falls Kiste + Item im Formular bereits bekannt sind
        $checkChestId = $activeMode === 'transfer'
            ? $this->parsePositiveInt($formData['from_chest_id'])
            : $this->parsePositiveInt($formData['chest_id']);
        $checkItemId = $this->parsePositiveInt($formData['item_id']);
        $availableStock = ($checkChestId !== null && $checkItemId !== null)
            ? $this->inventoryService->getCurrentStock($checkChestId, $checkItemId)
            : null;

        $discrepancies = $this->bookingRepository->findReconciliationDiscrepancies();

        $this->view->renderResponse('bookings/index', [
            'pageTitle'          => 'Buchungen',
            'flash'              => $this->session->consumeFlash(),
            'csrfToken'          => $this->session->getCsrfToken(),
            'activeMode'         => $activeMode,
            'formData'           => $formData,
            'errors'             => $errors,
            'availableStock'     => $availableStock,
            'entries'            => $entries,
            'chests'             => $chests,
            'items'              => $items,
            'bookingTypeOptions' => BookingType::options(),
            'reconciliationOk'   => $discrepancies === [],
            'discrepancyCount'   => count($discrepancies),
            'filters'            => [
                'type'            => $filterType?->value ?? '',
                'filter_chest_id' => $filterChestId,
                'filter_item_id'  => $filterItemId,
            ],
            'pagination'         => [
                'currentPage'  => $currentPage,
                'totalPages'   => $totalPages,
                'totalEntries' => $totalEntries,
                'pageSize'     => self::PAGE_SIZE,
            ],
        ], $statusCode);
    }

    /**
     * @param array<string, mixed> $post
     * @return array{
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
     * }
     */
    private function extractFormData(array $post): array
    {
        return [
            'chest_id'         => trim((string) ($post['chest_id'] ?? '')),
            'chest_label'      => trim((string) ($post['chest_label'] ?? '')),
            'from_chest_id'    => trim((string) ($post['from_chest_id'] ?? '')),
            'from_chest_label' => trim((string) ($post['from_chest_label'] ?? '')),
            'to_chest_id'      => trim((string) ($post['to_chest_id'] ?? '')),
            'to_chest_label'   => trim((string) ($post['to_chest_label'] ?? '')),
            'item_id'          => trim((string) ($post['item_id'] ?? '')),
            'item_label'       => trim((string) ($post['item_label'] ?? '')),
            'quantity'         => trim((string) ($post['quantity'] ?? '')),
            'reference_note'   => trim((string) ($post['reference_note'] ?? '')),
        ];
    }

    /**
     * Löst einen aktiven Lagerplatz über ID oder (als Fallback) exakten Namen auf.
     */
    private function resolveActiveChest(string $rawId, string $rawLabel): ?Chest
    {
        $id = $this->parsePositiveInt($rawId);
        if ($id !== null) {
            $chest = $this->chestRepository->findById($id);
            return ($chest !== null && $chest->isActive) ? $chest : null;
        }

        if ($rawLabel === '') {
            return null;
        }

        $needle = mb_strtolower($rawLabel, 'UTF-8');
        foreach ($this->chestRepository->findAll(false) as $chest) {
            if (mb_strtolower($chest->name, 'UTF-8') === $needle) {
                return $chest;
            }
        }

        return null;
    }

    /**
     * Löst ein aktives Item über ID oder (als Fallback) exakten Namen auf.
     */
    private function resolveActiveItem(string $rawId, string $rawLabel): ?Item
    {
        $id = $this->parsePositiveInt($rawId);
        if ($id !== null) {
            $item = $this->itemRepository->findById($id, false);
            return ($item !== null && $item->isActive) ? $item : null;
        }

        if ($rawLabel === '') {
            return null;
        }

        $needle = mb_strtolower($rawLabel, 'UTF-8');
        foreach ($this->itemRepository->findAll(false, null, false) as $item) {
            if (mb_strtolower($item->name, 'UTF-8') === $needle) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $errors
     */
    private function validateQuantity(string $rawQuantity, array &$errors): ?int
    {
        if ($rawQuantity === '' || !ctype_digit($rawQuantity)) {
            $errors['quantity'] = 'Bitte gib eine ganze Zahl größer als 0 als Menge an.';
            return null;
        }

        $qty = (int) $rawQuantity;
        if ($qty <= 0 || $qty > 1_000_000_000) {
            $errors['quantity'] = 'Die Menge muss zwischen 1 und 1.000.000.000 liegen.';
            return null;
        }

        return $qty;
    }

    /**
     * @param array<string, string> $errors
     */
    private function validateReferenceNote(string $note, array &$errors): void
    {
        if ($note !== '' && mb_strlen($note, 'UTF-8') > 255) {
            $errors['reference_note'] = 'Der Buchungstext darf maximal 255 Zeichen lang sein.';
        }
    }

    /**
     * @return 'receipt'|'issue'|'transfer'
     */
    private function normalizeMode(string $mode): string
    {
        return match (strtolower(trim($mode))) {
            'issue'    => 'issue',
            'transfer' => 'transfer',
            default    => 'receipt',
        };
    }

    private function parsePositiveInt(mixed $raw): ?int
    {
        if (!is_scalar($raw)) {
            return null;
        }

        $str = trim((string) $raw);
        if ($str === '' || !ctype_digit($str)) {
            return null;
        }

        $value = (int) $str;

        return $value > 0 ? $value : null;
    }

    private function redirect(string $path): void
    {
        http_response_code(303);
        header('Location: ' . $this->view->url($path));
    }
}