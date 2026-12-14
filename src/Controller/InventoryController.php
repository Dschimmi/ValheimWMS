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
use ValheimWms\Service\PutawaySuggestionService;
use ValheimWms\Service\SmartSearchService;

/**
 * Controller für die Kisten-Inventur (`/inventory`) und den Schnell-Inventur-Dialog (`/inventory/rapid`).
 */
final class InventoryController
{
    private const MAX_QUANTITY = 1_000_000_000;

    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly PutawaySuggestionService $putawayService,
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
     * Einstiegsübersicht für offene Einlagerungen (Menüpunkt: Buchungen -> Einlagerungen).
     *
     * GET /putaway
     */
    public function putaway(): void
    {
        $allChests = $this->smartSearch->rank(
            $this->chestRepository->findAll(false),
            '',
            static fn (Chest $c): string => $c->name
        );

        /** @var list<Chest> $inboundChests */
        $inboundChests = [];
        /** @var list<Chest> $otherStockedChests */
        $otherStockedChests = [];

        foreach ($allChests as $chest) {
            if ($chest->totalUnits <= 0) {
                continue;
            }

            if (!$chest->storageType->allowsDirectPutaway()) {
                $inboundChests[] = $chest;
            } else {
                $otherStockedChests[] = $chest;
            }
        }

        $this->view->renderResponse('inventory/putaway', [
            'pageTitle'          => 'Einlagerungen',
            'flash'              => $this->session->consumeFlash(),
            'csrfToken'          => $this->session->getCsrfToken(),
            'inboundChests'      => $inboundChests,
            'otherStockedChests' => $otherStockedChests,
        ]);
    }

    /**
     * Schnell-Inventur-Dialog mit expliziter Lagerbereichs-Auswahl, Tastatur-Erfassung
     * und Einlagerungsvorschlägen inklusive Zielkisten-Ist-Korrektur (v0.7.3).
     *
     * GET /inventory/rapid
     */
    public function rapid(): void
    {
        $scope = $this->normalizeRapidScope((string) ($_GET['scope'] ?? ''));
        $location = isset($_GET['location']) && is_string($_GET['location']) ? trim($_GET['location']) : '';
        $rawChestId = isset($_GET['chest_id']) && is_string($_GET['chest_id']) ? trim($_GET['chest_id']) : '';
        $rawChestLabel = isset($_GET['chest_label']) && is_string($_GET['chest_label']) ? trim($_GET['chest_label']) : '';
        $stepRaw = isset($_GET['step']) && is_string($_GET['step']) ? trim($_GET['step']) : '0';
        $step = ctype_digit($stepRaw) ? (int) $stepRaw : 0;
        $isDoneView = ((string) ($_GET['done'] ?? '0')) === '1';
        $skippedItemIds = $this->parseSkippedItemIds($_GET['skip'] ?? null);

        $errors = [];
        $queue = [];
        $scopeLabel = '';

        if ($scope !== '') {
            $resolved = $this->buildRapidQueue($scope, $location, $rawChestId, $rawChestLabel);
            $queue = $resolved['queue'];
            $scopeLabel = $resolved['scopeLabel'];

            if ($resolved['error'] !== null) {
                $errors['scope'] = $resolved['error'];
                $scope = '';
            }
        }

        $this->renderRapidPage(
            scope: $scope,
            scopeLabel: $scopeLabel,
            location: $location,
            chestLabelInput: $rawChestLabel,
            queue: $queue,
            step: $step,
            isDoneView: $isDoneView,
            submittedRows: [],
            zeroMissing: false,
            referenceNote: '',
            errors: $errors,
            statusCode: 200,
            skippedItemIds: $skippedItemIds
        );
    }

    /**
     * Verbucht die in der Schnell-Inventur erfassten Positionen atomar und zeigt anschließend
     * die Einlagerungsvorschläge für diese Kiste an.
     *
     * POST /inventory/rapid
     */
    public function bookRapid(): void
    {
        $scope = $this->normalizeRapidScope((string) ($_POST['scope'] ?? ''));
        $location = isset($_POST['location']) && is_string($_POST['location']) ? trim($_POST['location']) : '';
        $rawChestId = isset($_POST['chest_id']) && is_string($_POST['chest_id']) ? trim($_POST['chest_id']) : '';
        $stepRaw = isset($_POST['step']) && is_string($_POST['step']) ? trim($_POST['step']) : '0';
        $step = ctype_digit($stepRaw) ? (int) $stepRaw : 0;

        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        if (!$this->session->validateCsrfToken($token)) {
            $this->session->setFlash('error', 'Ungültiges Sicherheitstoken (CSRF). Bitte erneut absenden.');
            $this->redirect($this->buildRapidReturnPath($scope, $location, $rawChestId, $step, false));
            return;
        }

        $chestId = $this->parsePositiveInt($rawChestId);
        $chest = $chestId !== null ? $this->chestRepository->findById($chestId) : null;
        if ($chest === null || !$chest->isActive) {
            $this->session->setFlash('error', 'Der gewählte Lagerplatz existiert nicht oder ist deaktiviert.');
            $this->redirect('/inventory/rapid');
            return;
        }

        $resolvedQueue = $this->buildRapidQueue(
            $scope !== '' ? $scope : 'chest',
            $location,
            (string) $chest->id,
            $chest->name
        );
        $queue = $resolvedQueue['queue'] !== [] ? $resolvedQueue['queue'] : [$chest];

        $zeroMissing = ((string) ($_POST['zero_missing'] ?? '0')) === '1';
        $referenceNote = trim((string) ($_POST['reference_note'] ?? ''));
        $errors = [];

        if ($referenceNote !== '' && mb_strlen($referenceNote, 'UTF-8') > 255) {
            $errors['reference_note'] = 'Der Buchungstext darf maximal 255 Zeichen lang sein.';
        }

        /** @var array<int, string> $rawItemsMap `itemId => rawQty` */
        $rawItemsMap = [];
        $postedItems = $_POST['rapid_items'] ?? [];
        if (is_array($postedItems)) {
            foreach ($postedItems as $rawItemId => $rawQty) {
                $itemId = $this->parsePositiveInt($rawItemId);
                if ($itemId === null) {
                    continue;
                }
                $rawItemsMap[$itemId] = is_scalar($rawQty) ? trim((string) $rawQty) : '';
            }
        }

        // Fallback: falls bei ENTER im Mengenfeld noch eine letzte Eingabe aktiv war
        $currItemId = trim((string) ($_POST['rapid_current_item_id'] ?? ''));
        $currItemLabel = trim((string) ($_POST['rapid_current_item_label'] ?? ''));
        $currQty = trim((string) ($_POST['rapid_current_qty'] ?? ''));

        if ($currItemId !== '' || $currItemLabel !== '' || $currQty !== '') {
            $extraItem = $this->resolveActiveItem($currItemId, $currItemLabel);
            if ($extraItem === null) {
                $errors['general'] = 'Das aktuell eingetippte Item konnte nicht zugeordnet werden. Bitte aus der Vorschlagsliste wählen.';
            } elseif ($currQty === '' || !ctype_digit($currQty)) {
                $errors['general'] = 'Bitte gib für das aktuell gewählte Item eine gültige Menge (ganze Zahl ab 0) ein.';
            } else {
                $prevQty = isset($rawItemsMap[$extraItem->id]) && ctype_digit($rawItemsMap[$extraItem->id])
                    ? (int) $rawItemsMap[$extraItem->id]
                    : 0;
                $rawItemsMap[$extraItem->id] = (string) ($prevQty + (int) $currQty);
            }
        }

        /** @var array<int, int> $validatedCounts */
        $validatedCounts = [];
        /** @var list<array{itemId: int, itemName: string, categoryLabel: string, quantity: string}> $submittedRows */
        $submittedRows = [];

        foreach ($rawItemsMap as $itemId => $qtyStr) {
            $item = $this->itemRepository->findById($itemId, false);
            if ($item === null || !$item->isActive) {
                continue;
            }

            $submittedRows[] = [
                'itemId'        => $item->id,
                'itemName'      => $item->name,
                'categoryLabel' => $item->category->label(),
                'quantity'      => $qtyStr,
            ];

            if ($qtyStr === '' || !ctype_digit($qtyStr)) {
                $errors['row_' . $item->id] = 'Bitte gib eine ganze Zahl ab 0 an.';
                continue;
            }

            $qty = (int) $qtyStr;
            if ($qty < 0 || $qty > self::MAX_QUANTITY) {
                $errors['row_' . $item->id] = sprintf(
                    'Menge muss zwischen 0 und %s liegen.',
                    number_format(self::MAX_QUANTITY, 0, ',', '.')
                );
                continue;
            }

            $validatedCounts[$item->id] = $qty;
        }

        // Optional: Vollinventur setzt nicht erfasste Altbestände dieser Kiste automatisch auf 0
        if ($errors === [] && $zeroMissing) {
            foreach ($this->chestRepository->findStockItemsByChestId($chest->id) as $existingStock) {
                if (!isset($validatedCounts[$existingStock['itemId']])) {
                    $validatedCounts[$existingStock['itemId']] = 0;
                }
            }
        }

        if ($errors !== []) {
            $this->renderRapidPage(
                scope: $scope !== '' ? $scope : 'chest',
                scopeLabel: $resolvedQueue['scopeLabel'],
                location: $location,
                chestLabelInput: $chest->name,
                queue: $queue,
                step: $step,
                isDoneView: false,
                submittedRows: $submittedRows,
                zeroMissing: $zeroMissing,
                referenceNote: $referenceNote,
                errors: $errors,
                statusCode: 422
            );
            return;
        }

        if ($validatedCounts === []) {
            $this->session->setFlash(
                'info',
                sprintf('Für „%s“ wurden keine Positionen erfasst (Lagerplatz bleibt unverändert).', $chest->name)
            );
            $this->redirect($this->buildRapidReturnPath($scope !== '' ? $scope : 'chest', $location, (string) $chest->id, $step, true));
            return;
        }

        $effectiveNote = $referenceNote !== ''
            ? $referenceNote
            : 'Schnell-Inventur (' . ($resolvedQueue['scopeLabel'] !== '' ? $resolvedQueue['scopeLabel'] : $chest->name) . ')';

        try {
            $summary = $this->inventoryService->bookInventory(
                chestId: $chest->id,
                countedByItemId: $validatedCounts,
                referenceNote: mb_substr($effectiveNote, 0, 255, 'UTF-8')
            );
        } catch (DomainException $e) {
            $errors['general'] = $e->getMessage();
            $this->renderRapidPage(
                scope: $scope !== '' ? $scope : 'chest',
                scopeLabel: $resolvedQueue['scopeLabel'],
                location: $location,
                chestLabelInput: $chest->name,
                queue: $queue,
                step: $step,
                isDoneView: false,
                submittedRows: $submittedRows,
                zeroMissing: $zeroMissing,
                referenceNote: $referenceNote,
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
                'Schnell-Inventur für „%s“ verbucht (Beleg #%d): %d Position(en) erfasst, %d Änderung(en), Netto-Delta %s Stk.',
                $summary['chestName'],
                $summary['bookingId'],
                $summary['positionsCount'],
                $summary['changedCount'],
                $deltaSign
            )
        );

        $this->redirect(
            $this->buildRapidReturnPath(
                $scope !== '' ? $scope : 'chest',
                $location,
                (string) $chest->id,
                $step,
                true
            )
        );
    }

    /**
     * Führt eine Einlagerungs-Umbuchung inklusive optionaler Zielkisten-Ist-Korrektur direkt
     * aus der Einlagerungsvorschlags-Liste aus.
     *
     * POST /inventory/rapid/transfer
     */
    public function quickTransfer(): void
    {
        $scope = $this->normalizeRapidScope((string) ($_POST['scope'] ?? 'chest'));
        $location = isset($_POST['location']) && is_string($_POST['location']) ? trim($_POST['location']) : '';
        $stepRaw = isset($_POST['step']) && is_string($_POST['step']) ? trim($_POST['step']) : '0';
        $step = ctype_digit($stepRaw) ? (int) $stepRaw : 0;

        $fromChestId = $this->parsePositiveInt($_POST['from_chest_id'] ?? null);
        $skippedItemIds = $this->parseSkippedItemIds($_POST['skip'] ?? null);
        $returnPath = $this->buildRapidReturnPath(
            $scope !== '' ? $scope : 'chest',
            $location,
            $fromChestId !== null ? (string) $fromChestId : '',
            $step,
            true,
            $skippedItemIds
        );

        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        if (!$this->session->validateCsrfToken($token)) {
            $this->session->setFlash('error', 'Ungültiges Sicherheitstoken (CSRF). Bitte erneut versuchen.');
            $this->redirect($returnPath);
            return;
        }

        $rawToChestId = trim((string) ($_POST['to_chest_id'] ?? ''));
        $rawToChestLabel = trim((string) ($_POST['to_chest_label'] ?? ''));
        $toChest = $this->resolveActiveChest($rawToChestId, $rawToChestLabel);
        $itemId = $this->parsePositiveInt($_POST['item_id'] ?? null);
        $rawTransferQty = trim((string) ($_POST['transfer_qty'] ?? ''));
        $rawTargetFinalQty = trim((string) ($_POST['target_final_qty'] ?? ''));

        if ($fromChestId === null || $toChest === null || $itemId === null) {
            $this->session->setFlash('error', 'Bitte wähle eine gültige aktive Zielkiste aus.');
            $this->redirect($returnPath);
            return;
        }

        if (!$toChest->storageType->allowsDirectPutaway()) {
            $this->session->setFlash(
                'error',
                sprintf(
                    'In den Lagerplatz „%s“ (%s) darf nicht regulär eingelagert werden.',
                    $toChest->name,
                    $toChest->storageType->label()
                )
            );
            $this->redirect($returnPath);
            return;
        }

        $toChestId = $toChest->id;

        if ($rawTransferQty === '' || !ctype_digit($rawTransferQty) || (int) $rawTransferQty < 1) {
            $this->session->setFlash('error', 'Die Umbuchungsmenge muss eine ganze Zahl größer als 0 sein.');
            $this->redirect($returnPath);
            return;
        }

        $targetFinalQty = null;
        if ($rawTargetFinalQty !== '') {
            if (!ctype_digit($rawTargetFinalQty)) {
                $this->session->setFlash('error', 'Der Zielbestand nach Umbuchung muss eine ganze Zahl ab 0 sein.');
                $this->redirect($returnPath);
                return;
            }
            $targetFinalQty = (int) $rawTargetFinalQty;
        }

        try {
            $res = $this->inventoryService->bookTransferWithTargetCount(
                fromChestId: $fromChestId,
                toChestId: $toChestId,
                itemId: $itemId,
                transferQty: (int) $rawTransferQty,
                targetFinalQty: $targetFinalQty,
                referenceNote: 'Einlagerung aus Schnell-Inventur'
            );
        } catch (DomainException $e) {
            $this->session->setFlash('error', $e->getMessage());
            $this->redirect($returnPath);
            return;
        }

        if ($res['inventoryBookingId'] !== null) {
            $deltaLabel = $res['targetDelta'] > 0
                ? '+' . number_format($res['targetDelta'], 0, ',', '.')
                : '-' . number_format(abs($res['targetDelta']), 0, ',', '.');

            $this->session->setFlash(
                'success',
                sprintf(
                    'Umbuchung (Beleg #%d) + Ziel-Korrektur (Beleg #%d): %s× „%s“ nach „%s“ eingelagert; Zielbestand von Soll %s auf Ist %s korrigiert (%s Stk.).',
                    $res['transferBookingId'],
                    $res['inventoryBookingId'],
                    number_format($res['transferredQty'], 0, ',', '.'),
                    $res['itemName'],
                    $res['toChestName'],
                    number_format($res['expectedTargetAfter'], 0, ',', '.'),
                    number_format($res['finalTargetQty'], 0, ',', '.'),
                    $deltaLabel
                )
            );
        } else {
            $this->session->setFlash(
                'success',
                sprintf(
                    'Einlagerung verbucht (Beleg #%d): %s× „%s“ von „%s“ nach „%s“ umgebucht (Bestand Ziel: %s Stk.).',
                    $res['transferBookingId'],
                    number_format($res['transferredQty'], 0, ',', '.'),
                    $res['itemName'],
                    $res['fromChestName'],
                    $res['toChestName'],
                    number_format($res['finalTargetQty'], 0, ',', '.')
                )
            );
        }

        $this->redirect($returnPath);
    }

    /**
     * Korrigiert einen Erfassungsfehler (Item tauschen, Menge anpassen oder auf 0 setzen)
     * direkt aus der Einlagerungsliste heraus (ADR-0006).
     *
     * POST /inventory/rapid/correct
     */
    public function correctRapidItem(): void
    {
        $scope = $this->normalizeRapidScope((string) ($_POST['scope'] ?? 'chest'));
        $location = isset($_POST['location']) && is_string($_POST['location']) ? trim($_POST['location']) : '';
        $stepRaw = isset($_POST['step']) && is_string($_POST['step']) ? trim($_POST['step']) : '0';
        $step = ctype_digit($stepRaw) ? (int) $stepRaw : 0;

        $chestId = $this->parsePositiveInt($_POST['chest_id'] ?? null);
        $skippedItemIds = $this->parseSkippedItemIds($_POST['skip'] ?? null);
        $reason = strtolower(trim((string) ($_POST['reason'] ?? '')));
        $returnPath = $this->buildRapidReturnPath(
            $scope !== '' ? $scope : 'chest',
            $location,
            $chestId !== null ? (string) $chestId : '',
            $step,
            true,
            $skippedItemIds
        );

        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        if (!$this->session->validateCsrfToken($token)) {
            $this->session->setFlash('error', 'Ungültiges Sicherheitstoken (CSRF). Bitte erneut versuchen.');
            $this->redirect($returnPath);
            return;
        }

        $oldItemId = $this->parsePositiveInt($_POST['old_item_id'] ?? null);
        $rawNewItemId = trim((string) ($_POST['new_item_id'] ?? ''));
        $rawNewItemLabel = trim((string) ($_POST['new_item_label'] ?? ''));
        $rawNewQty = trim((string) ($_POST['new_qty'] ?? ''));

        if ($chestId === null || $oldItemId === null) {
            $this->session->setFlash('error', 'Ungültige Angaben für Lagerplatz oder Item.');
            $this->redirect($returnPath);
            return;
        }

        if ($rawNewQty === '' || !ctype_digit($rawNewQty)) {
            $this->session->setFlash('error', 'Die korrigierte Menge muss eine ganze Zahl ab 0 sein.');
            $this->redirect($returnPath);
            return;
        }

        // Wenn kein neues Item angegeben wurde, bleibt das bisherige Item erhalten
        $newItemId = $oldItemId;
        if ($rawNewItemId !== '' || $rawNewItemLabel !== '') {
            $resolvedNew = $this->resolveActiveItem($rawNewItemId, $rawNewItemLabel);
            if ($resolvedNew === null) {
                $this->session->setFlash(
                    'error',
                    'Das gewählte Ziel-Item existiert nicht oder ist deaktiviert. Bitte aus der Vorschlagsliste wählen.'
                );
                $this->redirect($returnPath);
                return;
            }
            $newItemId = $resolvedNew->id;
        }

        $customNote = ($reason === 'discard' && (int) $rawNewQty === 0)
            ? 'Einlagerung verworfen'
            : null;

        try {
            $res = $this->inventoryService->replaceOrAdjustRapidItem(
                chestId: $chestId,
                oldItemId: $oldItemId,
                newItemId: $newItemId,
                newQuantity: (int) $rawNewQty,
                referenceNote: $customNote
            );
        } catch (DomainException $e) {
            $this->session->setFlash('error', $e->getMessage());
            $this->redirect($returnPath);
            return;
        }

        if ($res['replaced']) {
            $message = sprintf(
                'Erfassungsfehler korrigiert (Beleg #%d): „%s“ durch „%s“ ersetzt (neuer Bestand in „%s“: %s Stk.).',
                $res['bookingId'],
                $res['oldItemName'],
                $res['newItemName'],
                $res['chestName'],
                number_format($res['finalNewQty'], 0, ',', '.')
            );
        } elseif ($res['finalNewQty'] === 0) {
            $prefix = $reason === 'discard' ? 'Einlagerung verworfen' : 'Position entfernt';
            $message = sprintf(
                '%s (Beleg #%d): „%s“ in „%s“ auf 0 gesetzt.',
                $prefix,
                $res['bookingId'],
                $res['oldItemName'],
                $res['chestName']
            );
        } else {
            $message = sprintf(
                'Menge korrigiert (Beleg #%d): „%s“ in „%s“ auf %s Stk. angepasst.',
                $res['bookingId'],
                $res['oldItemName'],
                $res['chestName'],
                number_format($res['finalNewQty'], 0, ',', '.')
            );
        }

        $this->session->setFlash('success', $message);
        $this->redirect($returnPath);
    }

    /**
     * Erzeugt die deterministische Kisten-Warteschlange für den gewählten Lagerbereich.
     *
     * @return array{queue: list<Chest>, scopeLabel: string, error: ?string}
     */
    private function buildRapidQueue(
        string $scope,
        string $location,
        string $rawChestId,
        string $rawChestLabel
    ): array {
        if ($scope === 'chest') {
            $chest = $this->resolveActiveChest($rawChestId, $rawChestLabel);
            if ($chest === null) {
                return [
                    'queue'      => [],
                    'scopeLabel' => '',
                    'error'      => 'Bitte wähle einen gültigen aktiven Lagerplatz bzw. ein Kistencluster aus.',
                ];
            }

            return [
                'queue'      => [$chest],
                'scopeLabel' => 'Lagerplatz: ' . $chest->name,
                'error'      => null,
            ];
        }

        if ($scope === 'location') {
            if ($location === '') {
                return [
                    'queue'      => [],
                    'scopeLabel' => '',
                    'error'      => 'Bitte wähle einen Lagerort / Standort aus.',
                ];
            }

            $chests = $this->smartSearch->rank(
                $this->chestRepository->findAll(false, $location),
                '',
                static fn (Chest $c): string => $c->name
            );

            if ($chests === []) {
                return [
                    'queue'      => [],
                    'scopeLabel' => '',
                    'error'      => sprintf('Am Lagerort „%s“ wurden keine aktiven Lagerplätze gefunden.', $location),
                ];
            }

            return [
                'queue'      => $chests,
                'scopeLabel' => 'Lagerort: ' . $location,
                'error'      => null,
            ];
        }

        // scope === 'all' (Komplettes Lager: nach Standort + Natural Sort)
        $allChests = $this->chestRepository->findAll(false);
        usort(
            $allChests,
            function (Chest $a, Chest $b): int {
                $locA = $a->location ?? "\xFF";
                $locB = $b->location ?? "\xFF";

                return $this->smartSearch->compareNatural($locA, $locB)
                    ?: $this->smartSearch->compareNatural($a->name, $b->name);
            }
        );

        if ($allChests === []) {
            return [
                'queue'      => [],
                'scopeLabel' => '',
                'error'      => 'Es sind noch keine aktiven Lagerplätze im Lager vorhanden.',
            ];
        }

        return [
            'queue'      => $allChests,
            'scopeLabel' => 'Komplettes Lager',
            'error'      => null,
        ];
    }

    /**
     * Rendert die Schnell-Inventur-Seite (Bereichsauswahl, Erfassungsdialog oder Einlagerungsvorschläge).
     *
     * @param list<Chest>                                                                          $queue
     * @param list<array{itemId: int, itemName: string, categoryLabel: string, quantity: string}> $submittedRows
     * @param array<string, string>                                                                $errors
     */
    private function renderRapidPage(
        string $scope,
        string $scopeLabel,
        string $location,
        string $chestLabelInput,
        array $queue,
        int $step,
        bool $isDoneView,
        array $submittedRows,
        bool $zeroMissing,
        string $referenceNote,
        array $errors,
        int $statusCode,
        array $skippedItemIds = []
    ): void {
        $queueCount = count($queue);
        $safeStep = $queueCount > 0 ? max(0, min($queueCount - 1, $step)) : 0;
        $currentChest = $queueCount > 0 ? $queue[$safeStep] : null;
        $nextChest = ($queueCount > 0 && $safeStep + 1 < $queueCount) ? $queue[$safeStep + 1] : null;

        $existingStockItems = [];
        $putawayItems = [];
        $putawayPlans = [];

        if ($currentChest !== null) {
            $rawStocks = $this->chestRepository->findStockItemsByChestId($currentChest->id);
            usort(
                $rawStocks,
                fn (array $a, array $b): int => $this->smartSearch->compareNatural($a['itemName'], $b['itemName'])
            );

            foreach ($rawStocks as $row) {
                $catLabel = ItemCategory::tryFrom($row['itemCategory'])?->label() ?? $row['itemCategory'];
                $existingStockItems[] = [
                    'itemId'        => $row['itemId'],
                    'itemName'      => $row['itemName'],
                    'itemCategory'  => $row['itemCategory'],
                    'categoryLabel' => $catLabel,
                    'stackSize'     => $row['stackSize'],
                    'quantity'      => $row['stockQty'],
                ];
            }

            if ($isDoneView) {
                $putawayItems = $existingStockItems;
                $putawayPlans = $this->putawayService->suggestForChest($currentChest->id, $putawayItems);

                $categoryOrder = static fn (string $cat): int => match ($cat) {
                    'NAHRUNG'      => 10,
                    'ZUTAT'        => 12,
                    'MET'          => 14,
                    'SAMEN'        => 16,
                    'ROHSTOFF'     => 20,
                    'ERZ_METALL'   => 22,
                    'MONSTER_DROP' => 24,
                    'TROPHAEEN'    => 26,
                    'AUSRUESTUNG'  => 28,
                    default        => 30,
                };

                usort(
                    $putawayItems,
                    function (array $a, array $b) use ($putawayPlans, $categoryOrder, $skippedItemIds): int {
                        // Übersprungene Karten immer ans Ende der Liste (in Überspring-Reihenfolge)
                        $skipPosA = array_search($a['itemId'], $skippedItemIds, true);
                        $skipPosB = array_search($b['itemId'], $skippedItemIds, true);
                        $isSkippedA = $skipPosA !== false;
                        $isSkippedB = $skipPosB !== false;

                        if ($isSkippedA !== $isSkippedB) {
                            return $isSkippedA ? 1 : -1;
                        }
                        if ($isSkippedA && $isSkippedB) {
                            return $skipPosA <=> $skipPosB;
                        }

                        $sugsA = $putawayPlans[$a['itemId']]['suggestions'] ?? [];
                        $sugsB = $putawayPlans[$b['itemId']]['suggestions'] ?? [];

                        $firstA = $sugsA[0] ?? null;
                        $firstB = $sugsB[0] ?? null;

                        // Gruppe 0 = Regulärer Vorschlag, Gruppe 1 = Ohne Vorschlag, Gruppe 2 = Vernichter ganz zum Schluss
                        $groupOf = static function (?array $first): int {
                            if ($first === null) {
                                return 1;
                            }

                            return $first['matchType'] === 'disposal' ? 2 : 0;
                        };

                        $groupA = $groupOf($firstA);
                        $groupB = $groupOf($firstB);

                        if ($groupA !== $groupB) {
                            return $groupA <=> $groupB;
                        }

                        // Gruppe 0 (Regulär): Ziel-Standort -> Ziel-Kistenname -> Itemname
                        if ($groupA === 0 && $firstA !== null && $firstB !== null) {
                            $locA = $firstA['chestLocation'] ?? "\xFF";
                            $locB = $firstB['chestLocation'] ?? "\xFF";

                            return $this->smartSearch->compareNatural($locA, $locB)
                                ?: $this->smartSearch->compareNatural($firstA['chestName'], $firstB['chestName'])
                                ?: $this->smartSearch->compareNatural($a['itemName'], $b['itemName']);
                        }

                        // Gruppe 1 (Ohne Vorschlag): Thematische Kategorie-Reihenfolge -> Itemname
                        if ($groupA === 1) {
                            return ($categoryOrder($a['itemCategory']) <=> $categoryOrder($b['itemCategory']))
                                ?: $this->smartSearch->compareNatural($a['categoryLabel'], $b['categoryLabel'])
                                ?: $this->smartSearch->compareNatural($a['itemName'], $b['itemName']);
                        }

                        // Gruppe 2 (Vernichter ganz am Schluss): Vernichter-Kistenname -> Itemname
                        if ($firstA !== null && $firstB !== null) {
                            return $this->smartSearch->compareNatural($firstA['chestName'], $firstB['chestName'])
                                ?: $this->smartSearch->compareNatural($a['itemName'], $b['itemName']);
                        }

                        return $this->smartSearch->compareNatural($a['itemName'], $b['itemName']);
                    }
                );
            }
        }

        $locations = $this->chestRepository->findDistinctLocations(false);
        $existingLocations = $this->chestRepository->findDistinctLocations(true);
        $activeChestCount = count($this->chestRepository->findAll(false));

        $this->view->renderResponse('inventory/rapid', [
            'pageTitle'          => $currentChest !== null
                ? 'Schnell-Inventur: ' . $currentChest->name
                : 'Schnell-Inventur',
            'flash'              => $this->session->consumeFlash(),
            'csrfToken'          => $this->session->getCsrfToken(),
            'scope'              => $scope,
            'scopeLabel'         => $scopeLabel,
            'location'           => $location,
            'chestLabelInput'    => $chestLabelInput,
            'locations'          => $locations,
            'existingLocations'  => $existingLocations,
            'activeChestCount'   => $activeChestCount,
            'queue'              => $queue,
            'step'               => $safeStep,
            'currentChest'       => $currentChest,
            'nextChest'          => $nextChest,
            'isDoneView'         => $isDoneView,
            'existingStockItems' => $existingStockItems,
            'submittedRows'      => $submittedRows,
            'zeroMissing'        => $zeroMissing,
            'referenceNote'      => $referenceNote,
            'putawayItems'       => $putawayItems,
            'putawayPlans'       => $putawayPlans,
            'skippedItemIds'     => $skippedItemIds,
            'errors'             => $errors,
        ], $statusCode);
    }

    private function normalizeRapidScope(string $raw): string
    {
        return match (strtolower(trim($raw))) {
            'chest'    => 'chest',
            'location' => 'location',
            'all'      => 'all',
            default    => '',
        };
    }

    /**
     * @param list<int> $skippedItemIds
     */
    private function buildRapidReturnPath(
        string $scope,
        string $location,
        string $chestId,
        int $step,
        bool $done,
        array $skippedItemIds = []
    ): string {
        $params = [];
        if ($scope !== '') {
            $params['scope'] = $scope;
        }
        if ($scope === 'location' && $location !== '') {
            $params['location'] = $location;
        }
        if ($scope === 'chest' && $chestId !== '') {
            $params['chest_id'] = $chestId;
        }
        if ($step > 0) {
            $params['step'] = $step;
        }
        if ($done) {
            $params['done'] = 1;
        }
        if ($skippedItemIds !== []) {
            $params['skip'] = implode(',', $skippedItemIds);
        }

        return $params === [] ? '/inventory/rapid' : '/inventory/rapid?' . http_build_query($params);
    }

    /**
     * Parst eine Komma-getrennte Liste übersprungener Item-IDs unter Erhalt der Reihenfolge.
     *
     * @return list<int>
     */
    private function parseSkippedItemIds(mixed $raw): array
    {
        if (!is_scalar($raw)) {
            return [];
        }

        $str = trim((string) $raw);
        if ($str === '') {
            return [];
        }

        $ids = [];
        foreach (explode(',', $str) as $part) {
            $id = $this->parsePositiveInt($part);
            if ($id !== null && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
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