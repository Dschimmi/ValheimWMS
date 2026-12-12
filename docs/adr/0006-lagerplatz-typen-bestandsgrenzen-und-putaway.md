# ADR-0006: Polymorphe Lagerplatz-Typen, Bestandsgrenzen (Min/Max) und Kapazitäts-Putaway

* **Status:** Akzeptiert
* **Datum:** 2026-12-10
* **Meilenstein:** `v0.7.3.1` (Erweiterung von `v0.7.3`)
* **Bezug:** Ergänzt `ADR-0001`, `ADR-0002` und `ADR-0003`

---

## 1. Kontext

Der erste Produktiv-Durchlauf der Schnell-Inventur (`v0.7.3`) zeigte fünf konkrete Praxisanforderungen aus dem realen Mehrspieler-Lagerbetrieb:
1. Unbekannte Zielkisten müssen während des Einlagerns vollständig (mit allen Stammdaten) über ein Modal angelegt werden können, ohne die Einlagerungsliste zu verlassen; zudem muss *„Andere Zielkiste wählen“* gemäß `ADR-0002` die intelligente Suche unterstützen.
2. Erfassungsfehler in der Einlagerungsliste (z. B. falsches Item oder falsche Menge) müssen direkt am Eintrag korrigierbar sein (inkl. sofortiger Neuberechnung der Einlagerungsvorschläge).
3. Einlagerungsvorschläge dürfen für eine Zielkiste maximal die tatsächlich noch hineinpassende Stückzahl (Restplatz im angebrochenen Stack + freie Slots) vorschlagen und müssen überschüssige Mengen auf weitere Kisten aufteilen; volle Kisten werden ausgeblendet.
4. Items benötigen optionale Mindest- (`min_stock`) und Maximalbestände (`max_stock`) zur Nachschub- und Überschuss-Erkennung.
5. Unterschiedliche Lagerrollen (Standardlager, Vernichter, Sperrlager/Reserviert, Wareneingang) sollen nicht über starre Einzel-Flags (`is_disposal`), sondern sauber erweiterbar über ein polymorphes Klassenmodell abgebildet werden.

---

## 2. Architekturentscheidungen

### 2.1 Polymorphe `storage_type`-Architektur (Strategy/Policy-Pattern)
* **Datenbank:** `chests` erhält die erweiterbare Spalte `storage_type TINYINT UNSIGNED NOT NULL DEFAULT 0` (Index `idx_chests_active_storage_type (is_active, storage_type)`). `v_chest_stock` exponiert `chest_storage_type`.
* **OOP-Struktur:** Eine abstrakte Basisklasse `ValheimWms\Model\StorageType\AbstractStorageType` definiert das Regelwerk; jeder Typ besitzt eine eigene Child-Klasse, aufgelöst über `StorageTypeRegistry`:

| `storage_type` | Child-Klasse | Bevorzugtes Einlagerungsziel | Ziel für `> max_stock` | Reguläre Einlagerung erlaubt | Zählt zu `min_stock`/`max_stock` | Für Rezepte verfügbar |
| :---: | :--- | :---: | :---: | :---: | :---: | :---: |
| `0` | `StandardStorageType` *(Normaler Lagerplatz)* | Ja | Nein | Ja | Ja | Ja |
| `1` | `DisposalStorageType` *(Vernichter)* | Nein | Ja | Ja (Überschuss/manuell) | Nein | Ja |
| `2` | `LockedStorageType` *(Sperrlager / Reserviert)* | Nein | Nein | Nur manuelle Umbuchung | Nein | Nein |
| `3` | `InboundStorageType` *(Wareneingang / Puffer)* | Nein | Nein | Nein | Nein | Nein |

* **Fachliche Begründung der Sonderrollen:**
  * **Vernichter (`1`):** Besitzt bewusst keinen Sonder-Button *„Vernichter zünden“*, sondern wird regulär per Inventur auf `0` geleert. Solange niemand am Hebel zieht, liegen die Items physisch vor und bleiben für Rezepte verfügbar.
  * **Sperrlager (`2`):** Reserviertes Material ist bewusst weder für Rezepte noch als freier Vorrat (`min_stock`/`max_stock`) verfügbar.
  * **Wareneingang (`3`):** Unsortierter Puffer (z. B. Portal-Hub-Kisten oder Bootsinventar) ohne definierten Lagerplatz – zählt daher weder zu Rezepten noch zu Bestandsgrenzen und wird niemals als Einlagerungsziel vorgeschlagen.

### 2.2 Mindest- und Maximalbestände (`items.min_stock`, `items.max_stock`)
* **Datenbank:** `items` erhält zwei optionale Spalten `min_stock INT UNSIGNED DEFAULT NULL` und `max_stock INT UNSIGNED DEFAULT NULL` (Anwendungsvalidierung: `max_stock >= min_stock`, falls beide gepflegt).
* **Auswertungsbasis (`regular_qty`):** `v_item_total_stock` berechnet zusätzlich `regular_qty` (Summe ausschließlich über aktive Lagerplätze mit `storage_type = 0`). Darauf basieren die automatischen Listen/Filter *Nachschub nötig (`regular_qty < min_stock`)* und *Genug auf Lager (`regular_qty >= max_stock`)*.
* **Einlagerungs-Splitting:** Reguläre Lagerplätze (`storage_type = 0`) werden stets zuerst bis `max_stock` aufgefüllt; jede darüber hinausgehende Überschussmenge wird automatisch für aktive Lagerplätze mit `storage_type = 1` (Vernichter) vorgeschlagen.

### 2.3 Kapazitäts- & Stack-bewusste Einlagerungsvorschläge (UI-/Service-Ebene)
* **Exakte freie Aufnahmekapazität (`maxFitQty`):**
  * `partialStackSpace = (targetCurrentQty > 0 && targetCurrentQty % stackSize !== 0) ? (stackSize - (targetCurrentQty % stackSize)) : 0`
  * `maxFitQty = partialStackSpace + (freeSlots × stackSize)`
* **Vorschlagsregeln (`PutawaySuggestionService`):**
  * Kisten mit `maxFitQty === 0` werden nicht angezeigt.
  * Jeder Vorschlag begrenzt `Umbuchen` (`max` & Vorbelegung) strikt auf `min(offene Restmenge, maxFitQty)` und teilt verbleibende Restmengen sequentiell auf weitere Kisten auf: Prio 1 (`storage_type = 0` gleiches Item) → Prio 2 (`storage_type = 0` gleiche Kategorie) → Prio 3 (`storage_type = 0` komplett leere Kisten) → Überschuss über `max_stock` auf `storage_type = 1` (Vernichter).
* **Bewusste Abgrenzung (Pragmatismus):** Auf eine harte serverseitige Kapazitätssperre im `InventoryService` wird bewusst verzichtet, um manuelle Buchungen und Inventuren flexibel zu halten; die Kapazitätsgrenze greift sauber auf Anwendungs-/UI-Ebene.

### 2.4 Direktes Editieren in der Einlagerungsliste
* Jeder Eintrag der Einlagerungsliste (`/inventory/rapid?...&done=1`) erlaubt direktes Umstellen des Items (per Smart-Search, z. B. `Gekochtes Hasenfleisch` → `Hasenfleisch`) und/oder Anpassen der Menge (inkl. `0` zum Entfernen) über `POST /inventory/rapid/correct`.
* Bei Item-Wechsel verbucht `InventoryService::replaceOrAdjustRapidItem()` in einer atomaren Transaktion die Korrektur des falschen Items auf `0` sowie die Anpassung des korrekten Items (`INVENTUR`), woraufhin die Einlagerungsvorschläge sofort neu berechnet werden.

### 2.5 Vollständiges Kisten-Quick-Create & Smart-Search bei „Andere Zielkiste wählen“
* *„Andere Zielkiste wählen“* nutzt unsere einheitliche `data-smart-search`-Combobox (`/api/search/chests?putaway_only=1`, `data-mode="select"`, `data-quick-create="chest"`).
* Das native `<dialog id="quick-create-chest-dialog">` (`POST /api/chests/quick-create`) stellt den **vollständigen Lagerplatz-Anlegen-Dialog** (identische Felder und Validierung wie `/chests/create`, DRY) bereit und übernimmt neu angelegte Kisten unmittelbar ohne Verlassen der Maske.

---

## 3. Konsequenzen

### Positiv
* Neue Lagerplatz-Rollen (`storage_type = 4, 5, …`) lassen sich später durch eine einzige neue Child-Klasse + Registry-Eintrag ohne Änderung an den Kern-Services ergänzen (Open/Closed Principle).
* Keine fehlerhaften Überbelegungs-Vorschläge mehr (wie 611 Stück in 1 freien Slot); Restmengen werden sauber aufgeteilt.
* Vollständige Erfassungs- und Korrektur-Autarkie in der Einlagerungsmaske (Item korrigieren, neue Zielkiste anlegen, Überschuss in den Vernichter leiten – alles ohne Seitenwechsel).

### Zu beachten
* Bestehende Kisten erhalten durch `DEFAULT 0` automatisch `StandardStorageType`; der Benutzer stellt danach lediglich seine Wareneingangskisten auf Typ `3` (`Wareneingang`) und seinen Vernichter auf Typ `1` (`Vernichter`) um.
* `v_chest_stock` und `v_item_total_stock` werden per `CREATE OR REPLACE VIEW` einmalig aktualisiert.