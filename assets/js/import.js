/**
 * Valheim WMS - Interaktive Steuerung für den Stammdaten-Importer (/import, ADR-0005).
 *
 * 100 % CSP-konform (kein innerHTML, keine Inline-Styles).
 */
(() => {
    'use strict';

    /**
     * Zeigt beim Online-Abruf sofort Lade-Feedback und verhindert Doppelklicks.
     */
    function initFetchForm() {
        const fetchForm = document.querySelector('[data-import-fetch-form]');
        if (!(fetchForm instanceof HTMLFormElement)) {
            return;
        }

        const fetchBtn = fetchForm.querySelector('[data-import-fetch-btn]');
        const statusEl = document.querySelector('[data-import-fetch-status]');

        fetchForm.addEventListener('submit', () => {
            if (fetchBtn instanceof HTMLButtonElement) {
                fetchBtn.disabled = true;
                fetchBtn.textContent = 'Online-Daten werden abgerufen …';
            }
            if (statusEl instanceof HTMLElement) {
                statusEl.textContent = 'Abruf von Jötunn & Fandom Wiki läuft (ca. 5–15 Sekunden) – bitte Seite nicht schließen …';
            }
        });
    }

    /**
     * Initialisiert Live-Filter, Sammelauswahl, Auswahlzähler und `payload_json`-Bündelung.
     */
    function initApplyForm() {
        const form = document.querySelector('[data-import-apply-form]');
        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        const payloadInput = form.querySelector('[data-import-payload-json]');
        const summaryEls = form.querySelectorAll('[data-import-selection-summary]');
        const applyBtns = form.querySelectorAll('[data-import-apply-btn]');

        /**
         * Sammelt die aktuelle Benutzerauswahl aus allen Checkboxen und Konflikt-Radios.
         *
         * @returns {{
         *     selectedNewItems: string[],
         *     itemConflicts: Record<string, string>,
         *     selectedNewRecipes: string[],
         *     recipeConflicts: Record<string, string>
         * }}
         */
        function collectSelection() {
            /** @type {string[]} */
            const selectedNewItems = [];
            form.querySelectorAll('[data-import-new-item]').forEach((el) => {
                if (el instanceof HTMLInputElement && el.checked && el.value !== '') {
                    selectedNewItems.push(el.value);
                }
            });

            /** @type {Record<string, string>} */
            const itemConflicts = {};
            form.querySelectorAll('[data-import-conflict-radio="item"]').forEach((el) => {
                if (el instanceof HTMLInputElement && el.checked && el.value === 'online') {
                    const key = el.dataset.conflictKey || '';
                    if (key !== '') {
                        itemConflicts[key] = 'online';
                    }
                }
            });

            /** @type {string[]} */
            const selectedNewRecipes = [];
            form.querySelectorAll('[data-import-new-recipe]').forEach((el) => {
                if (el instanceof HTMLInputElement && el.checked && el.value !== '') {
                    selectedNewRecipes.push(el.value);
                }
            });

            /** @type {Record<string, string>} */
            const recipeConflicts = {};
            form.querySelectorAll('[data-import-conflict-radio="recipe"]').forEach((el) => {
                if (el instanceof HTMLInputElement && el.checked && el.value === 'online') {
                    const key = el.dataset.conflictKey || '';
                    if (key !== '') {
                        recipeConflicts[key] = 'online';
                    }
                }
            });

            return {
                selectedNewItems,
                itemConflicts,
                selectedNewRecipes,
                recipeConflicts,
            };
        }

        /**
         * Aktualisiert den Auswahl-Zusammenfassungstext oben und unten.
         */
        function updateSelectionSummary() {
            const sel = collectSelection();
            const newItemsCount = sel.selectedNewItems.length;
            const updItemsCount = Object.keys(sel.itemConflicts).length;
            const newRecipesCount = sel.selectedNewRecipes.length;
            const updRecipesCount = Object.keys(sel.recipeConflicts).length;
            const totalActions = newItemsCount + updItemsCount + newRecipesCount + updRecipesCount;

            const text = totalActions === 0
                ? 'Noch keine Änderungen ausgewählt (alle Konflikte stehen auf „WMS beibehalten“).'
                : `Ausgewählt: ${newItemsCount} neue Items, ${updItemsCount} Item-Updates, ${newRecipesCount} neue Rezepte, ${updRecipesCount} Rezept-Updates.`;

            summaryEls.forEach((el) => {
                if (el instanceof HTMLElement) {
                    el.textContent = text;
                }
            });
        }

        /**
         * Filtert eine Vorschautabelle (`new-items` oder `new-recipes`) rein clientseitig.
         *
         * @param {string} groupName
         */
        function applyTableFilter(groupName) {
            const textInput = form.querySelector(`[data-import-filter-text="${groupName}"]`);
            const catSelect = form.querySelector(`[data-import-filter-cat="${groupName}"]`);
            const upgradeSelect = form.querySelector(`[data-import-filter-upgrade="${groupName}"]`);

            const needle = textInput instanceof HTMLInputElement
                ? textInput.value.trim().toLowerCase()
                : '';
            const catFilter = catSelect instanceof HTMLSelectElement ? catSelect.value : '';
            const upgradeFilter = upgradeSelect instanceof HTMLSelectElement ? upgradeSelect.value : '';

            form.querySelectorAll(`tr[data-import-row="${groupName}"]`).forEach((row) => {
                if (!(row instanceof HTMLTableRowElement)) {
                    return;
                }

                const haystack = (row.dataset.filterText || '').toLowerCase();
                const rowCat = row.dataset.filterCat || '';
                const rowUpgrade = row.dataset.filterUpgrade || '0';

                const matchesText = needle === '' || haystack.includes(needle);
                const matchesCat = catFilter === '' || rowCat === catFilter;
                const matchesUpgrade = upgradeFilter === '' || rowUpgrade === upgradeFilter;

                row.hidden = !(matchesText && matchesCat && matchesUpgrade);
            });
        }

        // Filter-Events anbinden (+ Enter im Filterfeld abfangen, damit Formular nicht abschickt)
        ['new-items', 'new-recipes'].forEach((groupName) => {
            const textInput = form.querySelector(`[data-import-filter-text="${groupName}"]`);
            const catSelect = form.querySelector(`[data-import-filter-cat="${groupName}"]`);
            const upgradeSelect = form.querySelector(`[data-import-filter-upgrade="${groupName}"]`);

            if (textInput instanceof HTMLInputElement) {
                textInput.addEventListener('input', () => applyTableFilter(groupName));
                textInput.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                    }
                });
            }

            if (catSelect instanceof HTMLSelectElement) {
                catSelect.addEventListener('change', () => applyTableFilter(groupName));
            }

            if (upgradeSelect instanceof HTMLSelectElement) {
                upgradeSelect.addEventListener('change', () => applyTableFilter(groupName));
            }
        });

        // Sammel-Buttons für sichtbare neue Einträge & Konflikte
        form.addEventListener('click', (event) => {
            if (!(event.target instanceof HTMLElement)) {
                return;
            }

            const bulkSelectBtn = event.target.closest('[data-import-bulk-select]');
            if (bulkSelectBtn instanceof HTMLButtonElement) {
                const spec = bulkSelectBtn.dataset.importBulkSelect || '';
                const [groupName, flag] = spec.split(':');
                const shouldCheck = flag === '1';

                if (groupName) {
                    form.querySelectorAll(`tr[data-import-row="${groupName}"]`).forEach((row) => {
                        if (!(row instanceof HTMLTableRowElement) || row.hidden) {
                            return;
                        }
                        const cb = row.querySelector('input[type="checkbox"]');
                        if (cb instanceof HTMLInputElement) {
                            cb.checked = shouldCheck;
                        }
                    });
                    updateSelectionSummary();
                }
                return;
            }

            const bulkConflictBtn = event.target.closest('[data-import-conflict-bulk]');
            if (bulkConflictBtn instanceof HTMLButtonElement) {
                const spec = bulkConflictBtn.dataset.importConflictBulk || '';
                const [kind, decision] = spec.split(':');
                if (kind && decision) {
                    form.querySelectorAll(`[data-import-conflict-radio="${kind}"]`).forEach((radio) => {
                        if (radio instanceof HTMLInputElement && radio.value === decision) {
                            radio.checked = true;
                        }
                    });
                    updateSelectionSummary();
                }
            }
        });

        form.addEventListener('change', (event) => {
            if (
                event.target instanceof HTMLInputElement
                && (event.target.type === 'checkbox' || event.target.type === 'radio')
            ) {
                updateSelectionSummary();
            }
        });

        // Beim Absenden: Auswahl in payload_json bündeln & Einzel-Felder für den POST deaktivieren
        form.addEventListener('submit', () => {
            const selection = collectSelection();

            if (payloadInput instanceof HTMLInputElement) {
                payloadInput.value = JSON.stringify(selection);

                form.querySelectorAll(
                    '[data-import-new-item], [data-import-new-recipe], [data-import-conflict-radio]'
                ).forEach((el) => {
                    if (el instanceof HTMLInputElement) {
                        el.disabled = true;
                    }
                });
            }

            applyBtns.forEach((btn) => {
                if (btn instanceof HTMLButtonElement) {
                    btn.disabled = true;
                    btn.textContent = 'Änderungen werden übernommen …';
                }
            });
        });

        updateSelectionSummary();
    }

    document.addEventListener('DOMContentLoaded', () => {
        initFetchForm();
        initApplyForm();
    });
})();