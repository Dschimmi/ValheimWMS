<?php

declare(strict_types=1);

namespace ValheimWms\Core;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Template-Renderer und View-Helper für Valheim WMS.
 *
 * Kapselt Template-Einbindung, Layout-Wrapping, XSS-sicheres Escaping
 * sowie dynamische URL- und Asset-Pfade.
 */
final class View
{
    private readonly string $templateDir;
    private readonly string $baseUrl;
    private readonly string $appName;
    private readonly string $appVersion;

    private string $currentRoute = '/';

    public function __construct(
        string $templateDir,
        string $baseUrl,
        string $appName = 'Valheim WMS',
        string $appVersion = '0.1.0'
    ) {
        $this->templateDir = rtrim($templateDir, '/\\');
        $this->baseUrl = self::normalizeBaseUrl($baseUrl);
        $this->appName = $appName;
        $this->appVersion = $appVersion;
    }

    /**
     * Ermittelt die Basis-URL aus der Konfiguration oder automatisch aus SCRIPT_NAME.
     *
     * Beispiele:
     * - SCRIPT_NAME = '/valheim/index.php'          -> '/valheim'
     * - SCRIPT_NAME = '/sitebase/valheim/index.php' -> '/sitebase/valheim'
     * - SCRIPT_NAME = '/index.php'                  -> ''
     */
    public static function detectBaseUrl(?string $configuredBaseUrl = null): string
    {
        if ($configuredBaseUrl !== null) {
            return self::normalizeBaseUrl($configuredBaseUrl);
        }

        $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
        if ($scriptName === '') {
            return '';
        }

        $scriptDir = str_replace('\\', '/', dirname($scriptName));

        return self::normalizeBaseUrl($scriptDir);
    }

    /**
     * Setzt die aktuell aufgelöste Route (für aktive Menü-Hervorhebung).
     */
    public function setCurrentRoute(string $route): void
    {
        $trimmed = trim($route, '/');
        $this->currentRoute = $trimmed === '' ? '/' : '/' . $trimmed;
    }

    /**
     * Prüft, ob ein Navigationspfad zur aktuellen Route passt.
     */
    public function isActive(string $routePrefix): bool
    {
        $trimmed = trim($routePrefix, '/');
        $normalized = $trimmed === '' ? '/' : '/' . $trimmed;

        if ($normalized === '/') {
            return $this->currentRoute === '/';
        }

        return $this->currentRoute === $normalized
            || str_starts_with($this->currentRoute, $normalized . '/');
    }

    /**
     * Rendert ein Template optional innerhalb eines Basis-Layouts und gibt das HTML zurück.
     *
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = [], ?string $layout = 'layout'): string
    {
        $templatePath = $this->resolveTemplatePath($template);
        $content = $this->renderFile($templatePath, $data);

        if ($layout === null) {
            return $content;
        }

        $layoutPath = $this->resolveTemplatePath($layout);
        $layoutData = $data;
        $layoutData['content'] = $content;

        return $this->renderFile($layoutPath, $layoutData);
    }

    /**
     * Sendet den HTTP-Statuscode und gibt das gerenderte Template direkt aus.
     *
     * @param array<string, mixed> $data
     */
    public function renderResponse(
        string $template,
        array $data = [],
        int $statusCode = 200,
        ?string $layout = 'layout'
    ): void {
        http_response_code($statusCode);
        header('Content-Type: text/html; charset=UTF-8');
        echo $this->render($template, $data, $layout);
    }

    /**
     * Escapet Ausgaben zuverlässig gegen XSS (HTML5 / UTF-8).
     */
    public function e(string|int|float|null $value): string
    {
        return htmlspecialchars(
            (string) ($value ?? ''),
            ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,
            'UTF-8'
        );
    }

    /**
     * Erzeugt eine vollständige Anwendungs-URL inklusive erkannter Base-URL.
     */
    public function url(string $path = '/'): string
    {
        $normalizedPath = '/' . ltrim($path, '/');

        if ($this->baseUrl === '') {
            return $normalizedPath;
        }

        return $normalizedPath === '/'
            ? $this->baseUrl . '/'
            : $this->baseUrl . $normalizedPath;
    }

    /**
     * Erzeugt eine URL zu einer statischen Datei im Ordner `assets/`.
     */
    public function asset(string $path): string
    {
        $normalizedPath = ltrim($path, '/');

        return ($this->baseUrl === '' ? '' : $this->baseUrl) . '/assets/' . $normalizedPath;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public function getAppName(): string
    {
        return $this->appName;
    }

    public function getAppVersion(): string
    {
        return $this->appVersion;
    }

    /**
     * Normalisiert eine Basis-URL auf '' (Root) oder '/pfad' ohne abschließenden Slash.
     */
    private static function normalizeBaseUrl(string $baseUrl): string
    {
        $normalized = str_replace('\\', '/', $baseUrl);
        $trimmed = trim($normalized, '/');

        return $trimmed === '' ? '' : '/' . $trimmed;
    }

    /**
     * Löst einen Template-Namen (z. B. 'dashboard/index') sicher in einen Dateipfad auf.
     *
     * @throws InvalidArgumentException Bei ungültigen Pfadangaben (Path Traversal).
     * @throws RuntimeException         Wenn die Template-Datei nicht existiert.
     */
    private function resolveTemplatePath(string $template): string
    {
        $normalized = ltrim(str_replace('\\', '/', $template), '/');
        if ($normalized === '' || str_contains($normalized, '..')) {
            throw new InvalidArgumentException(
                sprintf('Ungültiger Template-Pfad: "%s".', $template)
            );
        }

        if (!str_ends_with($normalized, '.php')) {
            $normalized .= '.php';
        }

        $fullPath = $this->templateDir
            . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $normalized);

        if (!is_file($fullPath)) {
            throw new RuntimeException(
                sprintf('Template-Datei nicht gefunden: "%s".', $fullPath)
            );
        }

        return $fullPath;
    }

    /**
     * Führt eine Template-Datei isoliert in einem Output-Buffer aus.
     *
     * @param array<string, mixed> $data
     */
    private function renderFile(string $filePath, array $data): string
    {
        $view = $this;

        ob_start();
        try {
            (static function (string $__file, array $__data, self $view): void {
                extract($__data, EXTR_SKIP);
                require $__file;
            })($filePath, $data, $view);

            return (string) ob_get_clean();
        } catch (Throwable $e) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            throw $e;
        }
    }
}