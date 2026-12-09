# ADR-0005: Integrierter Stammdaten-Importer für Items & Rezepte mit Konfliktauflösung

* **Status:** Akzeptiert
* **Datum:** 2026-12-04
* **Meilenstein:** `v0.7.0`
* **Bezug:** Ergänzt `ADR-0001`, `ADR-0002` und `ADR-0003`

---

## 1. Kontext

Das manuelle Einpflegen hunderter *Valheim*-Items (inklusive korrekter Stackgrößen) und Rezepte ist fehleranfällig und bei künftigen Spiel-Updates oder Erweiterungen aufwändig. Gleichzeitig enthält die lokale Datenbank bereits produktive, manuell gepflegte Stammdaten, Buchungsbestände und Rezepte, die niemals ungefragt überschrieben werden dürfen.

---

## 2. Architekturentscheidungen

### 2.1 Native Integration in OOP-PHP statt externem Skript
* **Entscheidung:** Der Importer wird als fester Bestandteil von Valheim WMS in OOP-PHP 8.2 (`HttpClient`, `ExternalDataParser`, `MasterDataImportService`, `ImportController`) unter `/import` umgesetzt.
* **Begründung:** Keine externe Python-/Node-Abhängigkeit, jederzeit wiederholbar nach künftigen Spiel-Patches und direkte Einbindung in die bestehende CSRF-, Session- und Repository-Schicht.

### 2.2 Datenquellen und Verknüpfung (4 Quellen)
1. **Jötunn Item List** (`https://valheim-modding.github.io/Jotunn/data/objects/item-list.html`): Liefert Prefab-ID, Lokalisierungs-Token (`$item_...`), englischen Namen und Item-Typ. Strikt gefiltert auf echte Spieler-Items (`Token` beginnt mit `$item_`, `Type !== 'Customization'`, ohne Monster-Angriffe und Test-Objekte).
2. **Jötunn German Translations** (`https://valheim-modding.github.io/Jotunn/data/localization/translations/German.html`): Liefert die deutschen Spielnamen über alle alphabetischen Tabellenblöcke hinweg (bereinigt um Unity-`<color=...>`-Tags).
3. **Fandom Valheim Wiki MediaWiki-API** (`https://valheim.fandom.com/api.php` über `generator=embeddedin&geititle=Template:Infobox_item`): Liefert reale Stackgrößen (`| id =` / `| stack =`) direkt aus den Item-Infoboxen ohne Abhängigkeit von deaktivierten Cargo-Erweiterungen. Fehlende Stackgrößen fallen deterministisch auf Spielregeln zurück (Ausrüstung/Waffen/Rüstungen = `1`, Munition = `100`, sonst Kategorie-Standard).
4. **Jötunn Recipe List** (`https://valheim-modding.github.io/Jotunn/data/objects/recipe-list.html`): Liefert Handwerks-Rezepte (Output-Item, Output-Menge, Station, Stationslevel, Zutaten für Basis-Stufe 1 sowie optional Upgrade-Stufen Level 2–4 als eigenständige Rezepte gemäß `ADR-0003`).
   * *Abgrenzung:* Reine Spiel-Konvertierungen (Kochstation, Schmelzofen, Hochofen, Windmühle, Spinnrad, Met-Gärfass, Steinofen) sind keine `ObjectDB`-Rezepte und bleiben weiterhin manuell pflegbar.

### 2.3 Speicherung des englischen Namens in `items.notes`
* **Entscheidung:** Beim Item-Import wird der englische Spielname im Feld `items.notes` abgelegt (max. 255 Zeichen).
* **Nutzen:** Da `Item::searchableSecondaryTexts()` das Notizfeld einbezieht, findet der `SmartSearchService` ab sofort auch bei Eingabe englischer Wiki-Namen automatisch das zugehörige deutsche Item.

### 2.4 Zweistufiger Snapshot-Workflow & Konfliktauflösung
* **Snapshot-Cache:** Der Abruf (`POST /import/fetch`) speichert das normalisierte Abrufergebnis temporär in der Git-ignorierten Datei `logs/import_cache.json`. Die anschließende Übernahme (`POST /import/apply`) arbeitet sofort gegen diesen Snapshot ohne erneuten Netzwerkabruf.
* **Explizite Konfliktauflösung pro Eintrag:**
  * Neue Items und Rezepte werden zur gezielten Auswahl angeboten.
  * Bereits in der Datenbank existierende Einträge (Abgleich über eindeutigen Namen) werden Feld für Feld gegen die Online-Daten verglichen:
    * Identische Einträge werden als unverändert übersprungen.
    * Einträge mit Abweichungen (bei Items: Kategorie, Stackgröße oder Notiz; bei Rezepten: Typ, Station, Level, Output oder Zutatenliste) erscheinen in einer eigenen **Konfliktliste** (WMS aktuell vs. Online).
    * Für jeden Konflikt wählt der Benutzer explizit zwischen **`WMS beibehalten` (Standard)** und **`Online-Daten übernehmen`**.
* **Reihenfolge & Integrität:** Bei der Übernahme werden zuerst ausgewählte Items gespeichert/aktualisiert und anschließend ausgewählte Rezepte gegen die aktuellen `item_id`s aufgelöst. Rezepte, deren Zutaten weder in der DB existieren noch zum Import markiert sind, werden sauber übersprungen und gemeldet.

---

## 3. Konsequenzen

### Positiv
* Zukunftssicherer, wiederholbarer Stammdaten-Abgleich nach jedem Valheim-Patch.
* Vollständiger Schutz bestehender Produktivdaten, Bestände und eigener Anpassungen durch explizite Konfliktauflösung mit sicherem Default (`WMS beibehalten`).
* Englische Suchbegriffe funktionieren über `items.notes` automatisch im gesamten WMS.

### Zu beachten
* Für den Abruf benötigt der lokale XAMPP-Server eine funktionierende HTTPS-Ausgangsverbindung (automatische Erkennung lokal vorhandener CA-Bundles im `HttpClient`).
* Deaktivierte Items/Rezepte in der DB werden beim Namensabgleich berücksichtigt, um Unique-Key-Kollisionen (`uq_items_name`, `uq_recipes_name`) sauber zu vermeiden.