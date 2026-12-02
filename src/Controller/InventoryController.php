<?php

declare(strict_types=1);

namespace ValheimWms\Controller;

use DomainException;
use ValheimWms\Core\Session;
use ValheimWms\Core\View;
use ValheimWms\Model\Chest;
use ValheimWms\Model\ItemCategory;
use ValheimWms\Repository\ChestRepository;
use ValheimWms\Repository\ItemRepository;
use ValheimWms\Service\InventoryService;
use ValheimWms\Service\SmartSearchService;

/**
 * Controller für die Kisten-Schnellinventur (`/inventory`).
 */
final class InventoryController
{
    private const MAX_QUANTITY = 1_000_000_000;

    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly ChestRepository $chestRepository,
        private readonly ItemRepository $itemRepository,
        private readonly SmartSearchService $smartSearch,
        private readonly Session $session,
        private readonly View $view
    ) {
    }

    /**
     * Zeigt die Lagerplatz-Auswahl sowie (bei gewähltem Lagerplatz) die Inventur-Zähltabelle.
     *
     * GET /inventory?chest_id=...
     */
    public function index(): void
    {
        $rawChestId = isset($_GET['chest_id']) && is_string($_GET['chest_id']) ? trim($_GET['chest_id']) : '';
        $rawChestLabel = isset($_GET['chest_label']) && is_string($_GET['chest_label']) ? trim($_GET['chest_label']) : '';

        $selectedChest = null;
        $errors = [];

        if ($rawChestId !== '' || $rawChestLabel !== '') {
            $selectedChest = $this->resolveActiveChest($rawChestId, $rawChestLabel);
            if ($selectedChest === null) {
                $errors['chest_select'] = 'Der ausgewählte Lagerplatz wurde nicht gefunden oder ist deaktiviert.';
            }
        }

        $rows = $selectedChest !== null ? $this->buildInitialRows($selectedChest->id) : [];

        $this->renderPage(
            selectedChest: $selectedChest,
            chestSearchLabel: $selectedChest !== null ? $selectedChest->name : $rawChestLabel,
            rows: $rows,
            referenceNote: '',
            newItemDraft: ['id' => '', 'label' => '', 'qty' => ''],
            errors: $errors,
            statusCode: 200
        );
    }

    /**
     * Validiert und verbucht eine vollständige Kisten-Inventur atomar über den InventoryService.
     *
     * POST /inventory/book
     */
    public function book(): void
    {
        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        $rawChestId = isset($_POST['chest_id']) && is_string($_POST['chest_id']) ? trim($_POST['chest_id']) : '';
        $chestId = $this->parsePositiveInt($rawChestId);

        if (!$this->session->validateCsrfToken($token)) {
            $this->session->setFlash('error', 'Ungültiges Sicherheitstoken (CSRF). Bitte Inventur erneut absenden.');
            $this->redirect($chestId !== null ? '/inventory?chest_id=' . $chestId : '/inventory');
            return;
        }

        $chest = $chestId !== null ? $this->chestRepository->findById($chestId) : null;
        if ($chest === null || !$chest->isActive) {
            $this->session->setFlash('error', 'Der ausgewählte Lagerplatz existiert nicht oder ist deaktiviert.');
            $this->redirect('/inventory');
            return;
        }

        $referenceNote = trim((string) ($_POST['reference_note'] ?? ''));
        $newItemDraft = [
            'id'    => trim((string) ($_POST['new_item_id'] ?? '')),
            'label' => trim((string) ($_POST['new_item_label'] ?? '')),
            'qty'   => trim((string) ($_POST['new_item_qty'] ?? '')),
        ];

        $errors = [];

        if ($referenceNote !== '' && mb_strlen($referenceNote, 'UTF-8') > 255) {
            $errors['reference_note'] = 'Der Buchungstext darf maximal 255 Zeichen lang sein.';
        }

        /** @var array<int, string> $rawCountedMap */
        $rawCountedMap = [];
        $postedCounted = $_POST['counted'] ?? [];
        if (is_array($postedCounted)) {
            foreach ($postedCounted as $rawItemId => $rawQty) {
                $itemId = $this->parsePositiveInt($rawItemId);
                if ($itemId === null) {
                    continue;
                }
                $rawCountedMap[$itemId] = is_scalar($rawQty) ? trim((string) $rawQty) : '';
            }
        }

        // Progressive Enhancement: optionales manuelles Hinzufügen eines neuen Items ohne JS
        if ($newItemDraft['id'] !== '' || $newItemDraft['label'] !== '' || $newItemDraft['qty'] !== '') {
            $extraItem = $this->resolveActiveItem($newItemDraft['id'], $newItemDraft['label']);
            if ($extraItem === null) {
                $errors['new_item'] = 'Bitte wähle für die neue Position ein gültiges aktives Item aus.';
            } elseif ($newItemDraft['qty'] === '') {
                $errors['new_item'] = 'Bitte gib für das neu hinzugefügte Item eine gezählte Menge (>= 0) an.';
            } else {
                $rawCountedMap[$extraItem->id] = $newItemDraft['qty'];
                $newItemDraft = ['id' => '', 'label' => '', 'qty' => ''];
            }
        }

        $rows = $this->buildSubmittedRows($chest->id, $rawCountedMap);

        /** @var array<int, int> $validatedCounts */
        $validatedCounts = [];
        foreach ($rows as $row) {
            $itemId = $row['itemId'];
            $rawQty = $row['countedQty'];

            if ($rawQty === '' || !ctype_digit($rawQty)) {
                $errors['row_' . $itemId] = 'Bitte gib eine ganze Zahl ab 0 an.';
                continue;
            }

            $qty = (int) $rawQty;
            if ($qty < 0 || $qty > self::MAX_QUANTITY) {
                $errors['row_' . $itemId] = sprintf(
                    'Menge muss zwischen 0 und %s liegen.',
                    number_format(self::MAX_QUANTITY, 0, ',', '.')
                );
                continue;
            }

            $validatedCounts[$itemId] = $qty;
        }

        if ($rows === [] && $errors === []) {
            $errors['general'] = 'Bitte füge mindestens ein Item hinzu, um eine Inventur zu verbuchen.';
        }

        if ($errors !== []) {
            $this->renderPage(
                selectedChest: $chest,
                chestSearchLabel: $chest->name,
                rows: $rows,
                referenceNote: $referenceNote,
                newItemDraft: $newItemDraft,
                errors: $errors,
                statusCode: 422
            );
            return;
        }

        try {
            $summary = $this->inventoryService->bookInventory(
                chestId: $chest->id,
                countedByItemId: $validatedCounts,
                referenceNote: $referenceNote !== '' ? $referenceNote : null
            );
        } catch (DomainException $e) {
            $errors['general'] = $e->getMessage();
            $this->renderPage(
                selectedChest: $chest,
                chestSearchLabel: $chest->name,
                rows: $rows,
                referenceNote: $referenceNote,
                newItemDraft: $newItemDraft,
                errors: $errors,
                statusCode: 422
            );
            return;
        }

        $deltaSign = $summary['netDelta'] > 0
            ? '+' . number_format($summary['netDelta'], 0, ',', '.')
            : ($summary['netDelta'] < 0
                ? '-' . number_format(abs($summary['netDelta']), 0, ',', '.')
                : '±0');

        $this->session->setFlash(
            'success',
            sprintf(
                'Inventur für „%s“ verbucht (Beleg #%d): %d Position(en) geprüft, %d Korrektur(en), Netto-Delta %s Stk.',
                $summary['chestName'],
                $summary['bookingId'],
                $summary['positionsCount'],
                $summary['changedCount'],
                $deltaSign
            )
        );
        $this->redirect('/inventory?chest_id=' . $chest->id);
    }

    /**
     * Erstellt die initialen Inventurzeilen aus dem aktuellen Kistenbestand (`v_chest_stock`).
     *
     * @return list<array{
     *     itemId: int,
     *     itemName: string,
     *     categoryLabel: string,
     *     stackSize: int,
     *     expectedQty: int,
     *     countedQty: string,
     *     lastInventoryAt: ?string,
     *     isNew: bool
     * }>
     */
    private function buildInitialRows(int $chestId): array
    {
        $stockItems = $this->chestRepository->findStockItemsByChestId($chestId);

        usort(
            $stockItems,
            fn (array $a, array $b): int => $this->smartSearch->compareNatural($a['itemName'], $b['itemName'])
        );

        $rows = [];
        foreach ($stockItems as $entry) {
            $categoryLabel = ItemCategory::tryFrom($entry['itemCategory'])?->label() ?? $entry['itemCategory'];

            $rows[] = [
                'itemId'          => $entry['itemId'],
                'itemName'        => $entry['itemName'],
                'categoryLabel'   => $categoryLabel,
                'stackSize'       => $entry['stackSize'],
                'expectedQty'     => $entry['stockQty'],
                'countedQty'      => (string) $entry['stockQty'],
                'lastInventoryAt' => $entry['lastInventoryAt'],
                'isNew'           => false,
            ];
        }

        return $rows;
    }

    /**
     * Rekonstruiert alle übermittelten Zeilen (bestehende + neu hinzugefügte) für Validierung & 422-Render.
     *
     * @param array<int, string> $rawCountedMap
     * @return list<array{
     *     itemId: int,
     *     itemName: string,
     *     categoryLabel: string,
     *     stackSize: int,
     *     expectedQty: int,
     *     countedQty: string,
     *     lastInventoryAt: ?string,
     *     isNew: bool
     * }>
     */
    private function buildSubmittedRows(int $chestId, array $rawCountedMap): array
    {
        $existingByItemId = [];
        foreach ($this->chestRepository->findStockItemsByChestId($chestId) as $entry) {
            $existingByItemId[$entry['itemId']] = $entry;
        }

        $rows = [];
        foreach ($rawCountedMap as $itemId => $rawQty) {
            if (isset($existingByItemId[$itemId])) {
                $entry = $existingByItemId[$itemId];
                $categoryLabel = ItemCategory::tryFrom($entry['itemCategory'])?->label() ?? $entry['itemCategory'];

                $rows[] = [
                    'itemId'          => $itemId,
                    'itemName'        => $entry['itemName'],
                    'categoryLabel'   => $categoryLabel,
                    'stackSize'       => $entry['stackSize'],
                    'expectedQty'     => $entry['stockQty'],
                    'countedQty'      => $rawQty,
                    'lastInventoryAt' => $entry['lastInventoryAt'],
                    'isNew'           => false,
                ];
                continue;
            }

            $item = $this->itemRepository->findById($itemId, false);
            if ($item === null || !$item->isActive) {
                continue;
            }

            $rows[] = [
                'itemId'          => $item->id,
                'itemName'        => $item->name,
                'categoryLabel'   => $item->category->label(),
                'stackSize'       => $item->stackSize,
                'expectedQty'     => $this->inventoryService->getCurrentStock($chestId, $item->id),
                'countedQty'      => $rawQty,
                'lastInventoryAt' => null,
                'isNew'           => true,
            ];
        }

        usort(
            $rows,
            fn (array $a, array $b): int => $this->smartSearch->compareNatural($a['itemName'], $b['itemName'])
        );

        return $rows;
    }

    /**
     * @param list<array{
     *     itemId: int,
     *     itemName: string,
     *     categoryLabel: string,
     *     stackSize: int,
     *     expectedQty: int,
     *     countedQty: string,
     *     lastInventoryAt: ?string,
     *     isNew: bool
     * }> $rows
     * @param array{id: string, label: string, qty: string} $newItemDraft
     * @param array<string, string>                         $errors
     */
    private function renderPage(
        ?Chest $selectedChest,
        string $chestSearchLabel,
        array $rows,
        string $referenceNote,
        array $newItemDraft,
        array $errors,
        int $statusCode
    ): void {
        $activeChests = $this->smartSearch->rank(
            $this->chestRepository->findAll(false),
            '',
            static fn (Chest $chest): string => $chest->name
        );

        $this->view->renderResponse('inventory/index', [
            'pageTitle'        => $selectedChest !== null
                ? 'Inventur: ' . $selectedChest->name
                : 'Inventur',
            'flash'            => $this->session->consumeFlash(),
            'csrfToken'        => $this->session->getCsrfToken(),
            'activeChests'     => $activeChests,
            'selectedChest'    => $selectedChest,
            'chestSearchLabel' => $chestSearchLabel,
            'rows'             => $rows,
            'referenceNote'    => $referenceNote,
            'newItemDraft'     => $newItemDraft,
            'errors'           => $errors,
        ], $statusCode);
    }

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

    private function resolveActiveItem(string $rawId, string $rawLabel): ?\ValheimWms\Model\Item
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