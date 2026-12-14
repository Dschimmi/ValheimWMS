<?php

declare(strict_types=1);

/**
 * Zentrale Anwendungskonfiguration für Valheim WMS.
 *
 * Lokale Überschreibungen (z. B. abweichende DB-Zugangsdaten oder Debug-Flags)
 * können in der Git-ignorierten Datei `config/local.php` hinterlegt werden.
 * Diese muss lediglich ein Array mit den zu überschreibenden Schlüsseln zurückgeben.
 *
 * @return array{
 *     app: array{
 *         name: string,
 *         version: string,
 *         timezone: string,
 *         debug: bool,
 *         base_url: ?string
 *     },
 *     db: array{
 *         host: string,
 *         port: int,
 *         database: string,
 *         username: string,
 *         password: string,
 *         charset: string
 *     }
 * }
 */

$config = [
    'app' => [
        'name'     => 'Valheim WMS',
        'version'  => '0.7.3.5  ',
        'timezone' => 'Europe/Berlin',
        'debug'    => true,
        // null = automatische Erkennung (funktioniert für /valheim und /sitebase/valheim)
        'base_url' => null,
    ],
    'db' => [
        // 127.0.0.1 statt 'localhost' vermeidet unter Windows/XAMPP IPv6-Resolve-Verzögerungen
        'host'     => '127.0.0.1',
        'port'     => 3306,
        'database' => 'valheim_wms',
        'username' => 'root',
        'password' => '',
        'charset'  => 'utf8mb4',
    ],
];

$localConfigPath = __DIR__ . '/local.php';
if (is_file($localConfigPath)) {
    $localConfig = require $localConfigPath;
    if (is_array($localConfig)) {
        $config = array_replace_recursive($config, $localConfig);
    }
}

return $config;