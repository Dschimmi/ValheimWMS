<?php

declare(strict_types=1);

namespace ValheimWms\Core;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * Typsicherer PDO-Wrapper für MySQL/MariaDB.
 *
 * Kapselt Verbindungsaufbau, typsichere Parameterbindung und atomare
 * Datenbank-Transaktionen für die Kontoführung im Valheim WMS.
 */
final class Database
{
    private readonly string $host;
    private readonly int $port;
    private readonly string $database;
    private readonly string $username;
    private readonly string $password;
    private readonly string $charset;

    private ?PDO $pdo = null;

    /**
     * @param array{
     *     host: string,
     *     port: int,
     *     database: string,
     *     username: string,
     *     password: string,
     *     charset: string
     * } $config Datenbank-Konfigurationsabschnitt aus config/config.php
     */
    public function __construct(array $config)
    {
        $this->host = (string) $config['host'];
        $this->port = (int) $config['port'];
        $this->database = (string) $config['database'];
        $this->username = (string) $config['username'];
        $this->password = (string) $config['password'];
        $this->charset = (string) $config['charset'];
    }

    /**
     * Liefert die aktive PDO-Instanz und baut die Verbindung bei Bedarf auf.
     *
     * @throws RuntimeException Wenn keine Datenbankverbindung hergestellt werden kann.
     */
    public function getPdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $this->host,
            $this->port,
            $this->database,
            $this->charset
        );

        try {
            $this->pdo = new PDO($dsn, $this->username, $this->password, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
            ]);
        } catch (PDOException $e) {
            throw new RuntimeException(
                sprintf(
                    'Datenbankverbindung zu "%s" auf %s:%d fehlgeschlagen: %s',
                    $this->database,
                    $this->host,
                    $this->port,
                    $e->getMessage()
                ),
                (int) $e->getCode(),
                $e
            );
        }

        return $this->pdo;
    }

    /**
     * Führt eine vorbereitete SQL-Abfrage mit typsicherer Parameterbindung aus.
     *
     * Unterstützt sowohl positionale (`?`) als auch benannte (`:name` / `name`) Parameter.
     *
     * @param array<int|string, mixed> $params
     */
    public function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->getPdo()->prepare($sql);

        if ($params !== []) {
            $isList = array_is_list($params);
            foreach ($params as $key => $value) {
                $paramKey = $isList
                    ? ((int) $key) + 1
                    : (str_starts_with((string) $key, ':') ? (string) $key : ':' . (string) $key);

                $stmt->bindValue($paramKey, $value, $this->detectParamType($value));
            }
        }

        $stmt->execute();

        return $stmt;
    }

    /**
     * Liefert genau eine Ergebniszeile oder null.
     *
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->query($sql, $params)->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * Liefert alle Ergebniszeilen als Liste assoziativer Arrays.
     *
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->query($sql, $params)->fetchAll();

        return $rows;
    }

    /**
     * Liefert einen einzelnen Spaltenwert der ersten Ergebniszeile (oder false, wenn keine Zeile existiert).
     *
     * @param array<int|string, mixed> $params
     */
    public function fetchColumn(string $sql, array $params = [], int $column = 0): mixed
    {
        return $this->query($sql, $params)->fetchColumn($column);
    }

    /**
     * Führt eine schreibende Abfrage (INSERT, UPDATE, DELETE) aus und liefert die betroffene Zeilenanzahl.
     *
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        return $this->query($sql, $params)->rowCount();
    }

    /**
     * Liefert die zuletzt erzeugte AUTO_INCREMENT-ID als Integer.
     */
    public function lastInsertId(): int
    {
        return (int) $this->getPdo()->lastInsertId();
    }

    /**
     * Führt ein Callback atomar innerhalb einer Datenbank-Transaktion aus.
     *
     * Ist bereits eine äußere Transaktion aktiv, wird das Callback in deren Kontext
     * ausgeführt, ohne eine verschachtelte PDO-Transaktion zu starten.
     *
     * @template T
     * @param callable(self): T $callback
     * @return T
     *
     * @throws Throwable Rollback erfolgt automatisch, anschließend wird die Exception weitergereicht.
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->getPdo();
        $ownsTransaction = !$pdo->inTransaction();

        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }

        try {
            $result = $callback($this);

            if ($ownsTransaction) {
                $pdo->commit();
            }

            return $result;
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Liefert den konfigurierten Datenbanknamen (z. B. für Statusanzeigen).
     */
    public function getDatabaseName(): string
    {
        return $this->database;
    }

    /**
     * Liefert die Server-Version der verbundenen MySQL/MariaDB-Instanz.
     */
    public function getServerVersion(): string
    {
        return (string) $this->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION);
    }

    /**
     * Ermittelt den passenden PDO-Parametertyp anhand des PHP-Datentyps.
     */
    private function detectParamType(mixed $value): int
    {
        return match (true) {
            is_int($value)  => PDO::PARAM_INT,
            is_bool($value) => PDO::PARAM_BOOL,
            $value === null => PDO::PARAM_NULL,
            default         => PDO::PARAM_STR,
        };
    }
}