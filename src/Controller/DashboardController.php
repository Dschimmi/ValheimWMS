<?php

declare(strict_types=1);

namespace ValheimWms\Controller;

use Throwable;
use ValheimWms\Core\Database;
use ValheimWms\Core\View;

/**
 * Controller für die Startseite (Dashboard & System-Status).
 */
final class DashboardController
{
    /**
     * Erwartete Datenbankobjekte aus `database/schema.sql`.
     *
     * @var array<string, 'BASE TABLE'|'VIEW'>
     */
    private const EXPECTED_SCHEMA = [
        'chests'              => 'BASE TABLE',
        'items'               => 'BASE TABLE',
        'item_storage_limits' => 'BASE TABLE',
        'bookings'            => 'BASE TABLE',
        'booking_entries'     => 'BASE TABLE',
        'chest_stocks'        => 'BASE TABLE',
        'crafting_stations'   => 'BASE TABLE',
        'recipes'             => 'BASE TABLE',
        'recipe_ingredients'  => 'BASE TABLE',
        'v_chest_stock'       => 'VIEW',
        'v_item_total_stock'  => 'VIEW',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly View $view,
        private readonly bool $debug = false
    ) {
    }

    /**
     * Rendert das Dashboard inklusive Live-Datenbankprüfung und Kennzahlen.
     */
    public function index(): void
    {
        $dbStatus = $this->collectDatabaseStatus();

        $environment = [
            'phpVersion' => PHP_VERSION,
            'baseUrl'    => $this->view->getBaseUrl() === '' ? '/' : $this->view->getBaseUrl(),
            'scriptName' => (string) ($_SERVER['SCRIPT_NAME'] ?? ''),
            'requestUri' => (string) ($_SERVER['REQUEST_URI'] ?? ''),
            'serverTime' => date('d.m.Y H:i:s'),
        ];

        $this->view->renderResponse('dashboard/index', [
            'pageTitle'   => 'Dashboard',
            'dbStatus'    => $dbStatus,
            'environment' => $environment,
        ]);
    }

    /**
     * Prüft die Datenbankverbindung, das Schema und liest die Basis-Kennzahlen aus.
     *
     * @return array{
     *     connected: bool,
     *     databaseName: string,
     *     serverVersion: ?string,
     *     error: ?string,
     *     schemaComplete: bool,
     *     schemaObjects: list<array{
     *         name: string,
     *         expectedType: string,
     *         actualType: ?string,
     *         ok: bool
     *     }>,
     *     stats: array{
     *         chests: int,
     *         items: int,
     *         bookings: int,
     *         recipes: int,
     *         stations: int,
     *         totalUnits: int
     *     }
     * }
     */
    private function collectDatabaseStatus(): array
    {
        $databaseName = $this->db->getDatabaseName();

        $stats = [
            'chests'     => 0,
            'items'      => 0,
            'bookings'   => 0,
            'recipes'    => 0,
            'stations'   => 0,
            'totalUnits' => 0,
        ];

        try {
            $serverVersion = $this->db->getServerVersion();

            $rows = $this->db->fetchAll(
                'SELECT `TABLE_NAME` AS `table_name`, `TABLE_TYPE` AS `table_type`
                 FROM `INFORMATION_SCHEMA`.`TABLES`
                 WHERE `TABLE_SCHEMA` = :schema
                 ORDER BY `TABLE_NAME` ASC',
                ['schema' => $databaseName]
            );

            /** @var array<string, string> $existingObjects */
            $existingObjects = [];
            foreach ($rows as $row) {
                $existingObjects[(string) $row['table_name']] = (string) $row['table_type'];
            }

            $schemaObjects = [];
            $schemaComplete = true;

            foreach (self::EXPECTED_SCHEMA as $name => $expectedType) {
                $actualType = $existingObjects[$name] ?? null;
                $isOk = ($actualType === $expectedType);
                if (!$isOk) {
                    $schemaComplete = false;
                }

                $schemaObjects[] = [
                    'name'         => $name,
                    'expectedType' => $expectedType,
                    'actualType'   => $actualType,
                    'ok'           => $isOk,
                ];
            }

            if ($schemaComplete) {
                $stats['chests'] = (int) $this->db->fetchColumn(
                    'SELECT COUNT(*) FROM `chests` WHERE `is_active` = 1'
                );
                $stats['items'] = (int) $this->db->fetchColumn(
                    'SELECT COUNT(*) FROM `items` WHERE `is_active` = 1'
                );
                $stats['bookings'] = (int) $this->db->fetchColumn(
                    'SELECT COUNT(*) FROM `bookings`'
                );
                $stats['recipes'] = (int) $this->db->fetchColumn(
                    'SELECT COUNT(*) FROM `recipes` WHERE `is_active` = 1'
                );
                $stats['stations'] = (int) $this->db->fetchColumn(
                    'SELECT COUNT(*) FROM `crafting_stations`'
                );
                $stats['totalUnits'] = (int) $this->db->fetchColumn(
                    'SELECT COALESCE(SUM(`total_qty`), 0) FROM `v_item_total_stock`'
                );
            }

            return [
                'connected'      => true,
                'databaseName'   => $databaseName,
                'serverVersion'  => $serverVersion,
                'error'          => null,
                'schemaComplete' => $schemaComplete,
                'schemaObjects'  => $schemaObjects,
                'stats'          => $stats,
            ];
        } catch (Throwable $e) {
            return [
                'connected'      => false,
                'databaseName'   => $databaseName,
                'serverVersion'  => null,
                'error'          => $this->debug
                    ? $e->getMessage()
                    : 'Verbindung zur Datenbank fehlgeschlagen.',
                'schemaComplete' => false,
                'schemaObjects'  => [],
                'stats'          => $stats,
            ];
        }
    }
}