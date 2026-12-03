/**
 * Valheim WMS - Interaktive Helfer für Rezeptformular & Crafting-Ausbuchung (v0.4.0).
 *
 * 100 % CSP-konform (kein innerHTML, keine Inline-Styles).
 */
(() => {
    'use strict';

    const numberFormatter = new Intl.NumberFormat('de-DE');

    /**
     * Initialisiert die dynamische Zutatenliste im Rezeptformular (/recipes/create & /edit).
     */
    function initRecipeForm() {
        const form = document.querySelector('[data-recipe-form]');
        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        const tbody = form.querySelector('[data-recipe-ingredients-tbody]');
        const countBadge = form.querySelector('[data-recipe-ingredients-count]');
        const addBox = form.querySelector('[data-recipe-add-box]');

        if (!(tbody instanceof HTMLTableSectionElement)) {
            return;
        }

        function updateCountAndEmptyState() {
            const rows = tbody.querySelectorAll('tr[data-recipe-ingredient-row]');
            let emptyRow = tbody.querySelector('tr[data-recipe-ingredients-empty-row]');

            if (countBadge instanceof HTMLElement) {
                countBadge.textContent = `${rows.length} Zutat(en)`;
            }

            if (rows.length === 0) {
                if (!(emptyRow instanceof HTMLTableRowElement)) {
                    emptyRow = document.createElement('tr');
                    emptyRow.setAttribute('data-recipe-ingredients-empty-row', '');

                    const td = document.createElement('td');
                    td.colSpan = 4;
                    td.className = 'text-muted empty-table-cell';
                    td.textContent = 'Noch keine Zutaten hinzugefügt – wähle unten mindestens ein Item aus.';
                    emptyRow.appendChild(td);
                    tbody.appendChild(emptyRow);
                } else {
                    emptyRow.hidden = false;
                }
            } else if (emptyRow instanceof HTMLTableRowElement) {
                emptyRow.hidden = true;
            }
        }

        /**
         * Erzeugt eine neue Zutaten-Zeile sauber über DOM-APIs (ohne innerHTML).
         *
         * @param {{id: number, label: string, categoryLabel: string}} itemInfo
         * @param {string} qtyValue
         * @returns {HTMLTableRowElement}
         */
        function buildIngredientRow(itemInfo, qtyValue) {
            const tr = document.createElement('tr');
            tr.setAttribute('data-recipe-ingredient-row', '');
            tr.dataset.itemId = String(itemInfo.id);

            const tdName = document.createElement('td');
            const strong = document.createElement('strong');
            strong.textContent = itemInfo.label;
            tdName.appendChild(strong);
            tr.appendChild(tdName);

            const tdCategory = document.createElement('td');
            tdCategory.className = 'text-nowrap';
            const badge = document.createElement('span');
            badge.className = 'badge badge--neutral';
            badge.textContent = itemInfo.categoryLabel || 'Item';
            tdCategory.appendChild(badge);
            tr.appendChild(tdCategory);

            const tdQty = document.createElement('td');
            tdQty.className = 'text-right';
            const qtyInput = document.createElement('input');
            qtyInput.type = 'number';
            qtyInput.name = `ingredients[${itemInfo.id}]`;
            qtyInput.min = '1';
            qtyInput.max = '65535';
            qtyInput.step = '1';
            qtyInput.required = true;
            qtyInput.className = 'form-control form-control--compact inventory-qty-input';
            qtyInput.value = qtyValue;
            qtyInput.setAttribute('aria-label', `Benötigte Menge für ${itemInfo.label}`);
            tdQty.appendChild(qtyInput);
            tr.appendChild(tdQty);

            const tdAction = document.createElement('td');
            tdAction.className = 'text-right text-nowrap';
            const removeBtn = document.createElement('button');
            removeBtn.type = 'button';
            removeBtn.className = 'btn btn--danger btn--sm';
            removeBtn.setAttribute('data-recipe-remove-ingredient', '');
            removeBtn.textContent = 'Entfernen';
            tdAction.appendChild(removeBtn);
            tr.appendChild(tdAction);

            return tr;
        }

        tbody.addEventListener('click', (event) => {
            if (!(event.target instanceof HTMLElement)) {
                return;
            }

            const removeBtn = event.target.closest('[data-recipe-remove-ingredient]');
            if (removeBtn instanceof HTMLButtonElement) {
                const row = removeBtn.closest('tr[data-recipe-ingredient-row]');
                if (row instanceof HTMLTableRowElement) {
                    row.remove();
                    updateCountAndEmptyState();
                }
            }
        });

        if (addBox instanceof HTMLElement) {
            const searchWrap = addBox.querySelector('[data-recipe-add-search]');
            const idInput = addBox.querySelector('[data-smart-search-value]');
            const labelInput = addBox.querySelector('[data-smart-search-input]');
            const qtyInput = addBox.querySelector('[data-recipe-add-qty]');
            const addBtn = addBox.querySelector('[data-recipe-add-btn]');
            const feedbackEl = addBox.querySelector('[data-recipe-add-feedback]');

            /** @type {{id: number, label: string, categoryLabel: string}|null} */
            let lastSelectedItem = null;

            function setFeedback(message) {
                if (feedbackEl instanceof HTMLElement) {
                    feedbackEl.textContent = message;
                }
            }

            if (searchWrap instanceof HTMLElement) {
                searchWrap.addEventListener('smart-search:select', (event) => {
                    if (!(event instanceof CustomEvent) || !event.detail) {
                        return;
                    }

                    const detail = event.detail;
                    const sublabel = typeof detail.sublabel === 'string' ? detail.sublabel : '';
                    const categoryLabel = sublabel.split(' · ')[0] || 'Item';

                    lastSelectedItem = {
                        id: Number(detail.id),
                        label: String(detail.label || ''),
                        categoryLabel,
                    };

                    setFeedback('');
                    if (qtyInput instanceof HTMLInputElement) {
                        if (qtyInput.value.trim() === '') {
                            qtyInput.value = '1';
                        }
                        qtyInput.focus();
                        qtyInput.select();
                    }
                });
            }

            function addSelectedIngredient() {
                if (
                    !(idInput instanceof HTMLInputElement)
                    || !(labelInput instanceof HTMLInputElement)
                    || !(qtyInput instanceof HTMLInputElement)
                ) {
                    return;
                }

                const rawId = idInput.value.trim();
                const rawQty = qtyInput.value.trim();

                if (!/^\d+$/.test(rawId) || Number.parseInt(rawId, 10) <= 0) {
                    setFeedback('Bitte wähle zuerst ein Item aus der Vorschlagsliste aus.');
                    labelInput.focus();
                    return;
                }

                if (!/^\d+$/.test(rawQty)) {
                    setFeedback('Bitte gib eine benötigte Menge (ganze Zahl ab 1) ein.');
                    qtyInput.focus();
                    return;
                }

                const parsedQty = Number.parseInt(rawQty, 10);
                if (parsedQty < 1 || parsedQty > 65535) {
                    setFeedback('Die Zutatenmenge muss zwischen 1 und 65.535 liegen.');
                    qtyInput.focus();
                    return;
                }

                const itemId = Number.parseInt(rawId, 10);
                const itemLabel = labelInput.value.trim() || (lastSelectedItem ? lastSelectedItem.label : `Item #${itemId}`);

                // Duplikatprüfung: Bereits vorhandene Zutat aktualisieren statt doppelt einzutragen
                const existingRow = tbody.querySelector(`tr[data-recipe-ingredient-row][data-item-id="${itemId}"]`);
                if (existingRow instanceof HTMLTableRowElement) {
                    const existingInput = existingRow.querySelector('input[type="number"]');
                    if (existingInput instanceof HTMLInputElement) {
                        existingInput.value = String(parsedQty);
                        existingInput.focus();
                        existingRow.scrollIntoView({ block: 'nearest' });
                    }
                    setFeedback(`„${itemLabel}“ war bereits in der Zutatenliste – Menge wurde auf ${parsedQty} aktualisiert.`);
                } else {
                    const itemInfo = lastSelectedItem && lastSelectedItem.id === itemId
                        ? lastSelectedItem
                        : { id: itemId, label: itemLabel, categoryLabel: 'Item' };

                    tbody.appendChild(buildIngredientRow(itemInfo, String(parsedQty)));
                    updateCountAndEmptyState();
                    setFeedback(`„${itemLabel}“ (${parsedQty}×) wurde zur Zutatenliste hinzugefügt.`);
                }

                idInput.value = '';
                labelInput.value = '';
                qtyInput.value = '';
                lastSelectedItem = null;
                labelInput.focus();
            }

            if (addBtn instanceof HTMLButtonElement) {
                addBtn.addEventListener('click', addSelectedIngredient);
            }

            if (qtyInput instanceof HTMLInputElement) {
                qtyInput.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        addSelectedIngredient();
                    }
                });
            }
        }

        updateCountAndEmptyState();
    }

    /**
     * Initialisiert Live-Neuberechnung (ADR-0003: Kleinster Bestand zuerst) und
     * Live-Summenprüfung in der Crafting-Ausbuchungsmaske (/recipes/{id}).
     */
    function initCraftingConsumeForm() {
        const form = document.querySelector('[data-crafting-consume-form]');
        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        const maxCraftable = Number.parseInt(form.dataset.maxCraftable || '0', 10);
        const batchesInput = form.querySelector('[data-crafting-batches-input]');
        const recalcBtn = form.querySelector('[data-crafting-recalc-btn]');
        const submitBtn = form.querySelector('[data-crafting-submit-btn]');
        const submitBatchesEl = form.querySelector('[data-crafting-submit-batches]');
        const ingredientBlocks = Array.from(form.querySelectorAll('[data-crafting-ingredient]'))
            .filter((el) => el instanceof HTMLElement);

        if (!(batchesInput instanceof HTMLInputElement) || maxCraftable < 1) {
            return;
        }

        /**
         * Liest die aktuelle Herstellungsanzahl oder gibt null zurück, falls ungültig.
         *
         * @returns {number|null}
         */
        function readValidBatches() {
            const raw = batchesInput.value.trim();
            if (!/^\d+$/.test(raw)) {
                return null;
            }
            const parsed = Number.parseInt(raw, 10);
            if (parsed < 1 || parsed > maxCraftable) {
                return null;
            }

            return parsed;
        }

        /**
         * Rendert den Restbestand nach Entnahme sicher ohne innerHTML.
         *
         * @param {HTMLElement} cell
         * @param {number} available
         * @param {number|null} allocated
         */
        function renderRemainingCell(cell, available, allocated) {
            cell.replaceChildren();
            const span = document.createElement('span');

            if (allocated === null || allocated < 0 || allocated > available) {
                span.className = 'delta-negative';
                span.textContent = 'Überzogen!';
            } else {
                const remaining = available - allocated;
                if (allocated > 0 && remaining === 0) {
                    span.className = 'delta-positive';
                    span.textContent = '0 (wird leer)';
                } else {
                    span.className = 'text-muted';
                    span.textContent = numberFormatter.format(remaining) + ' Stk.';
                }
            }

            cell.appendChild(span);
        }

        /**
         * Prüft alle Zutaten-Entnahmesummen und aktualisiert Badges, Restbestände & Submit-Button.
         */
        function refreshValidationState() {
            const batches = readValidBatches();
            let allValid = batches !== null;

            if (submitBatchesEl instanceof HTMLElement) {
                submitBatchesEl.textContent = batches !== null ? numberFormatter.format(batches) : '?';
            }

            ingredientBlocks.forEach((block) => {
                const perBatch = Number.parseInt(block.dataset.perBatch || '1', 10);
                const requiredTotal = batches !== null ? perBatch * batches : 0;

                const requiredDisplay = block.querySelector('[data-crafting-required-display]');
                if (requiredDisplay instanceof HTMLElement) {
                    requiredDisplay.textContent = batches !== null
                        ? numberFormatter.format(requiredTotal)
                        : '–';
                }

                let selectedSum = 0;
                let hasInvalidInput = false;

                const allocInputs = block.querySelectorAll('[data-crafting-alloc-input]');
                allocInputs.forEach((inputEl) => {
                    if (!(inputEl instanceof HTMLInputElement)) {
                        return;
                    }

                    const available = Number.parseInt(inputEl.dataset.availableQty || '0', 10);
                    const rawVal = inputEl.value.trim();
                    const parsedVal = /^\d+$/.test(rawVal) ? Number.parseInt(rawVal, 10) : null;
                    const isRowInvalid = parsedVal === null || parsedVal < 0 || parsedVal > available;

                    inputEl.classList.toggle('is-invalid', isRowInvalid);
                    if (isRowInvalid) {
                        hasInvalidInput = true;
                    } else {
                        selectedSum += parsedVal;
                    }

                    const tr = inputEl.closest('tr');
                    const remainingCell = tr ? tr.querySelector('[data-crafting-remaining]') : null;
                    if (remainingCell instanceof HTMLElement) {
                        renderRemainingCell(remainingCell, available, parsedVal);
                    }
                });

                const matchesExactly = !hasInvalidInput && batches !== null && selectedSum === requiredTotal;
                if (!matchesExactly) {
                    allValid = false;
                }

                const statusBadge = block.querySelector('[data-crafting-ingredient-status]');
                if (statusBadge instanceof HTMLElement) {
                    statusBadge.classList.remove('badge--success', 'badge--warning', 'badge--error');
                    statusBadge.classList.add(matchesExactly ? 'badge--success' : 'badge--warning');
                    statusBadge.textContent = batches !== null
                        ? `Gewählt: ${numberFormatter.format(selectedSum)} / ${numberFormatter.format(requiredTotal)} Stk.`
                        : `Gewählt: ${numberFormatter.format(selectedSum)} Stk.`;
                }
            });

            if (submitBtn instanceof HTMLButtonElement) {
                submitBtn.disabled = !allValid;
            }
        }

        /**
         * Berechnet die Entnahmen je Kiste neu nach ADR-0003 ("Kleinster Bestand zuerst").
         * Die Tabellenzeilen liegen bereits in exakter ADR-0003-Prioritätsreihenfolge vor.
         *
         * @param {number} batches
         */
        function recalculateSmallestFirst(batches) {
            const safeBatches = Math.max(1, Math.min(maxCraftable, batches));

            ingredientBlocks.forEach((block) => {
                const perBatch = Number.parseInt(block.dataset.perBatch || '1', 10);
                let remaining = perBatch * safeBatches;

                const allocInputs = block.querySelectorAll('[data-crafting-alloc-input]');
                allocInputs.forEach((inputEl) => {
                    if (!(inputEl instanceof HTMLInputElement)) {
                        return;
                    }

                    const available = Number.parseInt(inputEl.dataset.availableQty || '0', 10);
                    const take = Math.min(remaining, available);
                    inputEl.value = String(take);
                    remaining -= take;
                });
            });

            refreshValidationState();
        }

        batchesInput.addEventListener('input', () => {
            const batches = readValidBatches();
            if (batches !== null) {
                recalculateSmallestFirst(batches);
            } else {
                refreshValidationState();
            }
        });

        form.addEventListener('click', (event) => {
            if (!(event.target instanceof HTMLElement)) {
                return;
            }

            const presetBtn = event.target.closest('[data-crafting-set-batches]');
            if (presetBtn instanceof HTMLButtonElement) {
                const target = Number.parseInt(presetBtn.dataset.craftingSetBatches || '1', 10);
                const clamped = Math.max(1, Math.min(maxCraftable, target));
                batchesInput.value = String(clamped);
                recalculateSmallestFirst(clamped);
            }
        });

        if (recalcBtn instanceof HTMLButtonElement) {
            recalcBtn.addEventListener('click', () => {
                const current = readValidBatches() ?? 1;
                batchesInput.value = String(current);
                recalculateSmallestFirst(current);
            });
        }

        form.addEventListener('input', (event) => {
            if (event.target instanceof HTMLInputElement && event.target.hasAttribute('data-crafting-alloc-input')) {
                refreshValidationState();
            }
        });

        // Beim Laden bestehende Werte (auch nach 422-Reload) nur validieren, nicht überschreiben
        refreshValidationState();
    }

    document.addEventListener('DOMContentLoaded', () => {
        initRecipeForm();
        initCraftingConsumeForm();
    });
})();