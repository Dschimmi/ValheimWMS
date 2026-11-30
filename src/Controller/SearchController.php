<?php

declare(strict_types=1);

namespace ValheimWms\Controller;

use ValheimWms\Core\View;
use ValheimWms\Model\Chest;
use ValheimWms\Model\Item;
use ValheimWms\Repository\ChestRepository;
use ValheimWms\Repository\ItemRepository;
use ValheimWms\Service\SmartSearchService;

/**
 * JSON-API-Controller für die systemweite intelligente Live-Suche (ADR-0002).
 */
final class SearchController
{
    private const DEFAULT_LIMIT = 10;
    private const MAX_LIMIT = 25;

    public function __construct(
        private readonly ChestRepository $chestRepository,
        private readonly ItemRepository $itemRepository,
        private readonly SmartSearchService $smartSearch,
        private readonly View $view
    ) {
    }

    /**
     * Globale Schnellsuche über aktive Items und Lagerplätze (z. B. Header-Suchfeld).
     *
     * GET /api/search/global?q=...&limit=...
     */
    public function global(): void
    {
        $query = trim((string) ($_GET['q'] ?? ''));
        $limit = $this->parseLimit($_GET['limit'] ?? null);

        if ($query === '') {
            $this->sendJson([
                'query'   => '',
                'results' => [],
            ]);
            return;
        }

        /** @var list<array{
         *     primary: string,
         *     secondary: list<?string>,
         *     payload: array{
         *         id: int,
         *         type: string,
         *         typeLabel: string,
         *         label: string,
         *         sublabel: string,
         *         meta: string,
         *         url: string
         *     }
         * }> $candidates
         */
        $candidates = [];

        foreach ($this->itemRepository->findAll(false, null, true) as $item) {
            $candidates[] = [
                'primary'   => $item->name,
                'secondary' => $item->searchableSecondaryTexts(),
                'payload'   => $this->formatItemResult($item),
            ];
        }

        foreach ($this->chestRepository->findAll(false) as $chest) {
            $candidates[] = [
                'primary'   => $chest->name,
                'secondary' => $chest->searchableSecondaryTexts(),
                'payload'   => $this->formatChestResult($chest),
            ];
        }

        $ranked = $this->smartSearch->rank(
            $candidates,
            $query,
            static fn (array $entry): string => $entry['primary'],
            static fn (array $entry): array => $entry['secondary'],
            $limit
        );

        $results = [];
        foreach ($ranked as $entry) {
            $results[] = $entry['payload'];
        }

        $this->sendJson([
            'query'   => $query,
            'results' => $results,
        ]);
    }

    /**
     * Intelligente Live-Suche speziell für Lagerplätze (Listenfilter & Combobox-Auswahl).
     *
     * GET /api/search/chests?q=...&limit=...&include_inactive=0|1
     */
    public function chests(): void
    {
        $query = trim((string) ($_GET['q'] ?? ''));
        $limit = $this->parseLimit($_GET['limit'] ?? null);
        $includeInactive = ((string) ($_GET['include_inactive'] ?? '0')) === '1';

        $chests = $this->chestRepository->findAll($includeInactive);
        $ranked = $this->smartSearch->rank(
            $chests,
            $query,
            static fn (Chest $chest): string => $chest->name,
            static fn (Chest $chest): array => $chest->searchableSecondaryTexts(),
            $limit
        );

        $results = [];
        foreach ($ranked as $chest) {
            $results[] = $this->formatChestResult($chest);
        }

        $this->sendJson([
            'query'   => $query,
            'results' => $results,
        ]);
    }

    /**
     * Intelligente Live-Suche speziell für Items (Listenfilter & Combobox-Auswahl).
     *
     * GET /api/search/items?q=...&limit=...&include_inactive=0|1
     */
    public function items(): void
    {
        $query = trim((string) ($_GET['q'] ?? ''));
        $limit = $this->parseLimit($_GET['limit'] ?? null);
        $includeInactive = ((string) ($_GET['include_inactive'] ?? '0')) === '1';

        $items = $this->itemRepository->findAll($includeInactive, null, true);
        $ranked = $this->smartSearch->rank(
            $items,
            $query,
            static fn (Item $item): string => $item->name,
            static fn (Item $item): array => $item->searchableSecondaryTexts(),
            $limit
        );

        $results = [];
        foreach ($ranked as $item) {
            $results[] = $this->formatItemResult($item);
        }

        $this->sendJson([
            'query'   => $query,
            'results' => $results,
        ]);
    }

    /**
     * Formatiert einen Lagerplatz für das einheitliche Such-Dropdown-Schema.
     *
     * @return array{
     *     id: int,
     *     type: string,
     *     typeLabel: string,
     *     label: string,
     *     sublabel: string,
     *     meta: string,
     *     url: string
     * }
     */
    private function formatChestResult(Chest $chest): array
    {
        $parts = [];
        if ($chest->code !== null) {
            $parts[] = '[' . $chest->code . ']';
        }
        if ($chest->location !== null) {
            $parts[] = $chest->location;
        }
        $parts[] = $chest->typeSummary();
        $parts[] = sprintf('%d/%d Slots', $chest->usedSlots, $chest->slotCapacity);

        return [
            'id'        => $chest->id,
            'type'      => 'chest',
            'typeLabel' => 'Lagerplatz',
            'label'     => $chest->name,
            'sublabel'  => implode(' · ', $parts),
            'meta'      => number_format($chest->totalUnits, 0, ',', '.') . ' Stk.',
            'url'       => $this->view->url('/chests') . '?q=' . rawurlencode($chest->name),
        ];
    }

    /**
     * Formatiert ein Item inklusive Fundort-Zusammenfassung für das Such-Dropdown-Schema.
     *
     * @return array{
     *     id: int,
     *     type: string,
     *     typeLabel: string,
     *     label: string,
     *     sublabel: string,
     *     meta: string,
     *     url: string
     * }
     */
    private function formatItemResult(Item $item): array
    {
        $locationSummary = $item->locationsSummary(3);
        $stockInfo = $locationSummary !== ''
            ? 'Liegt in: ' . $locationSummary
            : 'Nicht auf Lager';

        return [
            'id'        => $item->id,
            'type'      => 'item',
            'typeLabel' => 'Item',
            'label'     => $item->name,
            'sublabel'  => $item->category->label() . ' · ' . $stockInfo,
            'meta'      => number_format($item->totalQty, 0, ',', '.') . ' Stk.',
            'url'       => $this->view->url('/items') . '?q=' . rawurlencode($item->name),
        ];
    }

    /**
     * Liest und begrenzt den optionalen `limit`-Parameter sicher.
     */
    private function parseLimit(mixed $raw): int
    {
        if (!is_scalar($raw)) {
            return self::DEFAULT_LIMIT;
        }

        $parsed = (int) $raw;
        if ($parsed <= 0) {
            return self::DEFAULT_LIMIT;
        }

        return min(self::MAX_LIMIT, $parsed);
    }

    /**
     * Sendet eine UTF-8-JSON-Antwort mit deaktiviertem Caching.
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
}