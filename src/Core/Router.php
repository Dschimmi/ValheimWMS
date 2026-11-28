<?php

declare(strict_types=1);

namespace ValheimWms\Core;

use Closure;
use InvalidArgumentException;

/**
 * Schlanker Front-Controller-Router für Valheim WMS.
 *
 * Unterstützt statische und parametrisierte Routen (z. B. `/chests/{id}`),
 * automatische Base-URL-Abtrennung sowie sauberes 404- und 405-Handling.
 */
final class Router
{
    private readonly string $baseUrl;

    /**
     * Registrierte Routen.
     *
     * @var list<array{
     *     method: string,
     *     pattern: string,
     *     regex: string,
     *     handler: Closure
     * }>
     */
    private array $routes = [];

    private ?Closure $notFoundHandler = null;
    private ?Closure $methodNotAllowedHandler = null;

    public function __construct(string $baseUrl = '')
    {
        $normalized = str_replace('\\', '/', $baseUrl);
        $trimmed = trim($normalized, '/');
        $this->baseUrl = $trimmed === '' ? '' : '/' . $trimmed;
    }

    /**
     * Registriert eine GET-Route (antwortet automatisch auch auf HEAD).
     */
    public function get(string $pattern, callable $handler): self
    {
        return $this->addRoute('GET', $pattern, $handler);
    }

    /**
     * Registriert eine POST-Route.
     */
    public function post(string $pattern, callable $handler): self
    {
        return $this->addRoute('POST', $pattern, $handler);
    }

    /**
     * Registriert eine Route für eine beliebige HTTP-Methode.
     */
    public function addRoute(string $method, string $pattern, callable $handler): self
    {
        $normalizedMethod = strtoupper(trim($method));
        if ($normalizedMethod === '') {
            throw new InvalidArgumentException('Die HTTP-Methode darf nicht leer sein.');
        }

        $normalizedPattern = $this->normalizePath($pattern);

        $this->routes[] = [
            'method'  => $normalizedMethod,
            'pattern' => $normalizedPattern,
            'regex'   => $this->compilePattern($normalizedPattern),
            'handler' => Closure::fromCallable($handler),
        ];

        return $this;
    }

    /**
     * Setzt einen benutzerdefinierten Handler für 404 Not Found.
     *
     * @param callable(string): void $handler Erhält den aufgelösten Pfad.
     */
    public function setNotFoundHandler(callable $handler): self
    {
        $this->notFoundHandler = Closure::fromCallable($handler);

        return $this;
    }

    /**
     * Setzt einen benutzerdefinierten Handler für 405 Method Not Allowed.
     *
     * @param callable(string, list<string>): void $handler Erhält Pfad und erlaubte Methoden.
     */
    public function setMethodNotAllowedHandler(callable $handler): self
    {
        $this->methodNotAllowedHandler = Closure::fromCallable($handler);

        return $this;
    }

    /**
     * Löst die aktuelle Anfrage auf und führt den passenden Routen-Handler aus.
     *
     * @param (callable(string): void)|null $onRouteResolved Optionales Callback mit dem normalisierten Pfad.
     */
    public function dispatch(string $method, string $requestUri, ?callable $onRouteResolved = null): void
    {
        $httpMethod = strtoupper(trim($method));
        $path = $this->resolvePath($requestUri);

        if ($onRouteResolved !== null) {
            $onRouteResolved($path);
        }

        /** @var list<string> $allowedMethods */
        $allowedMethods = [];

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $matches) !== 1) {
                continue;
            }

            $methodMatches = $route['method'] === $httpMethod
                || ($httpMethod === 'HEAD' && $route['method'] === 'GET');

            if ($methodMatches) {
                $params = [];
                foreach ($matches as $key => $value) {
                    if (is_string($key)) {
                        $params[$key] = rawurldecode($value);
                    }
                }

                ($route['handler'])($params);
                return;
            }

            if (!in_array($route['method'], $allowedMethods, true)) {
                $allowedMethods[] = $route['method'];
            }
        }

        if ($allowedMethods !== []) {
            $this->handleMethodNotAllowed($path, $allowedMethods);
            return;
        }

        $this->handleNotFound($path);
    }

    /**
     * Extrahiert den normalisierten Anwendungspfad aus REQUEST_URI (ohne Query-String und Base-URL).
     */
    public function resolvePath(string $requestUri): string
    {
        $rawPath = parse_url($requestUri, PHP_URL_PATH);
        $path = is_string($rawPath) && $rawPath !== '' ? $rawPath : '/';

        if ($this->baseUrl !== '') {
            $baseLen = strlen($this->baseUrl);
            $pathLower = strtolower($path);
            $baseLower = strtolower($this->baseUrl);

            if ($pathLower === $baseLower) {
                $path = '/';
            } elseif (str_starts_with($pathLower, $baseLower . '/')) {
                $path = substr($path, $baseLen);
            }
        }

        // Direkte Aufrufe über /index.php sauber auf '/' bzw. den Unterpfad normalisieren
        if (strtolower($path) === '/index.php') {
            $path = '/';
        } elseif (str_starts_with(strtolower($path), '/index.php/')) {
            $path = substr($path, 10);
        }

        return $this->normalizePath($path);
    }

    /**
     * Normalisiert einen Pfad auf '/' oder '/segment/untersegment' ohne abschließenden Slash.
     */
    private function normalizePath(string $path): string
    {
        $trimmed = trim($path, '/');

        return $trimmed === '' ? '/' : '/' . $trimmed;
    }

    /**
     * Wandelt ein Routen-Muster (z. B. '/chests/{id}') in einen verankerten Regex um.
     */
    private function compilePattern(string $pattern): string
    {
        $regex = preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)\}|([^{}]+)/',
            static function (array $matches): string {
                if ($matches[1] !== '') {
                    return '(?P<' . $matches[1] . '>[^/]+)';
                }

                return preg_quote($matches[2], '#');
            },
            $pattern
        );

        if ($regex === null) {
            throw new InvalidArgumentException(
                sprintf('Ungültiges Routen-Muster: "%s".', $pattern)
            );
        }

        return '#^' . $regex . '$#';
    }

    private function handleNotFound(string $path): void
    {
        if ($this->notFoundHandler !== null) {
            ($this->notFoundHandler)($path);
            return;
        }

        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo '404 Not Found: ' . $path;
    }

    /**
     * @param list<string> $allowedMethods
     */
    private function handleMethodNotAllowed(string $path, array $allowedMethods): void
    {
        header('Allow: ' . implode(', ', $allowedMethods));

        if ($this->methodNotAllowedHandler !== null) {
            ($this->methodNotAllowedHandler)($path, $allowedMethods);
            return;
        }

        http_response_code(405);
        header('Content-Type: text/plain; charset=UTF-8');
        echo '405 Method Not Allowed: ' . $path;
    }
}