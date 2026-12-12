/**
 * Valheim WMS - Einheitliche intelligente Live-Suche (ADR-0002).
 *
 * Unterstützte Modi über `data-mode`:
 * - "navigate": Auswahl springt direkt zur Ziel-URL (z. B. globale Header-Suche).
 * - "filter":   Auswahl übernimmt das Label ins Suchfeld und sendet das Filter-Formular ab.
 * - "select":   Auswahl schreibt die ID ins versteckte `[data-smart-search-value]`-Feld
 *               und feuert das Custom-Event `smart-search:select` (für Formulare ab v0.3.0).
 */
(() => {
    'use strict';

    const DEBOUNCE_MS = 140;
    let instanceCounter = 0;

    /**
     * Initialisiert das globale `<dialog>`-Modal zum schnellen Anlegen fehlender Items.
     *
     * @returns {{open: (initialName: string, returnFocusEl: HTMLElement, onCreated: (item: any) => void) => void}|null}
     */
    function createQuickCreateHandler(entityType, payloadKey) {
        const dialog = document.querySelector(`[data-quick-create-dialog="${entityType}"]`);
        if (!(dialog instanceof HTMLDialogElement)) {
            return null;
        }

        const endpoint = dialog.dataset.endpoint || '';
        const form = dialog.querySelector('[data-quick-create-form]');
        const errorBox = dialog.querySelector('[data-quick-create-error]');
        const nameInput = dialog.querySelector('[data-quick-create-name]');
        const submitBtn = dialog.querySelector('[data-quick-create-submit]');

        if (!endpoint || !(form instanceof HTMLFormElement) || !(nameInput instanceof HTMLInputElement)) {
            return null;
        }

        /** @type {((item: any) => void)|null} */
        let activeCallback = null;
        /** @type {HTMLElement|null} */
        let returnTarget = null;
        let isSubmitting = false;

        function clearErrors() {
            if (errorBox instanceof HTMLElement) {
                errorBox.hidden = true;
                errorBox.textContent = '';
            }

            form.querySelectorAll('[data-quick-create-field-error]').forEach((el) => {
                if (el instanceof HTMLElement) {
                    el.hidden = true;
                    el.textContent = '';
                }
            });

            form.querySelectorAll('.is-invalid').forEach((el) => {
                el.classList.remove('is-invalid');
            });
        }

        function setGeneralError(message) {
            if (errorBox instanceof HTMLElement) {
                errorBox.textContent = message;
                errorBox.hidden = false;
            }
        }

        function applyFieldErrors(errors) {
            if (!errors || typeof errors !== 'object') {
                return;
            }

            Object.entries(errors).forEach(([field, message]) => {
                const msgText = String(message || '');
                const fieldErr = form.querySelector(`[data-quick-create-field-error="${field}"]`);
                if (fieldErr instanceof HTMLElement) {
                    fieldErr.textContent = msgText;
                    fieldErr.hidden = false;
                }

                const control = form.elements.namedItem(field);
                if (control instanceof HTMLElement) {
                    control.classList.add('is-invalid');
                }
            });
        }

        function closeDialog(restoreFocus) {
            if (dialog.open) {
                dialog.close();
            }
            if (restoreFocus && returnTarget && returnTarget.isConnected) {
                returnTarget.focus();
            }
        }

        dialog.querySelectorAll('[data-quick-create-close]').forEach((btn) => {
            btn.addEventListener('click', () => {
                closeDialog(true);
            });
        });

        dialog.addEventListener('click', (event) => {
            if (event.target === dialog) {
                closeDialog(true);
            }
        });

        dialog.addEventListener('cancel', () => {
            if (returnTarget && returnTarget.isConnected) {
                window.setTimeout(() => returnTarget?.focus(), 0);
            }
        });

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (isSubmitting) {
                return;
            }

            clearErrors();
            isSubmitting = true;
            if (submitBtn instanceof HTMLButtonElement) {
                submitBtn.disabled = true;
            }

            try {
                const response = await fetch(endpoint, {
                    method: 'POST',
                    headers: { Accept: 'application/json' },
                    body: new FormData(form),
                });

                const payload = await response.json().catch(() => null);
                if (!response.ok || !payload || !payload.ok || !payload[payloadKey]) {
                    setGeneralError(
                        payload && payload.message
                            ? String(payload.message)
                            : 'Der Eintrag konnte nicht gespeichert werden.'
                    );
                    applyFieldErrors(payload ? payload.errors : null);
                    return;
                }

                const callback = activeCallback;
                const createdEntity = payload[payloadKey];
                activeCallback = null;
                closeDialog(false);

                if (typeof callback === 'function') {
                    callback(createdEntity);
                }
            } catch {
                setGeneralError('Netzwerkfehler beim Speichern.');
            } finally {
                isSubmitting = false;
                if (submitBtn instanceof HTMLButtonElement) {
                    submitBtn.disabled = false;
                }
            }
        });

        return {
            open(initialName, returnFocusEl, onCreated) {
                form.reset();
                clearErrors();
                nameInput.value = initialName.trim();
                returnTarget = returnFocusEl;
                activeCallback = onCreated;

                dialog.showModal();
                nameInput.focus();
                nameInput.select();
            },
        };
    }

    /**
     * Erzeugt den Label-Knoten mit XSS-sicherer `<mark>`-Hervorhebung (ohne innerHTML).
     *
     * @param {string} text
     * @param {string} query
     * @returns {DocumentFragment}
     */
    function buildHighlightedFragment(text, query) {
        const fragment = document.createDocumentFragment();
        const trimmedQuery = query.trim();

        if (!trimmedQuery) {
            fragment.appendChild(document.createTextNode(text));
            return fragment;
        }

        const lowerText = text.toLowerCase();
        const lowerQuery = trimmedQuery.toLowerCase();
        const matchIndex = lowerText.indexOf(lowerQuery);

        if (matchIndex === -1) {
            fragment.appendChild(document.createTextNode(text));
            return fragment;
        }

        if (matchIndex > 0) {
            fragment.appendChild(document.createTextNode(text.slice(0, matchIndex)));
        }

        const mark = document.createElement('mark');
        mark.className = 'smart-search__mark';
        mark.textContent = text.slice(matchIndex, matchIndex + trimmedQuery.length);
        fragment.appendChild(mark);

        const afterIndex = matchIndex + trimmedQuery.length;
        if (afterIndex < text.length) {
            fragment.appendChild(document.createTextNode(text.slice(afterIndex)));
        }

        return fragment;
    }

    /**
     * Initialisiert genau eine `[data-smart-search]`-Instanz.
     *
     * @param {HTMLElement} container
     */
    function initSmartSearch(container, quickCreateHandlers) {
        const input = container.querySelector('[data-smart-search-input]');
        const listbox = container.querySelector('[data-smart-search-list]');
        const hiddenValueInput = container.querySelector('[data-smart-search-value]');

        if (!(input instanceof HTMLInputElement) || !(listbox instanceof HTMLElement)) {
            return;
        }

        const endpoint = container.dataset.endpoint || '';
        if (!endpoint) {
            return;
        }

        const mode = container.dataset.mode || 'filter';
        const minChars = Number.parseInt(container.dataset.minChars || (mode === 'select' ? '0' : '1'), 10);
        const limit = Number.parseInt(container.dataset.limit || '8', 10);
        const showTypeBadge = container.dataset.showType === '1' || mode === 'navigate';
        const quickCreateType = container.dataset.quickCreate || '';
        const activeQuickCreateHandler = (quickCreateType !== '' && mode === 'select' && quickCreateHandlers)
            ? (quickCreateHandlers[quickCreateType] || null)
            : null;
        const quickCreateEnabled = activeQuickCreateHandler !== null;

        instanceCounter += 1;
        const idPrefix = listbox.id || `smart-search-list-${instanceCounter}`;
        listbox.id = idPrefix;
        input.setAttribute('aria-controls', idPrefix);

        /** @type {Array<{id: number, type: string, typeLabel: string, label: string, sublabel: string, meta: string, url: string}>} */
        let currentResults = [];
        let quickCreateQuery = null;
        let activeIndex = -1;
        let debounceTimer = null;
        /** @type {AbortController|null} */
        let abortController = null;

        function isOpen() {
            return !listbox.hidden;
        }

        function closeList() {
            listbox.hidden = true;
            activeIndex = -1;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
        }

        function openList() {
            listbox.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        }

        function setActiveIndex(nextIndex) {
            const options = listbox.querySelectorAll('[role="option"]');
            if (options.length === 0) {
                activeIndex = -1;
                input.removeAttribute('aria-activedescendant');
                return;
            }

            if (nextIndex < 0) {
                nextIndex = options.length - 1;
            } else if (nextIndex >= options.length) {
                nextIndex = 0;
            }

            activeIndex = nextIndex;

            options.forEach((optionEl, idx) => {
                const isSelected = idx === activeIndex;
                optionEl.classList.toggle('is-active', isSelected);
                optionEl.setAttribute('aria-selected', isSelected ? 'true' : 'false');
                if (isSelected) {
                    input.setAttribute('aria-activedescendant', optionEl.id);
                    optionEl.scrollIntoView({ block: 'nearest' });
                }
            });
        }

        function selectResult(result) {
            closeList();

            if (mode === 'navigate') {
                if (result.url) {
                    window.location.assign(result.url);
                }
                return;
            }

            input.value = result.label;

            if (mode === 'select') {
                if (hiddenValueInput instanceof HTMLInputElement) {
                    hiddenValueInput.value = String(result.id);
                }
                container.dispatchEvent(new CustomEvent('smart-search:select', {
                    bubbles: true,
                    detail: result,
                }));
                return;
            }

            // Standardmodus "filter": zugehöriges Filterformular direkt absenden
            const form = input.form;
            if (form) {
                form.submit();
            }
        }

        function triggerQuickCreate(queryText) {
            if (!quickCreateEnabled || !activeQuickCreateHandler) {
                return;
            }

            closeList();
            activeQuickCreateHandler.open(queryText, input, (createdEntity) => {
                selectResult(createdEntity);
            });
        }

        function renderResults(results, query) {
            const trimmedQuery = query.trim();
            const lowerQuery = trimmedQuery.toLowerCase();
            const hasExactMatch = trimmedQuery !== '' && results.some(
                (r) => String(r.label || '').trim().toLowerCase() === lowerQuery
            );

            currentResults = results;
            quickCreateQuery = (quickCreateEnabled && trimmedQuery !== '' && !hasExactMatch)
                ? trimmedQuery
                : null;
            activeIndex = -1;
            input.removeAttribute('aria-activedescendant');
            listbox.replaceChildren();

            if (results.length === 0 && quickCreateQuery === null) {
                if (trimmedQuery.length < Math.max(1, minChars)) {
                    closeList();
                    return;
                }

                const emptyItem = document.createElement('li');
                emptyItem.className = 'smart-search__empty';
                emptyItem.setAttribute('role', 'presentation');
                emptyItem.textContent = 'Keine passenden Treffer gefunden';
                listbox.appendChild(emptyItem);
                openList();
                return;
            }

            results.forEach((result, idx) => {
                const option = document.createElement('li');
                option.id = `${idPrefix}-opt-${idx}`;
                option.className = 'smart-search__option';
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', 'false');

                const mainCol = document.createElement('div');
                mainCol.className = 'smart-search__main';

                const titleRow = document.createElement('div');
                titleRow.className = 'smart-search__title-row';

                const labelSpan = document.createElement('span');
                labelSpan.className = 'smart-search__label';
                labelSpan.appendChild(buildHighlightedFragment(result.label, query));
                titleRow.appendChild(labelSpan);

                if (showTypeBadge && result.typeLabel) {
                    const typeSpan = document.createElement('span');
                    typeSpan.className = 'smart-search__type';
                    typeSpan.textContent = result.typeLabel;
                    titleRow.appendChild(typeSpan);
                }

                mainCol.appendChild(titleRow);

                if (result.sublabel) {
                    const subSpan = document.createElement('span');
                    subSpan.className = 'smart-search__sublabel';
                    subSpan.textContent = result.sublabel;
                    mainCol.appendChild(subSpan);
                }

                option.appendChild(mainCol);

                if (result.meta) {
                    const metaSpan = document.createElement('span');
                    metaSpan.className = 'smart-search__meta';
                    metaSpan.textContent = result.meta;
                    option.appendChild(metaSpan);
                }

                // mousedown + preventDefault verhindert, dass blur die Liste vor dem Klick schließt
                option.addEventListener('mousedown', (event) => {
                    event.preventDefault();
                    selectResult(result);
                });

                option.addEventListener('mouseenter', () => {
                    setActiveIndex(idx);
                });

                listbox.appendChild(option);
            });

            if (quickCreateQuery !== null) {
                const createIdx = results.length;
                const createQuery = quickCreateQuery;
                const createOption = document.createElement('li');
                createOption.id = `${idPrefix}-opt-${createIdx}`;
                createOption.className = 'smart-search__option smart-search__option--create';
                createOption.setAttribute('role', 'option');
                createOption.setAttribute('aria-selected', 'false');

                const createMain = document.createElement('div');
                createMain.className = 'smart-search__main';

                const entityNoun = quickCreateType === 'chest' ? 'Lagerplatz' : 'Item';
                const createLabel = document.createElement('span');
                createLabel.className = 'smart-search__label smart-search__label--create';
                createLabel.textContent = `+ ${entityNoun} „${createQuery}“ neu anlegen`;
                createMain.appendChild(createLabel);

                const createSub = document.createElement('span');
                createSub.className = 'smart-search__sublabel';
                createSub.textContent = 'Öffnet Kurzformular ohne die aktuelle Eingabe zu verlieren';
                createMain.appendChild(createSub);

                createOption.appendChild(createMain);

                createOption.addEventListener('mousedown', (event) => {
                    event.preventDefault();
                    triggerQuickCreate(createQuery);
                });

                createOption.addEventListener('mouseenter', () => {
                    setActiveIndex(createIdx);
                });

                listbox.appendChild(createOption);
            }

            openList();
        }

        function shouldIncludeInactive() {
            if (container.dataset.includeInactive === '1') {
                return true;
            }
            const form = input.form;
            if (!form) {
                return false;
            }
            const checkbox = form.querySelector('input[name="inactive"]');
            return checkbox instanceof HTMLInputElement && checkbox.checked;
        }

        async function fetchSuggestions(rawQuery) {
            const query = rawQuery.trim();

            if (query.length < minChars) {
                if (abortController) {
                    abortController.abort();
                    abortController = null;
                }
                currentResults = [];
                closeList();
                return;
            }

            if (abortController) {
                abortController.abort();
            }
            abortController = new AbortController();

            const requestUrl = new URL(endpoint, window.location.origin);
            requestUrl.searchParams.set('q', query);
            requestUrl.searchParams.set('limit', String(limit));
            if (shouldIncludeInactive()) {
                requestUrl.searchParams.set('include_inactive', '1');
            }
            if (container.dataset.putawayOnly === '1') {
                requestUrl.searchParams.set('putaway_only', '1');
            }
            if (container.dataset.excludeChestId) {
                requestUrl.searchParams.set('exclude_chest_id', container.dataset.excludeChestId);
            }

            try {
                const response = await fetch(requestUrl.toString(), {
                    method: 'GET',
                    headers: { Accept: 'application/json' },
                    signal: abortController.signal,
                });

                if (!response.ok) {
                    closeList();
                    return;
                }

                const payload = await response.json();
                const results = Array.isArray(payload.results) ? payload.results : [];
                renderResults(results, query);
            } catch (error) {
                if (error instanceof DOMException && error.name === 'AbortError') {
                    return;
                }
                closeList();
            }
        }

        function scheduleFetch() {
            if (debounceTimer !== null) {
                window.clearTimeout(debounceTimer);
            }

            debounceTimer = window.setTimeout(() => {
                debounceTimer = null;
                fetchSuggestions(input.value);
            }, DEBOUNCE_MS);
        }

        input.addEventListener('input', () => {
            if (mode === 'select' && hiddenValueInput instanceof HTMLInputElement) {
                hiddenValueInput.value = '';
            }
            scheduleFetch();
        });

        input.addEventListener('focus', () => {
            if (input.value.trim().length >= minChars) {
                fetchSuggestions(input.value);
            }
        });

        input.addEventListener('keydown', (event) => {
            const optionCount = listbox.querySelectorAll('[role="option"]').length;

            if (event.key === 'ArrowDown') {
                event.preventDefault();
                if (!isOpen() && optionCount > 0) {
                    openList();
                }
                if (isOpen()) {
                    setActiveIndex(activeIndex + 1);
                }
                return;
            }

            if (event.key === 'ArrowUp') {
                event.preventDefault();
                if (isOpen() && optionCount > 0) {
                    setActiveIndex(activeIndex <= 0 ? optionCount - 1 : activeIndex - 1);
                }
                return;
            }

            if (event.key === 'Escape') {
                if (isOpen()) {
                    event.preventDefault();
                    closeList();
                }
                return;
            }

            if (event.key === 'Tab' && !event.shiftKey && isOpen() && mode === 'select') {
                const hasTypedQuery = input.value.trim() !== '';

                if (activeIndex >= 0 && currentResults[activeIndex]) {
                    selectResult(currentResults[activeIndex]);
                    if (document.activeElement !== input) {
                        event.preventDefault();
                    }
                    return;
                }

                if (activeIndex === currentResults.length && quickCreateQuery !== null) {
                    event.preventDefault();
                    triggerQuickCreate(quickCreateQuery);
                    return;
                }

                if (hasTypedQuery && currentResults.length > 0) {
                    selectResult(currentResults[0]);
                    if (document.activeElement !== input) {
                        event.preventDefault();
                    }
                    return;
                }

                if (hasTypedQuery && quickCreateQuery !== null) {
                    event.preventDefault();
                    triggerQuickCreate(quickCreateQuery);
                    return;
                }

                // Leeres optionales Feld ohne Auswahl: Liste nur schließen und normal weiter-tabben
                closeList();
                return;
            }

            if (event.key === 'Enter' && isOpen()) {
                event.preventDefault();

                // 1. Explizit per Pfeiltaste markierte Option immer direkt ausführen
                if (activeIndex >= 0 && currentResults[activeIndex]) {
                    selectResult(currentResults[activeIndex]);
                    return;
                }

                if (activeIndex === currentResults.length && quickCreateQuery !== null) {
                    triggerQuickCreate(quickCreateQuery);
                    return;
                }

                // 2. Listenfilter ohne Auswahl: Suchbegriff unverändert belassen und komplette Trefferliste laden
                if (mode === 'filter') {
                    closeList();
                    if (input.form) {
                        input.form.submit();
                    }
                    return;
                }

                // 3. Globale Header-Suche ohne Auswahl: bei mehreren Treffern desselben Typs in die gefilterte Liste springen
                if (mode === 'navigate' && currentResults.length > 0) {
                    const topResult = currentResults[0];
                    const sameTypeCount = currentResults.filter((r) => r.type === topResult.type).length;

                    if (sameTypeCount > 1 && topResult.url) {
                        const listBaseUrl = topResult.url.replace(/\/\d+(?:\/.*)?$/, '');
                        const targetUrl = new URL(listBaseUrl, window.location.origin);
                        targetUrl.searchParams.set('q', input.value.trim());
                        closeList();
                        window.location.assign(targetUrl.toString());
                        return;
                    }

                    selectResult(topResult);
                    return;
                }

                // 4. Schreib-Formulare (mode="select"): niemals äußeres Formular absenden
                if (currentResults.length > 0) {
                    selectResult(currentResults[0]);
                } else if (quickCreateQuery !== null) {
                    triggerQuickCreate(quickCreateQuery);
                }
            }
        });

        input.addEventListener('blur', () => {
            // Kurzer Delay erlaubt Fokuswechsel innerhalb der Komponente
            window.setTimeout(() => {
                if (!container.contains(document.activeElement)) {
                    closeList();
                }
            }, 100);
        });

        document.addEventListener('click', (event) => {
            if (event.target instanceof Node && !container.contains(event.target)) {
                closeList();
            }
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        const quickCreateHandlers = {
            item: createQuickCreateHandler('item', 'item'),
            chest: createQuickCreateHandler('chest', 'chest'),
        };

        document.querySelectorAll('[data-smart-search]').forEach((el) => {
            if (el instanceof HTMLElement) {
                initSmartSearch(el, quickCreateHandlers);
            }
        });
    });
})();