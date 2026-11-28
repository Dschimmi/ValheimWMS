# ADR-0001: Grundarchitektur, Kontoführung und Sicherheitskonzept

* **Status:** Akzeptiert
* **Datum:** 2026-11-28
* **Meilenstein:** `v0.1.0`
* **Projekt:** Valheim WMS (`C:\xampp\htdocs\sitebase\valheim`)

---

## 1. Kontext

Für das Spiel *Valheim* wird eine lokale Webanwendung zur Lagerverwaltung benötigt, um den Überblick über Lagerkisten, deren Inhalte, den summierten Gesamtbestand pro Item sowie herstellbare Rezepte (Kochen, Met, Waffen, Rüstungen, Bauen) zu behalten.

Die Anwendung läuft lokal auf einer XAMPP-Umgebung (Apache 2.4, MariaDB/MySQL, PHP 8.2.12), wird über GitHub versioniert und soll langfristig wartbar, erweiterbar und sicher strukturiert sein.

---

## 2. Architekturentscheidungen

### 2.1 Natives OOP-PHP 8.2 ohne externes Framework
* **Entscheidung:** Die Anwendung wird in reinem, strikt typisiertem OOP-PHP 8.2 (`declare(strict_types=1)`) mit eigenem PSR-4-Autoloader (`ValheimWms\`) umgesetzt.
* **Struktur:** Klare Schichten- und MVC-Trennung:
  * `src/Core/` – Infrastruktur (`Autoloader`, `Database`, `View`, `Router`)
  * `src/Controller/` – HTTP-Steuerung
  * `src/Model/`, `src/Repository/`, `src/Service/` – Fachlogik und Persistenz (ab `v0.2.0`)
  * `templates/<controller>/<action>.php` – 1:1-Zuordnung der Views zu Controllern; globale Templates (`layout.php`) direkt im `templates/`-Root.
* **Dependency Injection:** Core-Komponenten (`Database`, `View`) werden explizit per Konstruktor injiziert statt über globale Singletons.

### 2.2 Kontoführung: Persistierte Saldentabelle + Buchungsjournal (Hybrid-Modell)
* **Entscheidung:** Die Lagerhaltung kombiniert das klassische ERP-Muster aus **persistierter Saldentabelle** (`chest_stocks`) für performante Bestandsabfragen und **unveränderlichem Buchungsjournal** (`bookings` + `booking_entries`) für Nachvollziehbarkeit und Kontoauszüge.
* **Persistierte Saldentabelle (`chest_stocks`):**
  * Speichert den aktuellen Ist-Bestand pro Kiste und Item (`PRIMARY KEY (chest_id, item_id)`).
  * `quantity INT UNSIGNED NOT NULL DEFAULT 0` verhindert negative Kistenbestände bereits auf Datenbank-Ebene.
  * `last_inventory_at` protokolliert den letzten bestätigten Inventurzeitpunkt ohne Journal-Scan.
  * Ein Covering-Index (`idx_chest_stocks_item_qty (item_id, quantity)`) ermöglicht schnelle Gesamtbestands-Summierungen über wenige aktive Kistenzeilen statt über die gesamte Buchungshistorie.
* **Unveränderliches Buchungsjournal (`bookings` + `booking_entries`):**
  * `ZUGANG` (`+X` auf Kiste A)
  * `ABGANG` (`-X` auf Kiste A mit Prüfung gegen Unterdeckung)
  * `UMBUCHUNG` (atomare Transaktion mit `-X` auf Kiste A und `+X` auf Kiste B unter derselben `booking_id`)
  * `INVENTUR` (Soll-Ist-Abgleich mit automatischer Delta-Berechnung sowie Protokollierung von `expected_qty` und `counted_qty`, auch bei Delta `0`)
  * `CRAFTING` (im ENUM vorbereitet)
* **Konsistenzgarantie (Single Point of Write):** Bestandsänderungen erfolgen ausschließlich über den `InventoryService` innerhalb von `Database::transaction()`. Die betroffene Zeile in `chest_stocks` wird per `SELECT ... FOR UPDATE` gesperrt, aktualisiert und **in derselben atomaren Transaktion** in `bookings` und `booking_entries` protokolliert.
* **Leseschicht (Views):** `v_chest_stock` (Kisteninhalt inkl. `last_inventory_at`) und `v_item_total_stock` (Gesamtbestand inkl. `chest_count`) lesen direkt aus `chest_stocks` statt das Buchungsjournal aufzusummieren.

### 2.3 Datenbankzugriff über typsicheres PDO
* **Entscheidung:** Alle Datenbankzugriffe laufen über `ValheimWms\Core\Database` mit nativen Prepared Statements (`PDO::ATTR_EMULATE_PREPARES => false`, `PDO::ATTR_STRINGIFY_FETCHES => false`) und expliziter Datentyp-Bindung (`bindValue()`).
* **Transaktionssicherheit:** Mehrschrittige Buchungen laufen über `Database::transaction()` mit Unterstützung für verschachtelte Aufrufe.
* **Lokaler Host:** Standardverbindung über `127.0.0.1` statt `localhost`, um IPv6-Auflösungsverzögerungen unter Windows/XAMPP zu vermeiden.

### 2.4 Rezeptmodellierung und Umgang mit Bonusprodukten
* **Entscheidung:** Rezepte (`recipes` + `recipe_ingredients`) speichern Station, Stationslevel, Zutaten sowie optional ein Ausgabe-Item (`output_item_id` nullable für Bauwerke ohne Inventar-Item) mit Basis-Ertrag (`output_quantity`).
* **Bewusste Abgrenzung:** Da in *Valheim* je nach Skill-Level zufällige Bonusprodukte entstehen können, wird eine automatische Crafting-Verbuchung nicht blind erzwungen. Ob und wie eine manuell bestätigte Crafting-Buchung umgesetzt wird, wird im Rahmen von `v0.4.0` entschieden.

### 2.5 Sicherheit, CSP, Offline-Fähigkeit und Routing
* **Konfiguration & GitHub-Schutz:** Standardkonfiguration liegt in `config/config.php` (im Repository); lokale Zugangsdaten und Überschreibungen liegen ausschließlich in `config/local.php` (via `.gitignore` ausgeschlossen).
* **Apache-Zugriffsschutz:** `.htaccess` blockiert direkten HTTP-Zugriff auf interne Verzeichnisse (`config/`, `database/`, `src/`, `templates/`, `logs/`, `backups/`) case-insensitive (`[NC]` für Windows) sowie Dotfiles und `.sql`/`.log`-Dateien mit HTTP 403 und deaktiviert Directory-Listing (`Options -Indexes`).
* **Portables Routing:** Verzicht auf festes `RewriteBase` in `.htaccess` kombiniert mit automatischer Base-URL-Erkennung (`View::detectBaseUrl()`). Die Anwendung läuft unverändert unter `/valheim`, `/sitebase/valheim` oder einem eigenen vHost.
* **Strikte CSP & Frontend:** Alle Seiten liefern eine strikte `Content-Security-Policy` (`default-src 'self'; style-src 'self'; script-src 'self'; object-src 'none'; frame-ancestors 'none'`) ohne Inline-Styles oder Inline-Events. Das Styling erfolgt komplett offline über `assets/css/style.css` unter Beachtung von WCAG-2.1-AA-Kontrasten und semantischen ARIA-Landmarks.

---

## 3. Konsequenzen

### Positiv
* Konstant schnelle Bestandsabfragen und Summierungen unabhängig von der Größe der Buchungshistorie.
* Vollständige Nachvollziehbarkeit jeder Lagerbewegung (Kontoauszug pro Kiste und Item) inklusive optionaler Revisionsprüfung (`chest_stocks.quantity === SUM(booking_entries.quantity_delta)`).
* Datenbankseitiger Schutz gegen negative Kistenbestände (`INT UNSIGNED`) und Race-Condition-Sicherheit über `SELECT ... FOR UPDATE`.
* Saubere Trennung von Geheimnissen (`config/local.php`) und öffentlichem Repository-Code sowie vollständige Offline-Fähigkeit.

### Zu beachten
* Kisten und Items mit vorhandenen Bestands- oder Buchungsdatensätzen dürfen wegen `ON DELETE RESTRICT` nicht hart gelöscht werden, sondern werden über das Flag `is_active = 0` deaktiviert.
* Direkte SQL-Manipulationen an `chest_stocks` außerhalb des `InventoryService` sind unzulässig, da sonst Journal und Saldentabelle auseinanderlaufen würden.
* Mit Einführung der ersten Schreib-Formulare in `v0.2.0` müssen Session-Handling, Flash-Messages und CSRF-Token-Validierung ergänzt werden.