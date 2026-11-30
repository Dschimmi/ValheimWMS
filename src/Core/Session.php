<?php

declare(strict_types=1);

namespace ValheimWms\Core;

use RuntimeException;

/**
 * Kapselt PHP-Sessions, Einmal-Flash-Messages (PRG) und CSRF-Schutz.
 *
 * Isoliert das Session-Cookie über eigenen Namen und App-Pfad, um Kollisionen
 * mit anderen lokalen Projekten unter `localhost` zu verhindern.
 */
final class Session
{
    private const SESSION_NAME = 'VALHEIM_WMS_SID';
    private const CSRF_KEY = '_valheim_wms_csrf_token';
    private const FLASH_KEY = '_valheim_wms_flash';

    private readonly string $cookiePath;

    /**
     * @param string $baseUrl Erkannte Basis-URL der Anwendung (z. B. '/valheim' oder '')
     */
    public function __construct(string $baseUrl = '')
    {
        $normalized = str_replace('\\', '/', $baseUrl);
        $trimmed = trim($normalized, '/');
        $this->cookiePath = $trimmed === '' ? '/' : '/' . $trimmed . '/';
    }

    /**
     * Startet die PHP-Session mit sicheren Cookie-Parametern, sofern noch nicht aktiv.
     *
     * @throws RuntimeException Wenn bereits HTTP-Header gesendet wurden.
     */
    public function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        if (headers_sent($file, $line)) {
            throw new RuntimeException(
                sprintf('Session kann nicht gestartet werden: Header wurden bereits in %s:%d gesendet.', $file, $line)
            );
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');

        session_name(self::SESSION_NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => $this->cookiePath,
            'domain'   => '',
            'secure'   => $this->isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
    }

    /**
     * Liefert den aktuellen CSRF-Token der Session und erzeugt bei Bedarf einen neuen.
     */
    public function getCsrfToken(): string
    {
        $this->start();

        if (!isset($_SESSION[self::CSRF_KEY]) || !is_string($_SESSION[self::CSRF_KEY]) || $_SESSION[self::CSRF_KEY] === '') {
            $_SESSION[self::CSRF_KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::CSRF_KEY];
    }

    /**
     * Prüft einen übermittelten CSRF-Token timing-sicher gegen die aktuelle Session.
     */
    public function validateCsrfToken(?string $token): bool
    {
        $this->start();

        if ($token === null || $token === '') {
            return false;
        }

        $stored = $_SESSION[self::CSRF_KEY] ?? null;
        if (!is_string($stored) || $stored === '') {
            return false;
        }

        return hash_equals($stored, $token);
    }

    /**
     * Hinterlegt eine einmalige Statusmeldung für den nächsten Seitenaufruf (PRG-Pattern).
     *
     * @param string $type Erwartet 'success', 'warning', 'error' oder 'info'
     */
    public function setFlash(string $type, string $message): void
    {
        $this->start();

        $normalizedType = match ($type) {
            'success', 'warning', 'error', 'info' => $type,
            default                               => 'info',
        };

        $_SESSION[self::FLASH_KEY] = [
            'type'    => $normalizedType,
            'message' => $message,
        ];
    }

    /**
     * Liest eine vorhandene Flash-Message aus und entfernt sie sofort aus der Session.
     *
     * @return array{type: string, message: string}|null
     */
    public function consumeFlash(): ?array
    {
        $this->start();

        if (!isset($_SESSION[self::FLASH_KEY]) || !is_array($_SESSION[self::FLASH_KEY])) {
            return null;
        }

        $raw = $_SESSION[self::FLASH_KEY];
        unset($_SESSION[self::FLASH_KEY]);

        if (!isset($raw['type'], $raw['message']) || !is_string($raw['type']) || !is_string($raw['message'])) {
            return null;
        }

        return [
            'type'    => $raw['type'],
            'message' => $raw['message'],
        ];
    }

    /**
     * Erkennt, ob die aktuelle Anfrage über HTTPS läuft.
     */
    private function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }

        return (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }
}