<?php

declare(strict_types=1);

namespace ValheimWms\Core;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Schlanker, typsicherer OOP-HTTP-Client auf Basis von PHP-cURL
 * für den Stammdaten-Importer (ADR-0005).
 */
final class HttpClient
{
    private const FALLBACK_CA_PATHS = [
        'C:/xampp/apache/bin/curl-ca-bundle.crt',
        'C:/xampp/php/extras/ssl/cacert.pem',
    ];

    public function __construct(
        private readonly int $timeoutSeconds = 25,
        private readonly int $connectTimeoutSeconds = 10,
        private readonly string $userAgent = 'ValheimWMS/0.7.0 (local-xampp)'
    ) {
    }

    /**
     * Führt einen HTTP-GET-Request aus und gibt den Antwort-Body als String zurück.
     *
     * @param list<string> $headers Optionale zusätzliche HTTP-Header (z. B. 'Accept: application/json')
     *
     * @throws InvalidArgumentException Bei ungültiger URL.
     * @throws RuntimeException         Bei fehlender cURL-Extension, Netzwerkfehler oder HTTP-Status != 2xx.
     */
    public function get(string $url, array $headers = []): string
    {
        if (!extension_loaded('curl')) {
            throw new RuntimeException('Die PHP-Erweiterung "curl" ist nicht aktiviert.');
        }

        $trimmedUrl = trim($url);
        if (!str_starts_with($trimmedUrl, 'https://') && !str_starts_with($trimmedUrl, 'http://')) {
            throw new InvalidArgumentException(
                sprintf('Ungültige HTTP(S)-URL: "%s".', $trimmedUrl)
            );
        }

        $ch = curl_init($trimmedUrl);
        if ($ch === false) {
            throw new RuntimeException(sprintf('cURL konnte für "%s" nicht initialisiert werden.', $trimmedUrl));
        }

        try {
            $options = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_CONNECTTIMEOUT => max(1, $this->connectTimeoutSeconds),
                CURLOPT_TIMEOUT        => max(1, $this->timeoutSeconds),
                CURLOPT_ENCODING       => '',
                CURLOPT_USERAGENT      => $this->userAgent,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ];

            if ($headers !== []) {
                $options[CURLOPT_HTTPHEADER] = array_values($headers);
            }

            // Portabler CA-Bundle-Fallback, falls curl.cainfo auf einem System nicht in php.ini gesetzt ist
            $configuredCa = trim((string) ini_get('curl.cainfo'));
            if ($configuredCa === '') {
                foreach (self::FALLBACK_CA_PATHS as $caPath) {
                    if (is_file($caPath)) {
                        $options[CURLOPT_CAINFO] = $caPath;
                        break;
                    }
                }
            }

            curl_setopt_array($ch, $options);

            $body = curl_exec($ch);
            $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = curl_errno($ch);
            $error = curl_error($ch);

            if ($errno !== 0 || !is_string($body)) {
                throw new RuntimeException(
                    sprintf('HTTP-Abruf von "%s" fehlgeschlagen (cURL #%d): %s', $trimmedUrl, $errno, $error)
                );
            }

            if ($statusCode < 200 || $statusCode >= 300) {
                throw new RuntimeException(
                    sprintf('HTTP-Abruf von "%s" lieferte Statuscode %d.', $trimmedUrl, $statusCode)
                );
            }

            return $body;
        } finally {
            curl_close($ch);
        }
    }

    /**
     * Führt einen HTTP-GET-Request aus und dekodiert die JSON-Antwort als assoziatives Array.
     *
     * @param list<string> $headers
     * @return array<string, mixed>
     *
     * @throws RuntimeException Bei Netzwerk-, HTTP- oder JSON-Dekodierungsfehlern.
     */
    public function getJson(string $url, array $headers = []): array
    {
        $requestHeaders = array_merge(['Accept: application/json'], $headers);
        $rawBody = $this->get($url, $requestHeaders);

        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(
                sprintf('Ungültige JSON-Antwort von "%s": %s', $url, $e->getMessage()),
                (int) $e->getCode(),
                $e
            );
        }

        if (!is_array($decoded)) {
            throw new RuntimeException(
                sprintf('JSON-Antwort von "%s" ist kein Objekt/Array.', $url)
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}