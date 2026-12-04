# ADR-0004: Mehrstufige Stücklistenauflösung (BOM) und Verarbeitungsstationen

* **Status:** Akzeptiert
* **Datum:** 2026-12-03
* **Meilenstein:** `v0.7.0`
* **Bezug:** Ergänzt `ADR-0001` und `ADR-0003`

---

## 1. Kontext

In *Valheim* bestehen zahlreiche Rezepte aus mehrstufigen Produktionsketten (z. B. `Hirschfleisch` → `Gekochtes Hirschfleisch` → `Hirscheintopf` oder 3-stufig `Gerste` → `Gerstenmehl` → `Brot-Teig` → `Brot`).

Bei einer rein einstufigen Prüfung werden fehlende Zwischenprodukte in der Rezeptübersicht rot als „Fehlt Material“ markiert, obwohl die benötigte Vorstufe sofort aus vorhandenem Rohmaterial herstellbar wäre. Eine naive rekursive SQL- oder Schleifenprüfung über viele Rezepte und Stufen würde jedoch unnötige Datenbanklast erzeugen und bei gemeinsamen Basis-Rohstoffen zu falschen Ergebnissen führen.

---

## 2. Architekturentscheidungen

### 2.1 In-Memory-BOM-Graph ohne zusätzliche SQL-Queries (`RecipeCraftabilityService`)
* **Entscheidung:** Die mehrstufige Herstellbarkeits-Analyse erfolgt vollständig im Arbeitsspeicher über den eigenständigen Service `ValheimWms\Service\RecipeCraftabilityService` (Single-Responsibility-Prinzip getrennt vom buchungsorientierten `CraftingService`).
* **Vollständiger Graph trotz aktiver Filter:** Auch wenn die Rezeptübersicht (`/recipes`) nach Typ, Station oder Suchbegriff gefiltert ist, wird der BOM-Graph (`output_item_id → Produzenten-Rezepte`) stets aus **allen aktiven Rezepten** aufgebaut. So bleiben Vorstufen an anderen Stationen (z. B. `Kochstation` oder `Windmühle` bei Filter auf `Kessel`) zuverlässig erkennbar.
* **Datenbanklast:** Es fallen **null zusätzliche SQL-Abfragen** an – es werden ausschließlich die bereits per 3-Query-Batch geladenen Rezepte und Bestände genutzt.

### 2.2 Virtueller Rohstoff-Pool, Zyklusschutz und Performance-Garantie (`O(log N)`)
* **Gemeinsamer virtueller Rohstoff-Pool:** Bei jeder Simulation (`canCraftBatches()`) werden Direktbestände und rekursive Vorstufen-Verbräuche gegen eine gemeinsame Kopie `$virtualStock` reserviert. Dadurch werden mehrfach genutzte Basis-Rohstoffe (z. B. `Holz` direkt + `Holz` für `Kohle`) niemals doppelt gezählt. Entstehende Batch-Überschüsse aus Vorstufen werden dem virtuellen Pool wieder gutgeschrieben.
* **Zyklusschutz:** Ein Pfad-gebundenes `$visitingItems`-Set (inklusive Schutz gegen Selbst-Zyklen auf `recipe.outputItemId`) sowie ein festes Tiefenlimit (`MAX_DEPTH = 10`) garantieren deterministische Terminierung selbst bei fehlerhaft angelegten zyklischen Rezepten.
* **Exponentielle Binärsuche & Memoization:**
  * Die maximale Herstellungszahl inkl. Vorstufen (`withPrecursorsMax`) wird statt durch lineare Simulation per exponentieller Suche + Binärsuche bis `MAX_SEARCH_CAP = 100.000` in `O(log N)` (ca. ≤ 17 Prüfschritte) ermittelt.
  * Die Herstellbarkeit einzelner Zutaten (`getItemCraftability()`) wird pro Request per `item_id` gecacht (Memoization), sodass häufige Zwischenprodukte (`Bronze`, `Gekochtes Hirschfleisch`, `Gerstenmehl`) nur genau einmal berechnet werden.

### 2.3 Dreistufige UI-Ampel & schrittweise Ausbuchung
* **Zutaten-Status:**
  * **Grün (`ok`):** Direkt in ausreichender Menge auf Lager.
  * **Gelb (`craftable`):** Nicht ausreichend auf Lager, aber die fehlende Menge ist über mindestens ein aktives Vorstufen-Rezept herstellbar (inkl. Anzeige der herstellbaren Stückzahl und Direktlink zum Vorstufen-Rezept auf `/recipes/{id}`).
  * **Rot (`missing`):** Weder auf Lager noch über Vorstufen herstellbar.
* **Rezept-Status:**
  * **Grün (`direct`):** Sofort mit Lagerbestand herstellbar.
  * **Gelb (`precursor`):** Mit Vorstufen herstellbar (eigener Filter-Tab *Mit Vorstufen* und nachgelagerte Sortierung direkt hinter sofort herstellbaren Rezepten).
  * **Rot (`missing`):** Material fehlt auch unter Berücksichtigung aller Vorstufen.
* **Bewusste Abgrenzung (Konsistenz zu `ADR-0003`):** Die atomare Zutaten-Ausbuchung (`/recipes/{id}/consume`) bucht weiterhin **ausschließlich direkte Zutaten** ab. Vorstufen werden bewusst schrittweise über ihr eigenes Rezept hergestellt und ausgebucht, da auch bei Zwischenstufen (z. B. Kochen) Skill-Bonusprodukte entstehen können.

### 2.4 Vollständige Handwerks- und Verarbeitungsstationen (Ticket #100)
* **Entscheidung:** Die Stammdatentabelle `crafting_stations` umfasst neben Werkbänken auch alle Koch- und Verarbeitungsstationen (`Kochstation`, `Eiserne Kochstation`, `Kohlenmeiler`, `Schmelzofen`, `Hochofen`, `Windmühle`, `Spinnrad`, `Eitr-Raffinerie`, `Schmiede des Potentials`), sodass mehrstufige Produktionsketten lückenlos als reguläre Rezepte modellierbar sind.

---

## 3. Konsequenzen

### Positiv
* Fehlende Zwischenprodukte werden sofort als herstellbar (Gelb) statt irreführend als fehlend (Rot) erkannt – auch über 3 oder mehr Stufen.
* Keine Doppelzählung gemeinsam genutzter Rohstoffe und dauerhaft kurze Antwortzeiten durch Memoization und `O(log N)`-Binärsuche.
* Keine Datenbank-Migration außer dem idempotenten Ergänzen der fehlenden Stationen in `crafting_stations`.

### Zu beachten
* Damit ein Rezept als Vorstufe erkannt wird, muss das Feld **„Erzeugtes Item (optional)“** (`recipes.output_item_id`) am Vorstufen-Rezept gepflegt sein.
* Bei mehreren alternativen Rezepten für dasselbe Ausgabe-Item prüft der Resolver diese der Reihe nach (greedy per Branch-Snapshot) und weist im UI das Rezept mit dem höchsten möglichen Output als Direktlink aus.