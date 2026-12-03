# ADR-0003: Crafting-Zutatenausbuchung, Entnahmestrategie und Rezept-Upgrades

* **Status:** Akzeptiert
* **Datum:** 2026-12-02
* **Meilenstein:** `v0.4.0`
* **Bezug:** Konkretisiert `ADR-0001` (Abschnitt 2.4) und ergänzt `ADR-0002`

---

## 1. Kontext

Für Meilenstein `v0.4.0` (Rezepte & Crafting-Abgleich) sind drei fachliche Kernfragen zu klären:
1. Wie wird die Herstellbarkeit berechnet und wie sollen verbrauchte Zutaten bei der Herstellung verbucht werden (insbesondere vor dem Hintergrund zufälliger Skill-Bonusprodukte in *Valheim*)?
2. Nach welcher Regel schlägt das System bei auf mehrere Lagerplätze verteilten Zutaten vor, aus welcher Kiste zuerst entnommen wird?
3. Wie werden Ausrüstungs-Upgrades (z. B. Waffen-/Rüstungsstufe 2, 3, 4) im Datenmodell abgebildet?

---

## 2. Architekturentscheidungen

### 2.1 Herstellbarkeits-Anzeige ohne Bonusprodukte & reine Zutaten-Ausbuchung (`CRAFTING`)
* **Entscheidung:** Die Herstellbarkeits-Berechnung („Was kann ich bauen/kochen?“) berücksichtigt ausschließlich die regulären Zutatenmengen (`MIN(FLOOR(Gesamtbestand / Bedarf))`). Skill-abhängige Bonusprodukte bleiben bei der Anzeige vollständig außen vor.
* **Verbuchung beim Herstellen:** Für eine gewählte Herstellungsanzahl (`batches`, z. B. `20× Hirscheintopf`) können alle benötigten Zutaten direkt über `InventoryService::bookCraftingConsumption()` atomar in einem gemeinsamen Beleg (`bookings.booking_type = 'CRAFTING'`) aus `chest_stocks` ausgebucht werden.
* **Keine automatische Output-Zubuchung:** Das hergestellte Endprodukt wird bewusst **nicht** automatisch eingebucht. Entstehen im Spiel z. B. durch Skill-Bonus 22 statt 20 Portionen, werden für die 2 Bonus-Portionen keine zusätzlichen Zutaten benötigt – der Spieler bucht die tatsächlich erhaltene Menge anschließend regulär per Zugang oder Inventur in seine Zielkiste.

### 2.2 Entnahmestrategie: „Kleinster Bestand zuerst“ (Restmengen-Konsolidierung) statt FIFO
* **Entscheidung:** Ist eine benötigte Zutat auf mehrere Lagerplätze verteilt, priorisiert der automatische Entnahmevorschlag im `CraftingService` streng nach **kleinstem Kistenbestand zuerst**:
  * Sortierreihenfolge: `stock_qty ASC`, Tie-Breaker: Natural Sort nach Lagerplatzname (`chest_name ASC`, `chest_id ASC`).
  * Beispiel: Liegen in Kiste A `20` Stück und in Kiste B `5` Stück, wird zuerst Kiste B (`5` Stück) restlos geleert, bevor aus Kiste A entnommen wird.
* **Manuelle Überschreibbarkeit:** Der generierte Entnahmeplan wird dem Benutzer vor dem Verbuchen auf `/recipes/{id}` angezeigt und kann bei Bedarf pro Kiste manuell angepasst werden.
* **Verworfene Alternative (FIFO):** Ein zeitbasiertes FIFO-Verfahren (über zusätzliche Einlagerungszeitstempel oder Chargen-Tabellen) wurde bewusst verworfen, da Gegenstände in *Valheim* nicht verderben und eine Chargenführung unverhältnismäßigen Aufwand erzeugen würde. Das Leeren kleiner Restbestände schafft im Spiel dagegen unmittelbar freie Kisten-Slots und verhindert Lager-Fragmentierung.

### 2.3 Ausrüstungs-Upgrades als eigenständige Rezepte
* **Entscheidung:** Jede Herstellungs- bzw. Ausbaustufe wird als eigenständiges Rezept in `recipes` geführt (z. B. `Eisenschwert` und `Eisenschwert Level 2`).
* **Begründung:** Das bestehende Datenbankschema (`recipes`, `recipe_ingredients`, `crafting_stations`) aus `v0.1.0` deckt damit alle Rezeptarten ohne zusätzliche Schema-Migrationen oder komplexe Upgrade-Untertabellen ab.

---

## 3. Konsequenzen

### Positiv
* Keine Datenbank-Migration für `v0.4.0` erforderlich – der vorhandene Index `idx_chest_stocks_item_qty (item_id, quantity)` unterstützt die Entnahmesortierung direkt.
* Angebrochene Kisten und kleine Restmengen werden automatisch konsolidiert und geben Slots frei.
* Vollständige Buchungskonsistenz (`Salden & Journal synchron`) auch bei Crafting-Verbräuchen durch atomare `FOR UPDATE`-Transaktionen im `InventoryService` (`Single Point of Write`).
* Klare Trennung zwischen Zutaten-Abgang (`CRAFTING`) und tatsächlicher Ausbeute inkl. Skill-Bonus (Zugang/Inventur).

### Zu beachten
* Bei der Ausführung einer Crafting-Buchung muss der `InventoryService` alle betroffenen `(chest_id, item_id)`-Zeilen in deterministisch aufsteigender Reihenfolge per `SELECT ... FOR UPDATE` sperren, um Deadlocks auszuschließen.
* Die Summe der vom Benutzer bestätigten Entnahmemengen je Zutat muss serverseitig exakt dem benötigten Gesamtbedarf (`ingredient.quantity × batches`) entsprechen.