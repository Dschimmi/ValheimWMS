# ADR-0007: Nachschublager (`storage_type = 4`) und typbasierte Bestandsgrenzen

* **Status:** Akzeptiert
* **Datum:** 2026-12-14
* **Meilenstein:** `v0.7.3.6`
* **Bezug:** Erweitert `ADR-0006` (und bereitet die Nachschub-Umlagerungsvorschläge in `v0.7.3.7` vor)

---

## 1. Kontext

In der Praxis existieren neben dem Hauptlager (`storage_type = 0`) entferntere oder reine Puffer-/Vorratkisten (z. B. `Acker 4` mit `250× Honig`). Bei der bisherigen Einlagerungslogik würden neue Funde aus dem Wareneingang vorrangig in `Acker 4` geleitet, weil dort bereits der größere Einzelbestand liegt – obwohl Verbrauch und Kochen bevorzugt aus dem Hauptlager bedient werden sollen.

Zudem reichten globale `min_stock`-/`max_stock`-Werte auf `items` nicht aus, um für verschiedene Lagerebenen getrennte Zielbestände zu definieren (z. B. Hauptlager: `Min 20 / Max 100`, Nachschublager: `Max 500`), und automatische `max_stock`-Begrenzungen dürfen manuelle Überbuchungen in der Einlagerungsliste nicht blockieren.

---

## 2. Architekturentscheidungen

### 2.1 Neue Child-Klasse `ReserveStorageType` (`storage_type = 4` = „Nachschublager“)
* **Einordnung:** Ergänzt die polymorphe `AbstractStorageType`-Hierarchie um Typ `4` (`Nachschublager`).
* **Policy-Regeln:**
  * `isPreferredPutawayTarget()` = `false` *(Standardlager `0` hat beim Einlagern stets Vorrang vor dem Nachschublager)*.
  * `isReserveTarget()` = `true` *(dient als sekundäres Einlagerungsziel nach Ausschöpfen des Standardlagers und als Quelle für Nachschub-Umlagerungen in `v0.7.3.7`)*.
  * `isDisposalTarget()` = `false`.
  * `allowsDirectPutaway()` = `true`.
  * `supportsStockLimits()` = `true` *(eigene Min-/Max-Grenzen konfigurierbar)*.
  * `countsTowardStockLimits()` = `false` *(Bestand wird nicht in den `Standardlager`-Bestand für `v_item_total_stock.regular_qty` eingerechnet)*.
  * `isAvailableForRecipes()` = `true` *(physisch vorhandener Reservebestand steht für Rezeptprüfungen und Großproduktionen voll zur Verfügung)*.

### 2.2 Neue Tabelle `item_storage_limits` (Min-/Max-Grenzen pro `storage_type`)
* **Schema:** `item_storage_limits (item_id INT UNSIGNED, storage_type TINYINT UNSIGNED, min_stock INT UNSIGNED NULL, max_stock INT UNSIGNED NULL)` mit `PRIMARY KEY (item_id, storage_type)`.
* **Abwärtskompatibilität:** Bestehende Werte aus `items.min_stock` und `items.max_stock` werden einmalig verlustfrei als `storage_type = 0` (`Standardlager`) nach `item_storage_limits` migriert. Beim Speichern eines Items werden die Werte für `storage_type = 0` weiterhin mit `items.min_stock` / `items.max_stock` synchron gehalten, sodass bestehende Views (`v_item_total_stock`) unverändert funktionieren.

### 2.3 Dreistufige Put-Away-Kaskade & Trennung Automatik vs. manuelle Eingabe
* **Reihenfolge im `PutawaySuggestionService`:**
  1. **Stufe 1 – Standardlager (`0`):** Immer zuerst bevorzugen (auch wenn im Nachschublager bereits mehr Stück liegen), automatisch aufgefüllt bis `max_stock(0)`.
  2. **Stufe 2 – Nachschublager (`4`):** Verbleibende Restmengen werden in aktive Nachschub-Kisten geleitet (bis `max_stock(4)`, sofern gepflegt; sofern kein Limit für `4` gesetzt ist, nur in Nachschub-Kisten, in denen das Item bereits liegt).
  3. **Stufe 3 – Vernichter (`1`):** Erst die nach Stufe 1 und Stufe 2 verbleibende Überschussmenge wird dem Vernichter vorgeschlagen.
* **Freie manuelle Überschreibung:** Die Grenzen `max_stock(0)` und `max_stock(4)` steuern ausschließlich die **automatisch vorgeschlagene Menge (`defaultTransferQty`)**. Das Eingabefeld `Umbuchen` erlaubt weiterhin bis zur tatsächlichen physischen Kistenkapazität (`min(Quellmenge, maxFitQty)`), sodass der Benutzer Überschüsse jederzeit manuell einlagern kann statt sie zu vernichten.

---

## 3. Konsequenzen

### Positiv
* Hauptlagerkisten werden beim Einlagern stets vor entfernten Nachschubkisten priorisiert.
* Getrennte Min-/Max-Grenzen je Lagerplatz-Typ schaffen die direkte Datenbasis für automatische Nachschub-Umlagerungsvorschläge in `v0.7.3.7`.
* Manuelle Einlagerungen über `max_stock` hinaus bleiben jederzeit ohne Umwege möglich.

### Zu beachten
* Die neue Tabelle `item_storage_limits` wird in `DashboardController::EXPECTED_SCHEMA` aufgenommen (`11 / 11 OK`).
* Die aktive Auslösung von Nachschub-Umlagerungen (`Nachschublager 4 → Standardlager 0` bei `< min_stock(0)`) erfolgt anschließend gezielt in `v0.7.3.7`.