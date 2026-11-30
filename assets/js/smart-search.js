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
    function initSmartSearch(container) {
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

        instanceCounter += 1;
        const idPrefix = listbox.id || `smart-search-list-${instanceCounter}`;
        listbox.id = idPrefix;
        input.setAttribute('aria-controls', idPrefix);

        /** @type {Array<{id: number, type: string, typeLabel: string, label: string, sublabel: string, meta: string, url: string}>} */
        let currentResults = [];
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

        function renderResults(results, query) {
            currentResults = results;
            activeIndex = -1;
            input.removeAttribute('aria-activedescendant');
            listbox.replaceChildren();

            if (results.length === 0) {
                if (query.trim().length < Math.max(1, minChars)) {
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
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                if (!isOpen() && currentResults.length > 0) {
                    openList();
                }
                if (isOpen()) {
                    setActiveIndex(activeIndex + 1);
                }
                return;
            }

            if (event.key === 'ArrowUp') {
                event.preventDefault();
                if (isOpen()) {
                    setActiveIndex(activeIndex <= 0 ? currentResults.length - 1 : activeIndex - 1);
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

            if (event.key === 'Enter') {
                if (isOpen() && activeIndex >= 0 && currentResults[activeIndex]) {
                    event.preventDefault();
                    selectResult(currentResults[activeIndex]);
                } else if (mode === 'navigate' && isOpen() && currentResults.length > 0) {
                    event.preventDefault();
                    selectResult(currentResults[0]);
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
        document.querySelectorAll('[data-smart-search]').forEach((el) => {
            if (el instanceof HTMLElement) {
                initSmartSearch(el);
            }
        });
    });
})();