# ADR-0002: UI-Konzept, freie Lagerplatznamen und intelligente Suche

* **Status:** Akzeptiert
* **Datum:** 2026-11-28
* **Meilenstein:** `v0.2.0` (grundlegend für alle Folge-Meilensteine)
* **Bezug:** Ergänzt `ADR-0001`

---

## 1. Kontext

Vor der Umsetzung der Stammdaten-, Buchungs-, Inventur- und Rezeptmasken werden ein durchgängiges Bedienkonzept, die Benennungsregeln für Lagerplätze sowie das Suchverhalten verbindlich festgelegt.

Im praktischen Spielalltag von *Valheim* entstehen rasch viele Lagerkisten (teils beschreibend benannt, teils nach Koordinatensystemen wie Zeile-Säule-Ebene) sowie hunderte Items. Standard-Dropdowns und simple `LIKE`-Filter reichen für schnelles Arbeiten nicht aus.

---

## 2. Architekturentscheidungen

### 2.1 Freie Lagerplatznamen, Mehr-Kisten-Gruppen und optionales Kurzzeichen (`chests`)
* **Entscheidung:** Der Lagerplatzname (`chests.name`) ist **vollständig frei wählbar** (z. B. `"Steine"`, `"Holz"` oder `"3-2-2"` nach Zeile-Säule-Ebene) und stellt den alleinigen Pflicht-Bezeichner dar (`VARCHAR(100) NOT NULL UNIQUE`).
* **Mehr-Kisten-Lagerplätze (`chest_count` & `slot_capacity`):** Ein Lagerplatz bildet logisch ein gemeinsames Lagerkonto ab, das aus **1 bis N physischen Kisten** bestehen kann (z. B. `12× Holzkiste` unter dem eindeutigen Namen `"Steine"`).
  * `chest_count SMALLINT UNSIGNED NOT NULL DEFAULT 1` speichert die Anzahl Kisten am Lagerplatz.
  * `slot_capacity SMALLINT UNSIGNED NOT NULL DEFAULT 10` (bis 65.535 Slots) wird bei leerer Formulareingabe automatisch aus `chest_count × Standard-Slots` berechnet und kann für gemischte Kistentypen (`SONSTIGE`) manuell überschrieben werden.
* **Optionales Kurzzeichen (`chests.code`):** Die Spalte `code` (`VARCHAR(20) DEFAULT NULL`) bleibt als optionales, bei Vergabe eindeutiges Feld erhalten (`uq_chests_code` erlaubt in MariaDB beliebig viele `NULL`-Werte).
* **Weitere Felder:** `location` (optionaler Bereich/Raum), `chest_type`, `notes`, `is_active`.

### 2.2 Kompakte Listen-/Tabellendarstellung als UI-Standard
* **Entscheidung:** Übersichten mit vielen Datensätzen – insbesondere **Lagerplätze (`/chests`)**, **Items (`/items`)**, **Buchungsjournal (`/bookings`)** und **Inventurpositionen (`/inventory`)** – werden grundsätzlich als **kompakte, gut lesbare Tabellen/Listen** umgesetzt statt als raumgreifende Karten-Kacheln.
* **Begründung:** Bei größeren Lagern (z. B. 40+ Kisten wie `1-1-1` bis `5-4-3`) bleiben kompakte Tabellenzeilen mit fester Spaltenausrichtung, Such-/Filterleiste und Natural-Sort-Sortierung dauerhaft übersichtlich.

### 2.3 Systemweite intelligente Suche (`SmartSearchService` + `smart-search.js`)
* **Entscheidung:** Jede Suche und jede Such-Vorschlagsliste im gesamten System nutzt verbindlich **dieselbe zentrale Ranking-Engine** (`ValheimWms\Service\SmartSearchService`) sowie im Frontend eine **einheitliche, CSP-konforme Autocomplete-Komponente** (`assets/js/smart-search.js`).
* **Einsatzbereiche:**
  * Globale Schnellsuche dauerhaft im Header (Items & Lagerplätze inkl. Bestand/Fundorte)
  * Listenfilter in `/chests`, `/items`, `/recipes`
  * Live-Auswahlfelder (Combobox) in Buchungs-, Inventur- und Rezeptformularen
* * **Deterministisches 9-stufiges Ranking (niedrigster Score = höchste Relevanz):**
  1. **Match-Tier (Positions- und Trefferart):**
     * **Tier 0:** Exakter Treffer (case-sensitive)
     * **Tier 1:** Exakter Treffer (case-insensitive)
     * **Tier 2:** Präfix-Treffer am Namensanfang (z. B. `"Augen"`, `"Augencreme"` bei `"auge"`)
     * **Tier 3:** Wortanfang-Treffer nach Trennzeichen (`-`, Leerzeichen, `/`, `_`, `.`, z. B. `"Grauzwergen-Augen"` bei `"auge"`)
     * **Tier 4:** Exakter Kompakt-Treffer ohne Trennzeichen (z. B. `"3-2-2"` bei `"322"`)
     * **Tier 5:** Präfix-Kompakt-Treffer ohne Trennzeichen (z. B. `"3-2-20"` bei `"322"` oder `"3-2-2"` bei `"32"`)
     * **Tier 6:** Direkter Infix-Treffer mitten im Wort
     * **Tier 7:** Kompakt-Infix-Treffer ohne Trennzeichen
     * **Tier 8 (Tippfehler-Toleranz / Fuzzy):** Nachgelagerte Treffer per **UTF-8-fähigem Damerau-Levenshtein** (erkennt auch Umlaute und Buchstabendreher wie `"aguen"` → `"Augen"` mit Distanz `1`; ab 3 Zeichen, max. Distanz `1` bei 3–5 Zeichen, max. Distanz `2` bei ≥ 6 Zeichen, geprüft auf Volltext, Kompakt-Text und Wortsegmenten).
  2. **Zeichen-Abweichung:** Geringste Restlänge (`mb_strlen(Kandidat) - mb_strlen(Suchbegriff)`) bzw. geringste Edit-Distanz bei Tier 8.
  3. **Groß-/Kleinschreibungs-Feinabgleich:** Geringste Anzahl Groß-/Kleinschreibungs-Abweichungen.
  4. **Natural Sort (`strnatcasecmp`):** Deterministischer Tie-Breaker, damit numerische Koordinaten wie `3-2-2` korrekt vor `3-2-10` sortiert werden.
* **Referenzbeispiele (Abnahme-Kriterien):**
  * `"auge"` gegen `["Augencreme", "Grauzwergen-Augen", "Augen"]` → **`Augen` → `Augencreme` → `Grauzwergen-Augen`**
  * `"322"` gegen `["3-2-10", "3-2-2", "3-2-20"]` → **`3-2-2` → `3-2-20`**
  * `"aguen"` (Buchstabendreher) → findet **`Augen`** (Tier 8)

### 2.4 Barrierefreiheit, CSP-Konformität & Inline-Quick-Create der Live-Suche
* **Entscheidung:** Die Frontend-Suche (`assets/js/smart-search.js`) wird als reine externe Vanilla-JS-Datei ohne Inline-Events (`onclick`, `oninput` etc.) und ohne `innerHTML` umgesetzt (`script-src 'self'` bleibt vollständig erhalten).
* **Tastaturbedienbarkeit & Overlay-Schutz:** Vollständige Steuerung über `Pfeil hoch`/`Pfeil runter`, `Enter`, `Escape` sowie semantische ARIA-Attribute (`role="combobox"`, `role="listbox"`, `role="option"`, `aria-expanded`, `aria-activedescendant`). Solange ein Such-Dropdown oder ein Modal geöffnet ist, verhindert `Enter` stets das Absenden dahinterliegender Formulare.
* **Inline-Quick-Create für fehlende Items (`v0.4.0`):** Auswahl-Comboboxen mit `data-quick-create="item"` (Rezepte, Inventur, Buchungen) bieten bei fehlendem exaktem Treffer direkt im Dropdown das Anlegen des Items über ein natives HTML5-`<dialog>`-Modal (`POST /api/items/quick-create`, CSRF-geschützt) an und übernehmen das neu angelegte Item unmittelbar ohne Verlust der aktuellen Formulareingaben.
* **Progressive Enhancement:** Listenfilter und Formulare funktionieren auch bei deaktiviertem JavaScript über denselben `SmartSearchService` bzw. serverseitige Fallbacks.

### 2.5 Seitenstruktur (6 Hauptbereiche)
1. **Header:** Hauptnavigation + globale intelligente Schnellsuche.
2. **Dashboard (`/`):** KPI-Kennzahlen, Schnellaktionen (ab `v0.3.0`), System-/Schema-Status.
3. **Lagerplätze (`/chests`, `/chests/{id}`):** Kompakte Liste mit Belegung + Kisten-Detailansicht („Kisten-Konto“ inkl. Bestand & Kontoauszug).
4. **Items (`/items`, `/items/{id}`):** Kompakte Liste mit Kategorie, Gesamtbestand & Fundort-Kisten + Detailansicht.
5. **Buchungen (`/bookings`):** Zugang, Abgang, Umbuchung + paginiertes Buchungsjournal.
6. **Inventur (`/inventory`) & Rezepte (`/recipes`):** Kisten-Schnellinventur (Soll/Ist/Live-Delta) sowie Rezeptverwaltung & Crafting-Abgleich.

---

## 3. Konsequenzen

### Positiv
* Einheitliches, schnelles Such- und Auswahlverhalten an jeder Stelle der Anwendung (DRY).
* Volle Flexibilität bei der Kistenbenennung (`Holz`, `3-2-2`, …) ohne unnötige Pflichtfelder.
* Hohe Übersichtlichkeit auch bei sehr großen Lagerbeständen durch kompakte Tabellen.
* Tippfehler führen nicht mehr sofort zu leeren Suchlisten.

### Zu beachten
* Das Datenbankschema aus `v0.1.0` wird vor Start der Stammdaten-Implementierung minimal angepasst (`chests.code` auf `DEFAULT NULL`, `chests.name` auf `UNIQUE`).
* JSON-Such-Endpunkte (`/api/search/...`) liefern ausschließlich minimal notwendige Metadaten (`id`, `label`, `sublabel`, `url`) mit sauberem `Content-Type: application/json; charset=UTF-8`.