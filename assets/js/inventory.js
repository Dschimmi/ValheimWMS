/**
 * Valheim WMS - Interaktive Helfer für Buchungen (/bookings) & Inventur (/inventory).
 *
 * 100 % CSP-konform (kein innerHTML, keine Inline-Styles).
 */
(() => {
    'use strict';

    const numberFormatter = new Intl.NumberFormat('de-DE');

    /**
     * Formatiert ein ganzzahliges Delta lesbar (+12, -5, ±0).
     *
     * @param {number} delta
     * @returns {string}
     */
    function formatDelta(delta) {
        if (delta > 0) {
            return '+' + numberFormatter.format(delta);
        }
        if (delta < 0) {
            return '-' + numberFormatter.format(Math.abs(delta));
        }

        return '±0';
    }

    /**
     * Initialisiert die Live-Bestandsabfrage (/api/stock) in der Buchungsmaske (/bookings).
     */
    function initBookingStockLookup() {
        const form = document.querySelector('[data-booking-stock-form]');
        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        const endpoint = form.dataset.stockEndpoint || '';
        const mode = form.dataset.bookingMode || 'receipt';
        const chestIdInput = form.querySelector('[data-stock-chest-id]');
        const itemIdInput = form.querySelector('[data-stock-item-id]');
        const hintEl = form.querySelector('[data-stock-hint]');

        if (
            !endpoint
            || !(chestIdInput instanceof HTMLInputElement)
            || !(itemIdInput instanceof HTMLInputElement)
            || !(hintEl instanceof HTMLElement)
        ) {
            return;
        }

        /** @type {AbortController|null} */
        let abortController = null;

        function resetHint() {
            hintEl.classList.remove('stock-hint--zero');
            hintEl.textContent = 'Nach Auswahl von Lagerplatz und Item wird der aktuelle Bestand angezeigt.';
        }

        async function refreshStock() {
            const chestId = chestIdInput.value.trim();
            const itemId = itemIdInput.value.trim();

            if (!/^\d+$/.test(chestId) || !/^\d+$/.test(itemId)) {
                if (abortController) {
                    abortController.abort();
                    abortController = null;
                }
                resetHint();
                return;
            }

            if (abortController) {
                abortController.abort();
            }
            abortController = new AbortController();

            const url = new URL(endpoint, window.location.origin);
            url.searchParams.set('chest_id', chestId);
            url.searchParams.set('item_id', itemId);

            try {
                const response = await fetch(url.toString(), {
                    method: 'GET',
                    headers: { Accept: 'application/json' },
                    signal: abortController.signal,
                });

                if (!response.ok) {
                    return;
                }

                const payload = await response.json();
                const qty = typeof payload.quantity === 'number' ? payload.quantity : 0;
                const prefix = mode === 'transfer'
                    ? 'Verfügbar im Quell-Lagerplatz: '
                    : 'Aktueller Bestand am Lagerplatz: ';

                hintEl.textContent = prefix + numberFormatter.format(qty) + ' Stk.';
                hintEl.classList.toggle('stock-hint--zero', qty === 0);
            } catch (error) {
                if (error instanceof DOMException && error.name === 'AbortError') {
                    return;
                }
            }
        }

        form.addEventListener('smart-search:select', () => {
            refreshStock();
        });

        form.addEventListener('input', (event) => {
            if (event.target instanceof HTMLInputElement && event.target.hasAttribute('data-smart-search-input')) {
                // Sobald ein Smart-Search-Feld editiert wird, löscht smart-search.js die Hidden-ID
                window.setTimeout(refreshStock, 0);
            }
        });
    }

    /**
     * Lädt bei Auswahl eines Lagerplatzes im Inventur-Kopffeld direkt die Zählliste.
     */
    function initInventoryChestPicker() {
        const pickerForm = document.querySelector('[data-inventory-chest-picker]');
        if (!(pickerForm instanceof HTMLFormElement)) {
            return;
        }

        pickerForm.addEventListener('smart-search:select', () => {
            pickerForm.submit();
        });
    }

    /**
     * Initialisiert Live-Deltas, Auf-0-Button und dynamisches Hinzufügen neuer Inventurzeilen.
     */
    function initInventorySheet() {
        const form = document.querySelector('[data-inventory-form]');
        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        const tbody = form.querySelector('[data-inventory-tbody]');
        const summaryEl = document.querySelector('[data-inventory-summary]');
        const addBox = form.querySelector('[data-inventory-add-box]');

        if (!(tbody instanceof HTMLTableSectionElement)) {
            return;
        }

        /**
         * Aktualisiert das Delta einer einzelnen Inventurzeile.
         *
         * @param {HTMLTableRowElement} row
         * @returns {number|null}
         */
        function updateRowDelta(row) {
            const expectedCell = row.querySelector('[data-expected-qty]');
            const qtyInput = row.querySelector('[data-inventory-qty-input]');
            const deltaEl = row.querySelector('[data-inventory-delta]');

            if (
                !(expectedCell instanceof HTMLElement)
                || !(qtyInput instanceof HTMLInputElement)
                || !(deltaEl instanceof HTMLElement)
            ) {
                return null;
            }

            const expectedQty = Number.parseInt(expectedCell.dataset.expectedQty || '0', 10);
            const rawValue = qtyInput.value.trim();

            deltaEl.classList.remove('delta-positive', 'delta-negative', 'delta-neutral');

            if (!/^\d+$/.test(rawValue)) {
                deltaEl.textContent = '–';
                deltaEl.classList.add('delta-neutral');
                return null;
            }

            const countedQty = Number.parseInt(rawValue, 10);
            const delta = countedQty - expectedQty;

            deltaEl.textContent = formatDelta(delta);
            if (delta > 0) {
                deltaEl.classList.add('delta-positive');
            } else if (delta < 0) {
                deltaEl.classList.add('delta-negative');
            } else {
                deltaEl.classList.add('delta-neutral');
            }

            return delta;
        }

        function updateSummary() {
            if (!(summaryEl instanceof HTMLElement)) {
                return;
            }

            const rows = tbody.querySelectorAll('tr[data-inventory-row]');
            let changedCount = 0;

            rows.forEach((rowEl) => {
                if (rowEl instanceof HTMLTableRowElement) {
                    const delta = updateRowDelta(rowEl);
                    if (delta !== null && delta !== 0) {
                        changedCount += 1;
                    }
                }
            });

            const total = rows.length;
            summaryEl.textContent = changedCount > 0
                ? `${total} Position(en) · ${changedCount} Änderung(en)`
                : `${total} Position(en)`;
        }

        function ensureEmptyRowState() {
            const dataRows = tbody.querySelectorAll('tr[data-inventory-row]');
            let emptyRow = tbody.querySelector('tr[data-inventory-empty-row]');

            if (dataRows.length === 0) {
                if (!(emptyRow instanceof HTMLTableRowElement)) {
                    emptyRow = document.createElement('tr');
                    emptyRow.setAttribute('data-inventory-empty-row', '');

                    const td = document.createElement('td');
                    td.colSpan = 7;
                    td.className = 'text-muted empty-table-cell';
                    td.textContent = 'Dieser Lagerplatz ist aktuell leer – füge unten ein vorgefundenes Item hinzu.';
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
         * Erzeugt eine neue Inventurzeile sauber über DOM-APIs (ohne innerHTML).
         *
         * @param {{id: number, label: string, categoryLabel: string, url: string}} itemInfo
         * @param {string} qtyValue
         * @returns {HTMLTableRowElement}
         */
        function buildNewInventoryRow(itemInfo, qtyValue) {
            const tr = document.createElement('tr');
            tr.setAttribute('data-inventory-row', '');
            tr.dataset.itemId = String(itemInfo.id);

            // Spalte 1: Item-Name + "Neu"-Badge
            const tdItem = document.createElement('td');
            const titleDiv = document.createElement('div');
            titleDiv.className = 'table-cell-title';

            const link = document.createElement('a');
            link.href = itemInfo.url || '#';
            const strongName = document.createElement('strong');
            strongName.textContent = itemInfo.label;
            link.appendChild(strongName);
            titleDiv.appendChild(link);

            const newBadge = document.createElement('span');
            newBadge.className = 'badge badge--info';
            newBadge.textContent = 'Neu';
            titleDiv.appendChild(newBadge);

            tdItem.appendChild(titleDiv);
            tr.appendChild(tdItem);

            // Spalte 2: Kategorie
            const tdCat = document.createElement('td');
            tdCat.className = 'text-nowrap';
            const catBadge = document.createElement('span');
            catBadge.className = 'badge badge--neutral';
            catBadge.textContent = itemInfo.categoryLabel || 'Item';
            tdCat.appendChild(catBadge);
            tr.appendChild(tdCat);

            // Spalte 3: Soll (0 bei neu vorgefundenem Item)
            const tdExpected = document.createElement('td');
            tdExpected.className = 'text-right text-nowrap';
            tdExpected.dataset.expectedQty = '0';
            tdExpected.textContent = '0';
            tr.appendChild(tdExpected);

            // Spalte 4: Ist-Eingabe
            const tdCounted = document.createElement('td');
            tdCounted.className = 'text-right';
            const qtyInput = document.createElement('input');
            qtyInput.type = 'number';
            qtyInput.name = `counted[${itemInfo.id}]`;
            qtyInput.min = '0';
            qtyInput.max = '1000000000';
            qtyInput.step = '1';
            qtyInput.required = true;
            qtyInput.className = 'form-control form-control--compact inventory-qty-input';
            qtyInput.value = qtyValue;
            qtyInput.setAttribute('aria-label', `Gezählter Ist-Bestand für ${itemInfo.label}`);
            qtyInput.setAttribute('data-inventory-qty-input', '');
            tdCounted.appendChild(qtyInput);
            tr.appendChild(tdCounted);

            // Spalte 5: Live-Delta
            const tdDelta = document.createElement('td');
            tdDelta.className = 'text-right text-nowrap';
            const deltaStrong = document.createElement('strong');
            deltaStrong.className = 'delta-neutral';
            deltaStrong.setAttribute('data-inventory-delta', '');
            deltaStrong.textContent = '±0';
            tdDelta.appendChild(deltaStrong);
            tr.appendChild(tdDelta);

            // Spalte 6: Zuletzt gezählt
            const tdLastInv = document.createElement('td');
            tdLastInv.className = 'text-nowrap text-muted';
            tdLastInv.textContent = 'Noch nie';
            tr.appendChild(tdLastInv);

            // Spalte 7: Entfernen-Button
            const tdAction = document.createElement('td');
            tdAction.className = 'text-right text-nowrap';
            const removeBtn = document.createElement('button');
            removeBtn.type = 'button';
            removeBtn.className = 'btn btn--danger btn--sm';
            removeBtn.setAttribute('data-inventory-remove-row', '');
            removeBtn.textContent = 'Entfernen';
            tdAction.appendChild(removeBtn);
            tr.appendChild(tdAction);

            return tr;
        }

        // Event-Delegation auf dem Tabellenkörper
        tbody.addEventListener('input', (event) => {
            if (event.target instanceof HTMLInputElement && event.target.hasAttribute('data-inventory-qty-input')) {
                updateSummary();
            }
        });

        tbody.addEventListener('click', (event) => {
            if (!(event.target instanceof HTMLElement)) {
                return;
            }

            const zeroBtn = event.target.closest('[data-inventory-zero-row]');
            if (zeroBtn instanceof HTMLButtonElement) {
                const row = zeroBtn.closest('tr[data-inventory-row]');
                if (row instanceof HTMLTableRowElement) {
                    const input = row.querySelector('[data-inventory-qty-input]');
                    if (input instanceof HTMLInputElement) {
                        input.value = '0';
                        updateSummary();
                        input.focus();
                    }
                }
                return;
            }

            const removeBtn = event.target.closest('[data-inventory-remove-row]');
            if (removeBtn instanceof HTMLButtonElement) {
                const row = removeBtn.closest('tr[data-inventory-row]');
                if (row instanceof HTMLTableRowElement) {
                    row.remove();
                    ensureEmptyRowState();
                    updateSummary();
                }
            }
        });

        // Neues Item zur Zählliste hinzufügen
        if (addBox instanceof HTMLElement) {
            const searchWrap = addBox.querySelector('[data-inventory-add-search]');
            const idInput = addBox.querySelector('[data-smart-search-value]');
            const labelInput = addBox.querySelector('[data-smart-search-input]');
            const qtyInput = addBox.querySelector('[data-inventory-add-qty]');
            const addBtn = addBox.querySelector('[data-inventory-add-btn]');
            const feedbackEl = addBox.querySelector('[data-inventory-add-feedback]');

            /** @type {{id: number, label: string, categoryLabel: string, url: string}|null} */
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
                        url: String(detail.url || '#'),
                    };

                    setFeedback('');
                    if (qtyInput instanceof HTMLInputElement) {
                        qtyInput.focus();
                    }
                });
            }

            function addSelectedRow() {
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
                    setFeedback('Bitte gib eine gezählte Menge (ganze Zahl ab 0) ein.');
                    qtyInput.focus();
                    return;
                }

                const itemId = Number.parseInt(rawId, 10);
                const itemLabel = labelInput.value.trim() || (lastSelectedItem ? lastSelectedItem.label : `Item #${itemId}`);

                // Duplikatprüfung: Falls Item schon in der Zählliste steht, dessen Ist-Wert übernehmen
                const existingRow = tbody.querySelector(`tr[data-inventory-row][data-item-id="${itemId}"]`);
                if (existingRow instanceof HTMLTableRowElement) {
                    const existingInput = existingRow.querySelector('[data-inventory-qty-input]');
                    if (existingInput instanceof HTMLInputElement) {
                        existingInput.value = rawQty;
                        updateSummary();
                        existingInput.focus();
                        existingRow.scrollIntoView({ block: 'nearest' });
                    }
                    setFeedback(`„${itemLabel}“ war bereits in der Zählliste – der Ist-Bestand wurde auf ${rawQty} aktualisiert.`);
                } else {
                    const itemInfo = lastSelectedItem && lastSelectedItem.id === itemId
                        ? lastSelectedItem
                        : { id: itemId, label: itemLabel, categoryLabel: 'Item', url: '#' };

                    const newRow = buildNewInventoryRow(itemInfo, rawQty);
                    tbody.appendChild(newRow);
                    ensureEmptyRowState();
                    updateSummary();
                    setFeedback(`„${itemLabel}“ (${rawQty} Stk.) wurde zur Zählliste hinzugefügt.`);
                }

                idInput.value = '';
                labelInput.value = '';
                qtyInput.value = '';
                lastSelectedItem = null;
                labelInput.focus();
            }

            if (addBtn instanceof HTMLButtonElement) {
                addBtn.addEventListener('click', addSelectedRow);
            }

            if (qtyInput instanceof HTMLInputElement) {
                qtyInput.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        addSelectedRow();
                    }
                });
            }
        }

        // Initiale Berechnung beim Laden (inkl. 422-Fehler-Reloads)
        ensureEmptyRowState();
        updateSummary();
    }

    document.addEventListener('DOMContentLoaded', () => {
        initBookingStockLookup();
        initInventoryChestPicker();
        initInventorySheet();
    });
})();