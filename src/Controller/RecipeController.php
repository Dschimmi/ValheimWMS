<?php

declare(strict_types=1);

namespace ValheimWms\Controller;

use DomainException;
use ValheimWms\Core\Session;
use ValheimWms\Core\View;
use ValheimWms\Model\Item;
use ValheimWms\Model\Recipe;
use ValheimWms\Model\RecipeType;
use ValheimWms\Repository\ItemRepository;
use ValheimWms\Repository\RecipeRepository;
use ValheimWms\Service\CraftingService;
use ValheimWms\Service\RecipeCraftabilityService;
use ValheimWms\Service\SmartSearchService;

/**
 * Controller für die Rezeptverwaltung und den Crafting-Abgleich (`/recipes`).
 */
final class RecipeController
{
    public function __construct(
        private readonly RecipeRepository $recipeRepository,
        private readonly ItemRepository $itemRepository,
        private readonly CraftingService $craftingService,
        private readonly RecipeCraftabilityService $craftabilityService,
        private readonly SmartSearchService $smartSearch,
        private readonly Session $session,
        private readonly View $view
    ) {
    }

    /**
     * Zeigt die kompakte Rezept- & Herstellbarkeits-Übersicht ("Was kann ich bauen/kochen?").
     *
     * GET /recipes
     */
    public function index(): void
    {
        $query = trim((string) ($_GET['q'] ?? ''));
        $typeRaw = isset($_GET['type']) && is_string($_GET['type']) ? trim($_GET['type']) : '';
        $typeFilter = $typeRaw !== '' ? RecipeType::tryFromInput($typeRaw) : null;
        $stationIdFilter = $this->parsePositiveInt($_GET['station_id'] ?? null);
        $statusFilter = $this->normalizeStatusFilter((string) ($_GET['status'] ?? 'all'));
        $showInactive = ((string) ($_GET['inactive'] ?? '0')) === '1';

        $allLoaded = $this->recipeRepository->findAll($showInactive, $typeFilter, $stationIdFilter, true);

        // Vollständigen aktiven BOM-Graphen für Vorstufen-Prüfung bereitstellen (ADR-0004)
        $isUnfilteredActiveSet = !$showInactive && $typeFilter === null && $stationIdFilter === null;
        $allActiveRecipes = $isUnfilteredActiveSet
            ? $allLoaded
            : $this->recipeRepository->findAll(false, null, null, true);

        $craftabilityMap = $this->craftabilityService->analyze($allActiveRecipes, $allLoaded);

        $craftableTotal = 0;
        $precursorTotal = 0;
        $filtered = [];

        foreach ($allLoaded as $recipe) {
            $status = $craftabilityMap[$recipe->id]['status'] ?? 'missing';
            if ($status === 'direct') {
                $craftableTotal++;
            } elseif ($status === 'precursor') {
                $precursorTotal++;
            }

            if ($statusFilter === 'craftable' && $status !== 'direct') {
                continue;
            }
            if ($statusFilter === 'precursor' && $status !== 'precursor') {
                continue;
            }
            if ($statusFilter === 'missing' && $status !== 'missing') {
                continue;
            }

            $filtered[] = $recipe;
        }

        if ($query !== '') {
            $recipes = $this->smartSearch->rank(
                $filtered,
                $query,
                static fn (Recipe $recipe): string => $recipe->name,
                static fn (Recipe $recipe): array => $recipe->searchableSecondaryTexts()
            );
        } else {
            $recipes = $filtered;
            usort(
                $recipes,
                function (Recipe $a, Recipe $b) use ($craftabilityMap): int {
                    $rankOf = static function (string $status): int {
                        return match ($status) {
                            'direct'    => 0,
                            'precursor' => 1,
                            'missing'   => 2,
                            default     => 3,
                        };
                    };

                    $aRank = $rankOf($craftabilityMap[$a->id]['status'] ?? 'missing');
                    $bRank = $rankOf($craftabilityMap[$b->id]['status'] ?? 'missing');

                    return ($aRank <=> $bRank)
                        ?: $this->smartSearch->compareNatural($a->name, $b->name);
                }
            );
        }

        $stations = $this->recipeRepository->findAllStations();

        $this->view->renderResponse('recipes/index', [
            'pageTitle'         => 'Rezepte',
            'flash'             => $this->session->consumeFlash(),
            'csrfToken'         => $this->session->getCsrfToken(),
            'recipes'           => $recipes,
            'craftableTotal'    => $craftableTotal,
            'precursorTotal'    => $precursorTotal,
            'craftabilityMap'   => $craftabilityMap,
            'recipeTypeOptions' => RecipeType::options(),
            'stations'          => $stations,
            'filters'           => [
                'q'          => $query,
                'type'       => $typeFilter?->value ?? '',
                'station_id' => $stationIdFilter,
                'status'     => $statusFilter,
                'inactive'   => $showInactive,
            ],
        ]);
    }

    /**
     * Zeigt die Rezept-Detailansicht inklusive Entnahmeplan (ADR-0003) und Zutaten-Ausbuchung.
     *
     * GET /recipes/{id}
     *
     * @param array<string, string> $params
     */
    public function show(array $params): void
    {
        $id = $this->parsePositiveInt($params['id'] ?? null);
        $recipe = $id !== null ? $this->recipeRepository->findById($id, true) : null;

        if ($recipe === null) {
            $this->session->setFlash('error', 'Das angeforderte Rezept wurde nicht gefunden.');
            $this->redirect('/recipes');
            return;
        }

        $maxCraftable = $recipe->isActive ? $recipe->maxCraftable() : 0;
        $requestedBatches = $this->parsePositiveInt($_GET['batches'] ?? null) ?? 1;
        $batches = $maxCraftable > 0 ? min($requestedBatches, $maxCraftable) : 1;

        $this->renderShow(
            recipe: $recipe,
            batches: $batches,
            submittedAllocations: null,
            userNote: '',
            errors: [],
            statusCode: 200
        );
    }

    /**
     * Verbucht die benötigten Zutaten für `N` Herstellungen atomar als `CRAFTING`-Beleg.
     *
     * POST /recipes/{id}/consume
     *
     * @param array<string, string> $params
     */
    public function consume(array $params): void
    {
        $id = $this->parsePositiveInt($params['id'] ?? null);
        $recipe = $id !== null ? $this->recipeRepository->findById($id, true) : null;

        if ($recipe === null) {
            $this->session->setFlash('error', 'Das angeforderte Rezept wurde nicht gefunden.');
            $this->redirect('/recipes');
            return;
        }

        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        if (!$this->session->validateCsrfToken($token)) {
            $this->session->setFlash('error', 'Ungültiges Sicherheitstoken (CSRF). Bitte erneut absenden.');
            $this->redirect('/recipes/' . $recipe->id);
            return;
        }

        $rawBatches = trim((string) ($_POST['batches'] ?? '1'));
        $userNote = trim((string) ($_POST['reference_note'] ?? ''));
        $errors = [];

        $batches = null;
        if ($rawBatches === '' || !ctype_digit($rawBatches) || (int) $rawBatches < 1) {
            $errors['batches'] = 'Bitte gib eine ganze Zahl ab 1 als Herstellungsanzahl an.';
        } else {
            $batches = (int) $rawBatches;
        }

        if ($userNote !== '' && mb_strlen($userNote, 'UTF-8') > 200) {
            $errors['reference_note'] = 'Die optionale Notiz darf maximal 200 Zeichen lang sein.';
        }

        // Benutzer-Entnahmeplan aus POST auslesen (optional: falls leer, nutzt CraftingService den ADR-0003-Plan)
        /** @var array<int, array<int, int>>|null $parsedAllocations */
        $parsedAllocations = null;
        /** @var array<int, array<int, string>> $submittedAllocations */
        $submittedAllocations = [];

        $rawAllocations = $_POST['allocations'] ?? null;
        if (is_array($rawAllocations)) {
            $parsedAllocations = [];
            foreach ($rawAllocations as $rawItemId => $chestMap) {
                $itemId = $this->parsePositiveInt($rawItemId);
                if ($itemId === null || !is_array($chestMap)) {
                    continue;
                }

                $parsedAllocations[$itemId] = [];
                foreach ($chestMap as $rawChestId => $rawQty) {
                    $chestId = $this->parsePositiveInt($rawChestId);
                    if ($chestId === null) {
                        continue;
                    }

                    $qtyStr = is_scalar($rawQty) ? trim((string) $rawQty) : '';
                    $submittedAllocations[$itemId][$chestId] = $qtyStr;

                    if ($qtyStr === '' || !ctype_digit($qtyStr)) {
                        $errors['alloc_' . $itemId . '_' . $chestId] = 'Nur ganze Zahlen ab 0 erlaubt.';
                        continue;
                    }

                    $parsedAllocations[$itemId][$chestId] = (int) $qtyStr;
                }
            }
        }

        if ($errors !== [] || $batches === null) {
            $this->renderShow(
                recipe: $recipe,
                batches: $batches ?? 1,
                submittedAllocations: $submittedAllocations !== [] ? $submittedAllocations : null,
                userNote: $userNote,
                errors: $errors,
                statusCode: 422
            );
            return;
        }

        try {
            $summary = $this->craftingService->consumeForRecipe(
                recipeId: $recipe->id,
                batches: $batches,
                customAllocations: $parsedAllocations,
                userNote: $userNote !== '' ? $userNote : null
            );
        } catch (DomainException $e) {
            $errors['general'] = $e->getMessage();
            $this->renderShow(
                recipe: $recipe,
                batches: $batches,
                submittedAllocations: $submittedAllocations !== [] ? $submittedAllocations : null,
                userNote: $userNote,
                errors: $errors,
                statusCode: 422
            );
            return;
        }

        $this->session->setFlash(
            'success',
            sprintf(
                'Zutaten für %s× „%s“ als Crafting-Beleg #%d ausgebucht (%s Stk. aus %d Entnahme-Position(en)). '
                . 'Das tatsächlich hergestellte Ergebnis inkl. eventuellem Skill-Bonus kannst du nun regulär einbuchen.',
                number_format($summary['batches'], 0, ',', '.'),
                $summary['recipeName'],
                $summary['bookingId'],
                number_format($summary['totalUnits'], 0, ',', '.'),
                $summary['deductionLines']
            )
        );
        $this->redirect('/recipes/' . $recipe->id);
    }

    /**
     * Zeigt das Formular zum Anlegen eines neuen Rezepts.
     *
     * GET /recipes/create
     */
    public function create(): void
    {
        $this->renderForm(
            isEdit: false,
            recipe: null,
            formData: [
                'name'              => '',
                'recipe_type'       => RecipeType::KOCHEN->value,
                'station_id'        => '',
                'station_level'     => '1',
                'output_item_id'    => '',
                'output_item_label' => '',
                'output_quantity'   => '1',
                'notes'             => '',
            ],
            ingredientRows: [],
            newIngredientDraft: ['id' => '', 'label' => '', 'qty' => ''],
            errors: [],
            statusCode: 200
        );
    }

    /**
     * Validiert und speichert ein neues Rezept inklusive Zutatenliste.
     *
     * POST /recipes/create
     */
    public function store(): void
    {
        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        if (!$this->session->validateCsrfToken($token)) {
            $this->session->setFlash('error', 'Ungültiges Sicherheitstoken (CSRF). Bitte Formular erneut absenden.');
            $this->redirect('/recipes/create');
            return;
        }

        $validation = $this->validateFormInput($_POST, null);
        if ($validation['errors'] !== [] || $validation['validated'] === null) {
            $this->renderForm(
                isEdit: false,
                recipe: null,
                formData: $validation['formData'],
                ingredientRows: $validation['ingredientRows'],
                newIngredientDraft: $validation['newIngredientDraft'],
                errors: $validation['errors'],
                statusCode: 422
            );
            return;
        }

        $data = $validation['validated'];
        $newId = $this->recipeRepository->create(
            name: $data['name'],
            recipeType: $data['recipeType'],
            stationId: $data['stationId'],
            stationLevel: $data['stationLevel'],
            outputItemId: $data['outputItemId'],
            outputQuantity: $data['outputQuantity'],
            notes: $data['notes'],
            ingredientsByItemId: $data['ingredientsByItemId']
        );

        $this->session->setFlash(
            'success',
            sprintf('Rezept „%s“ mit %d Zutat(en) wurde angelegt.', $data['name'], count($data['ingredientsByItemId']))
        );
        $this->redirect('/recipes/' . $newId);
    }

    /**
     * Zeigt das Bearbeitungsformular für ein bestehendes Rezept.
     *
     * GET /recipes/{id}/edit
     *
     * @param array<string, string> $params
     */
    public function edit(array $params): void
    {
        $id = $this->parsePositiveInt($params['id'] ?? null);
        $recipe = $id !== null ? $this->recipeRepository->findById($id, true) : null;

        if ($recipe === null) {
            $this->session->setFlash('error', 'Das angeforderte Rezept wurde nicht gefunden.');
            $this->redirect('/recipes');
            return;
        }

        $ingredientRows = [];
        foreach ($recipe->ingredients as $ing) {
            $ingredientRows[] = [
                'itemId'        => $ing->itemId,
                'itemName'      => $ing->itemName,
                'categoryLabel' => $ing->itemCategory->label(),
                'quantity'      => (string) $ing->requiredQty,
            ];
        }

        $this->renderForm(
            isEdit: true,
            recipe: $recipe,
            formData: [
                'name'              => $recipe->name,
                'recipe_type'       => $recipe->recipeType->value,
                'station_id'        => $recipe->stationId !== null ? (string) $recipe->stationId : '',
                'station_level'     => (string) $recipe->stationLevel,
                'output_item_id'    => $recipe->outputItemId !== null ? (string) $recipe->outputItemId : '',
                'output_item_label' => $recipe->outputItemName ?? '',
                'output_quantity'   => (string) $recipe->outputQuantity,
                'notes'             => $recipe->notes ?? '',
            ],
            ingredientRows: $ingredientRows,
            newIngredientDraft: ['id' => '', 'label' => '', 'qty' => ''],
            errors: [],
            statusCode: 200
        );
    }

    /**
     * Validiert und speichert Änderungen an einem bestehenden Rezept.
     *
     * POST /recipes/{id}/edit
     *
     * @param array<string, string> $params
     */
    public function update(array $params): void
    {
        $id = $this->parsePositiveInt($params['id'] ?? null);
        $recipe = $id !== null ? $this->recipeRepository->findById($id, true) : null;

        if ($recipe === null) {
            $this->session->setFlash('error', 'Das angeforderte Rezept wurde nicht gefunden.');
            $this->redirect('/recipes');
            return;
        }

        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        if (!$this->session->validateCsrfToken($token)) {
            $this->session->setFlash('error', 'Ungültiges Sicherheitstoken (CSRF). Bitte Formular erneut absenden.');
            $this->redirect('/recipes/' . $recipe->id . '/edit');
            return;
        }

        $validation = $this->validateFormInput($_POST, $recipe->id);
        if ($validation['errors'] !== [] || $validation['validated'] === null) {
            $this->renderForm(
                isEdit: true,
                recipe: $recipe,
                formData: $validation['formData'],
                ingredientRows: $validation['ingredientRows'],
                newIngredientDraft: $validation['newIngredientDraft'],
                errors: $validation['errors'],
                statusCode: 422
            );
            return;
        }

        $data = $validation['validated'];
        $this->recipeRepository->update(
            id: $recipe->id,
            name: $data['name'],
            recipeType: $data['recipeType'],
            stationId: $data['stationId'],
            stationLevel: $data['stationLevel'],
            outputItemId: $data['outputItemId'],
            outputQuantity: $data['outputQuantity'],
            notes: $data['notes'],
            ingredientsByItemId: $data['ingredientsByItemId']
        );

        $this->session->setFlash(
            'success',
            sprintf('Rezept „%s“ wurde aktualisiert.', $data['name'])
        );
        $this->redirect('/recipes/' . $recipe->id);
    }

    /**
     * Aktiviert oder deaktiviert ein Rezept (Soft-Toggle ohne Hard-Delete).
     *
     * POST /recipes/{id}/toggle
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
            $this->redirect('/recipes');
            return;
        }

        $id = $this->parsePositiveInt($params['id'] ?? null);
        $recipe = $id !== null ? $this->recipeRepository->findById($id, false) : null;

        if ($recipe === null) {
            $this->session->setFlash('error', 'Das angeforderte Rezept wurde nicht gefunden.');
            $this->redirect('/recipes');
            return;
        }

        $targetState = !$recipe->isActive;
        $this->recipeRepository->setActive($recipe->id, $targetState);
        $this->session->setFlash(
            'success',
            sprintf(
                'Rezept „%s“ wurde %s.',
                $recipe->name,
                $targetState ? 'reaktiviert' : 'deaktiviert'
            )
        );
        $this->redirect('/recipes');
    }

    /**
     * Validiert die POST-Eingaben gemeinsam für Anlegen und Bearbeiten von Rezepten.
     *
     * @param array<string, mixed> $post
     * @return array{
     *     formData: array{
     *         name: string,
     *         recipe_type: string,
     *         station_id: string,
     *         station_level: string,
     *         output_item_id: string,
     *         output_item_label: string,
     *         output_quantity: string,
     *         notes: string
     *     },
     *     ingredientRows: list<array{itemId: int, itemName: string, categoryLabel: string, quantity: string}>,
     *     newIngredientDraft: array{id: string, label: string, qty: string},
     *     errors: array<string, string>,
     *     validated: array{
     *         name: string,
     *         recipeType: RecipeType,
     *         stationId: ?int,
     *         stationLevel: int,
     *         outputItemId: ?int,
     *         outputQuantity: int,
     *         notes: ?string,
     *         ingredientsByItemId: array<int, int>
     *     }|null
     * }
     */
    private function validateFormInput(array $post, ?int $excludeId): array
    {
        $formData = [
            'name'              => trim((string) ($post['name'] ?? '')),
            'recipe_type'       => trim((string) ($post['recipe_type'] ?? RecipeType::KOCHEN->value)),
            'station_id'        => trim((string) ($post['station_id'] ?? '')),
            'station_level'     => trim((string) ($post['station_level'] ?? '1')),
            'output_item_id'    => trim((string) ($post['output_item_id'] ?? '')),
            'output_item_label' => trim((string) ($post['output_item_label'] ?? '')),
            'output_quantity'   => trim((string) ($post['output_quantity'] ?? '1')),
            'notes'             => trim((string) ($post['notes'] ?? '')),
        ];

        $newIngredientDraft = [
            'id'    => trim((string) ($post['new_ingredient_id'] ?? '')),
            'label' => trim((string) ($post['new_ingredient_label'] ?? '')),
            'qty'   => trim((string) ($post['new_ingredient_qty'] ?? '')),
        ];

        $errors = [];

        if ($formData['name'] === '') {
            $errors['name'] = 'Bitte gib einen Rezeptnamen an (z. B. "Hirscheintopf" oder "Eisenschwert Level 2").';
        } elseif (mb_strlen($formData['name'], 'UTF-8') > 120) {
            $errors['name'] = 'Der Rezeptname darf maximal 120 Zeichen lang sein.';
        } elseif ($this->recipeRepository->nameExists($formData['name'], $excludeId)) {
            $errors['name'] = sprintf('Ein Rezept mit dem Namen "%s" existiert bereits.', $formData['name']);
        }

        $recipeType = RecipeType::tryFromInput($formData['recipe_type']);
        if ($recipeType === null) {
            $errors['recipe_type'] = 'Bitte wähle einen gültigen Rezepttyp aus.';
        }

        $stationId = null;
        if ($formData['station_id'] !== '') {
            $parsedStation = $this->parsePositiveInt($formData['station_id']);
            if ($parsedStation === null || !$this->recipeRepository->stationExists($parsedStation)) {
                $errors['station_id'] = 'Die ausgewählte Herstellungsstation ist ungültig.';
            } else {
                $stationId = $parsedStation;
            }
        }

        $stationLevel = null;
        if ($formData['station_level'] === '' || !ctype_digit($formData['station_level'])) {
            $errors['station_level'] = 'Bitte gib ein ganzzahliges Stationslevel ab 1 an.';
        } else {
            $parsedLevel = (int) $formData['station_level'];
            if ($parsedLevel < 1 || $parsedLevel > 20) {
                $errors['station_level'] = 'Das Stationslevel muss zwischen 1 und 20 liegen.';
            } else {
                $stationLevel = $parsedLevel;
            }
        }

        $outputItemId = null;
        if ($formData['output_item_id'] !== '' || $formData['output_item_label'] !== '') {
            $outputItem = $this->resolveActiveItem($formData['output_item_id'], $formData['output_item_label']);
            if ($outputItem === null) {
                $errors['output_item_id'] = 'Das gewählte Ausgabe-Item existiert nicht oder ist deaktiviert.';
            } else {
                $outputItemId = $outputItem->id;
                $formData['output_item_id'] = (string) $outputItem->id;
                $formData['output_item_label'] = $outputItem->name;
            }
        }

        $outputQuantity = 1;
        if ($formData['output_quantity'] !== '') {
            if (!ctype_digit($formData['output_quantity'])) {
                $errors['output_quantity'] = 'Der Basis-Ertrag muss eine ganze Zahl ab 1 sein.';
            } else {
                $parsedOutQty = (int) $formData['output_quantity'];
                if ($parsedOutQty < 1 || $parsedOutQty > 65535) {
                    $errors['output_quantity'] = 'Der Basis-Ertrag muss zwischen 1 und 65.535 liegen.';
                } else {
                    $outputQuantity = $parsedOutQty;
                }
            }
        }

        if ($formData['notes'] !== '' && mb_strlen($formData['notes'], 'UTF-8') > 255) {
            $errors['notes'] = 'Die Notiz darf maximal 255 Zeichen lang sein.';
        }

        // Zutatenliste einlesen (bestehende Zeilen + optionales Progressive-Enhancement-Feld ohne JS)
        /** @var array<int, string> $rawIngredients */
        $rawIngredients = [];
        $postedIngredients = $_POST['ingredients'] ?? [];
        if (is_array($postedIngredients)) {
            foreach ($postedIngredients as $rawItemId => $rawQty) {
                $itemId = $this->parsePositiveInt($rawItemId);
                if ($itemId === null) {
                    continue;
                }
                $rawIngredients[$itemId] = is_scalar($rawQty) ? trim((string) $rawQty) : '';
            }
        }

        if (
            $newIngredientDraft['id'] !== ''
            || $newIngredientDraft['label'] !== ''
            || $newIngredientDraft['qty'] !== ''
        ) {
            $extraItem = $this->resolveActiveItem($newIngredientDraft['id'], $newIngredientDraft['label']);
            if ($extraItem === null) {
                $errors['new_ingredient'] = 'Bitte wähle für die neue Zutat ein gültiges aktives Item aus.';
            } elseif ($newIngredientDraft['qty'] === '') {
                $errors['new_ingredient'] = 'Bitte gib für die neue Zutat eine benötigte Menge ab 1 an.';
            } else {
                $rawIngredients[$extraItem->id] = $newIngredientDraft['qty'];
                $newIngredientDraft = ['id' => '', 'label' => '', 'qty' => ''];
            }
        }

        $ingredientRows = [];
        /** @var array<int, int> $ingredientsByItemId */
        $ingredientsByItemId = [];

        foreach ($rawIngredients as $itemId => $qtyStr) {
            $item = $this->itemRepository->findById($itemId, false);
            if ($item === null) {
                continue;
            }

            $ingredientRows[] = [
                'itemId'        => $item->id,
                'itemName'      => $item->name,
                'categoryLabel' => $item->category->label(),
                'quantity'      => $qtyStr,
            ];

            if ($qtyStr === '' || !ctype_digit($qtyStr)) {
                $errors['ing_' . $item->id] = 'Bitte gib eine ganze Zahl ab 1 an.';
                continue;
            }

            $qty = (int) $qtyStr;
            if ($qty < 1 || $qty > 65535) {
                $errors['ing_' . $item->id] = 'Die Zutatenmenge muss zwischen 1 und 65.535 liegen.';
                continue;
            }

            $ingredientsByItemId[$item->id] = $qty;
        }

        usort(
            $ingredientRows,
            fn (array $a, array $b): int => $this->smartSearch->compareNatural($a['itemName'], $b['itemName'])
        );

        if ($ingredientRows === [] && !isset($errors['new_ingredient'])) {
            $errors['ingredients'] = 'Bitte füge mindestens eine Zutat zum Rezept hinzu.';
        }

        if ($errors !== [] || $recipeType === null || $stationLevel === null) {
            return [
                'formData'           => $formData,
                'ingredientRows'     => $ingredientRows,
                'newIngredientDraft' => $newIngredientDraft,
                'errors'             => $errors,
                'validated'          => null,
            ];
        }

        return [
            'formData'           => $formData,
            'ingredientRows'     => $ingredientRows,
            'newIngredientDraft' => $newIngredientDraft,
            'errors'             => [],
            'validated'          => [
                'name'                => $formData['name'],
                'recipeType'          => $recipeType,
                'stationId'           => $stationId,
                'stationLevel'        => $stationLevel,
                'outputItemId'        => $outputItemId,
                'outputQuantity'      => $outputQuantity,
                'notes'               => $formData['notes'] !== '' ? $formData['notes'] : null,
                'ingredientsByItemId' => $ingredientsByItemId,
            ],
        ];
    }

    /**
     * @param array<int, array<int, string>>|null $submittedAllocations
     * @param array<string, string>               $errors
     */
    private function renderShow(
        Recipe $recipe,
        int $batches,
        ?array $submittedAllocations,
        string $userNote,
        array $errors,
        int $statusCode
    ): void {
        $maxCraftable = $recipe->isActive ? $recipe->maxCraftable() : 0;
        $plan = $this->craftingService->buildConsumptionPlan($recipe, $batches);

        $allActiveRecipes = $this->recipeRepository->findAll(false, null, null, true);
        $analysisMap = $this->craftabilityService->analyze($allActiveRecipes, [$recipe]);
        $craftability = $analysisMap[$recipe->id] ?? null;

        $this->view->renderResponse('recipes/show', [
            'pageTitle'            => 'Rezept: ' . $recipe->name,
            'flash'                => $this->session->consumeFlash(),
            'csrfToken'            => $this->session->getCsrfToken(),
            'recipe'               => $recipe,
            'maxCraftable'         => $maxCraftable,
            'craftability'         => $craftability,
            'batches'              => $batches,
            'plan'                 => $plan,
            'submittedAllocations' => $submittedAllocations,
            'userNote'             => $userNote,
            'errors'               => $errors,
        ], $statusCode);
    }

    /**
     * @param array{
     *     name: string,
     *     recipe_type: string,
     *     station_id: string,
     *     station_level: string,
     *     output_item_id: string,
     *     output_item_label: string,
     *     output_quantity: string,
     *     notes: string
     * } $formData
     * @param list<array{itemId: int, itemName: string, categoryLabel: string, quantity: string}> $ingredientRows
     * @param array{id: string, label: string, qty: string}                                       $newIngredientDraft
     * @param array<string, string>                                                               $errors
     */
    private function renderForm(
        bool $isEdit,
        ?Recipe $recipe,
        array $formData,
        array $ingredientRows,
        array $newIngredientDraft,
        array $errors,
        int $statusCode
    ): void {
        $this->view->renderResponse('recipes/form', [
            'pageTitle'          => $isEdit ? 'Rezept bearbeiten' : 'Neues Rezept',
            'flash'              => $this->session->consumeFlash(),
            'csrfToken'          => $this->session->getCsrfToken(),
            'isEdit'             => $isEdit,
            'recipe'             => $recipe,
            'formData'           => $formData,
            'ingredientRows'     => $ingredientRows,
            'newIngredientDraft' => $newIngredientDraft,
            'errors'             => $errors,
            'recipeTypeOptions'  => RecipeType::options(),
            'stations'           => $this->recipeRepository->findAllStations(),
        ], $statusCode);
    }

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
     * @return 'all'|'craftable'|'precursor'|'missing'
     */
    private function normalizeStatusFilter(string $status): string
    {
        return match (strtolower(trim($status))) {
            'craftable' => 'craftable',
            'precursor' => 'precursor',
            'missing'   => 'missing',
            default     => 'all',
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