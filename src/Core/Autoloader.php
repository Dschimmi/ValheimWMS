<?php

declare(strict_types=1);

namespace ValheimWms\Core;

use InvalidArgumentException;

/**
 * PSR-4-kompatibler Autoloader für Valheim WMS.
 *
 * Bildet Namespace-Präfixe (z. B. `ValheimWms\`) auf Basisverzeichnisse ab
 * und lädt angeforderte Klassen, Interfaces, Traits und Enums automatisch.
 */
final class Autoloader
{
    /**
     * Zuordnung von Namespace-Präfixen zu ihren Basisverzeichnissen.
     *
     * @var array<string, list<string>>
     */
    private array $prefixes = [];

    private bool $registered = false;

    /**
     * Fügt eine Zuordnung zwischen Namespace-Präfix und Basisverzeichnis hinzu.
     *
     * @param string $prefix  Namespace-Präfix (z. B. 'ValheimWms\\')
     * @param string $baseDir Absoluter Pfad zum Quellverzeichnis (z. B. __DIR__ . '/..')
     *
     * @throws InvalidArgumentException Wenn das Präfix leer ist.
     */
    public function addNamespace(string $prefix, string $baseDir): self
    {
        $trimmedPrefix = trim($prefix, '\\');
        if ($trimmedPrefix === '') {
            throw new InvalidArgumentException('Das Namespace-Präfix darf nicht leer sein.');
        }

        $normalizedPrefix = $trimmedPrefix . '\\';
        $normalizedDir = rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR;

        if (!isset($this->prefixes[$normalizedPrefix])) {
            $this->prefixes[$normalizedPrefix] = [];
        }

        if (!in_array($normalizedDir, $this->prefixes[$normalizedPrefix], true)) {
            $this->prefixes[$normalizedPrefix][] = $normalizedDir;
        }

        return $this;
    }

    /**
     * Registriert den Autoloader im PHP-SPL-Autoload-Stack.
     */
    public function register(): void
    {
        if ($this->registered) {
            return;
        }

        spl_autoload_register([$this, 'loadClass']);
        $this->registered = true;
    }

    /**
     * Lädt die zu einem vollqualifizierten Klassennamen gehörende Datei.
     */
    public function loadClass(string $class): void
    {
        foreach ($this->prefixes as $prefix => $baseDirs) {
            if (!str_starts_with($class, $prefix)) {
                continue;
            }

            $relativeClass = substr($class, strlen($prefix));
            $relativePath = str_replace('\\', DIRECTORY_SEPARATOR, $relativeClass) . '.php';

            foreach ($baseDirs as $baseDir) {
                $file = $baseDir . $relativePath;
                if (is_file($file)) {
                    require_once $file;
                    return;
                }
            }
        }
    }
}