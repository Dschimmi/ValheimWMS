<?php

declare(strict_types=1);

namespace ValheimWms\Controller;

use JsonException;
use Throwable;
use ValheimWms\Core\Session;
use ValheimWms\Core\View;
use ValheimWms\Model\ItemCategory;
use ValheimWms\Model\RecipeType;
use ValheimWms\Service\MasterDataImportService;

/**
 * Controller für den integrierten Stammdaten-Importer (`/import`, ADR-0005).
 */
final class ImportController
{
    public function __construct(
        private readonly MasterDataImportService $importService,
        private readonly Session $session,
        private readonly View $view
    ) {
    }

    /**
     * Zeigt die Import-Steuerung sowie (falls vorhanden) den Live-Abgleich aus dem Snapshot.
     *
     * GET /import
     */
    public function index(): void
    {
        $snapshot = $this->importService->loadSnapshot();
        $comparison = $snapshot !== null
            ? $this->importService->buildComparison($snapshot)
            : null;

        $this->view->renderResponse('import/index', [
            'pageTitle'           => 'Stammdaten-Import',
            'flash'               => $this->session->consumeFlash(),
            'csrfToken'           => $this->session->getCsrfToken(),
            'snapshot'            => $snapshot,
            'comparison'          => $comparison,
            'itemCategoryOptions' => ItemCategory::options(),
            'recipeTypeOptions'   => RecipeType::options(),
        ]);
    }

    /**
     * Ruft alle externen Datenquellen live ab und speichert den Snapshot für die Vorschau.
     *
     * POST /import/fetch
     */
    public function fetch(): void
    {
        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        if (!$this->session->validateCsrfToken($token)) {
            $this->session->setFlash('error', 'Ungültiges Sicherheitstoken (CSRF). Bitte erneut versuchen.');
            $this->redirect('/import');
            return;
        }

        $includeUpgrades = ((string) ($_POST['include_upgrades'] ?? '0')) === '1';

        try {
            $snapshot = $this->importService->fetchAndCacheSnapshot($includeUpgrades);
        } catch (Throwable $e) {
            $this->session->setFlash('error', 'Online-Abruf fehlgeschlagen: ' . $e->getMessage());
            $this->redirect('/import');
            return;
        }

        /** @var array<string, int> $stats */
        $stats = is_array($snapshot['stats'] ?? null) ? $snapshot['stats'] : [];
        /** @var list<string> $warnings */
        $warnings = is_array($snapshot['warnings'] ?? null) ? $snapshot['warnings'] : [];

        $message = sprintf(
            'Online-Daten abgerufen: %s eindeutige Items (%s mit Wiki-Stackgröße) und %s Rezepte geladen.',
            number_format((int) ($stats['uniqueItems'] ?? 0), 0, ',', '.'),
            number_format((int) ($stats['wikiStacksMatched'] ?? 0), 0, ',', '.'),
            number_format((int) ($stats['uniqueRecipes'] ?? 0), 0, ',', '.')
        );

        if ($warnings !== []) {
            $message .= ' Hinweis: ' . implode(' ', $warnings);
            $this->session->setFlash('warning', $message);
        } else {
            $this->session->setFlash('success', $message);
        }

        $this->redirect('/import');
    }

    /**
     * Übernimmt ausgewählte neue Items/Rezepte sowie Konfliktentscheidungen aus dem Snapshot.
     *
     * POST /import/apply
     */
    public function apply(): void
    {
        $token = isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])
            ? $_POST['_csrf_token']
            : null;

        if (!$this->session->validateCsrfToken($token)) {
            $this->session->setFlash('error', 'Ungültiges Sicherheitstoken (CSRF). Bitte erneut absenden.');
            $this->redirect('/import');
            return;
        }

        $snapshot = $this->importService->loadSnapshot();
        if ($snapshot === null) {
            $this->session->setFlash('error', 'Kein gültiger Import-Snapshot vorhanden. Bitte zuerst Online-Daten abrufen.');
            $this->redirect('/import');
            return;
        }

        try {
            $selections = $this->extractApplySelections($_POST);
        } catch (JsonException) {
            $this->session->setFlash('error', 'Die übermittelte Import-Auswahl konnte nicht verarbeitet werden.');
            $this->redirect('/import');
            return;
        }

        $hasAnyOnlineConflict = in_array('online', $selections['itemConflicts'], true)
            || in_array('online', $selections['recipeConflicts'], true);

        if (
            $selections['selectedNewItems'] === []
            && $selections['selectedNewRecipes'] === []
            && !$hasAnyOnlineConflict
        ) {
            $this->session->setFlash(
                'info',
                'Keine Änderungen ausgewählt – alle bestehenden WMS-Daten blieben unverändert.'
            );
            $this->redirect('/import');
            return;
        }

        try {
            $result = $this->importService->applyImport(
                snapshot: $snapshot,
                selectedNewItemKeys: $selections['selectedNewItems'],
                itemConflictDecisions: $selections['itemConflicts'],
                selectedNewRecipeKeys: $selections['selectedNewRecipes'],
                recipeConflictDecisions: $selections['recipeConflicts']
            );
        } catch (Throwable $e) {
            $this->session->setFlash('error', 'Fehler beim Übernehmen der Stammdaten: ' . $e->getMessage());
            $this->redirect('/import');
            return;
        }

        $summaryParts = [
            sprintf('%d Item(s) angelegt', $result['itemsCreated']),
            sprintf('%d Item(s) aktualisiert', $result['itemsUpdated']),
            sprintf('%d Rezept(e) angelegt', $result['recipesCreated']),
            sprintf('%d Rezept(e) aktualisiert', $result['recipesUpdated']),
        ];

        $message = 'Import abgeschlossen: ' . implode(', ', $summaryParts) . '.';

        if ($result['recipesSkipped'] > 0) {
            $sample = array_slice($result['skippedDetails'], 0, 3);
            $message .= sprintf(
                ' %d Rezept(e) wurden wegen fehlender Zutaten-Items übersprungen (%s%s).',
                $result['recipesSkipped'],
                implode('; ', $sample),
                count($result['skippedDetails']) > 3 ? '; …' : ''
            );
            $this->session->setFlash('warning', $message);
        } else {
            $this->session->setFlash('success', $message);
        }

        $this->redirect('/import');
    }

    /**
     * Liest die Benutzerauswahl aus `payload_json` (umgeht `max_input_vars`) oder klassischen POST-Arrays.
     *
     * @param array<string, mixed> $post
     * @return array{
     *     selectedNewItems: list<string>,
     *     itemConflicts: array<string, string>,
     *     selectedNewRecipes: list<string>,
     *     recipeConflicts: array<string, string>
     * }
     *
     * @throws JsonException
     */
    private function extractApplySelections(array $post): array
    {
        if (isset($post['payload_json']) && is_string($post['payload_json']) && trim($post['payload_json']) !== '') {
            $decoded = json_decode($post['payload_json'], true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                return [
                    'selectedNewItems'   => $this->extractStringList($decoded['selectedNewItems'] ?? []),
                    'itemConflicts'      => $this->extractDecisionMap($decoded['itemConflicts'] ?? []),
                    'selectedNewRecipes' => $this->extractStringList($decoded['selectedNewRecipes'] ?? []),
                    'recipeConflicts'    => $this->extractDecisionMap($decoded['recipeConflicts'] ?? []),
                ];
            }
        }

        return [
            'selectedNewItems'   => $this->extractStringList($post['new_items'] ?? []),
            'itemConflicts'      => $this->extractDecisionMap($post['item_conflicts'] ?? []),
            'selectedNewRecipes' => $this->extractStringList($post['new_recipes'] ?? []),
            'recipeConflicts'    => $this->extractDecisionMap($post['recipe_conflicts'] ?? []),
        ];
    }

    /**
     * @return list<string>
     */
    private function extractStringList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $list = [];
        foreach ($raw as $entry) {
            if (!is_scalar($entry)) {
                continue;
            }
            $value = trim((string) $entry);
            if ($value !== '') {
                $list[] = $value;
            }
        }

        return array_values(array_unique($list));
    }

    /**
     * @return array<string, string>
     */
    private function extractDecisionMap(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $map = [];
        foreach ($raw as $key => $decision) {
            if (!is_scalar($decision)) {
                continue;
            }

            $normKey = trim((string) $key);
            $normDecision = strtolower(trim((string) $decision));
            if ($normKey !== '' && ($normDecision === 'online' || $normDecision === 'wms')) {
                $map[$normKey] = $normDecision;
            }
        }

        return $map;
    }

    private function redirect(string $path): void
    {
        http_response_code(303);
        header('Location: ' . $this->view->url($path));
    }
}