/**
 * Valheim WMS - Live-Vorschau für den Regal- / Lagerplatz-Generator (/chests/matrix, v0.7.3.4).
 *
 * 100 % CSP-konform (kein innerHTML, keine Inline-Styles).
 */
(() => {
    'use strict';

    const MAX_PER_BATCH = 200;
    const MAX_NAME_LENGTH = 100;

    /**
     * Parst ein optionales Von-/Bis-Zahlenpaar analog zu ChestController::parseMatrixRange().
     *
     * @param {string} rawFrom
     * @param {string} rawTo
     * @param {string} label
     * @returns {{range: {from: number, to: number}|null, error: string|null}}
     */
    function parseRange(rawFrom, rawTo, label) {
        const fromStr = rawFrom.trim();
        const toStr = rawTo.trim();

        if (fromStr === '' && toStr === '') {
            return { range: null, error: null };
        }

        if (fromStr === '' && toStr !== '') {
            return { range: null, error: `Bitte bei „${label}“ auch einen Startwert („Von“) angeben.` };
        }

        const effectiveToStr = toStr !== '' ? toStr : fromStr;

        if (!/^\d+$/.test(fromStr) || !/^\d+$/.test(effectiveToStr)) {
            return { range: null, error: `„${label}“ darf nur ganze Zahlen ab 0 enthalten.` };
        }

        const from = Number.parseInt(fromStr, 10);
        const to = Number.parseInt(effectiveToStr, 10);

        if (from > 9999 || to > 9999) {
            return { range: null, error: `„${label}“ darf maximal bis 9.999 reichen.` };
        }

        if (to < from) {
            return { range: null, error: `Bei „${label}“ darf „Bis“ (${to}) nicht kleiner als „Von“ (${from}) sein.` };
        }

        return { range: { from, to }, error: null };
    }

    /**
     * Erzeugt die Namensliste analog zu ChestController::generateMatrixNames().
     *
     * @param {string} prefix
     * @param {{from: number, to: number}|null} rowRange
     * @param {{from: number, to: number}|null} colRange
     * @param {{from: number, to: number}|null} levelRange
     * @param {string} separator
     * @returns {string[]}
     */
    function buildNames(prefix, rowRange, colRange, levelRange, separator) {
        /** @type {Array<number|null>} */
        const rows = [];
        if (rowRange) {
            for (let r = rowRange.from; r <= rowRange.to; r += 1) {
                rows.push(r);
            }
        } else {
            rows.push(null);
        }

        /** @type {Array<number|null>} */
        const cols = [];
        if (colRange) {
            for (let c = colRange.from; c <= colRange.to; c += 1) {
                cols.push(c);
            }
        } else {
            cols.push(null);
        }

        /** @type {Array<number|null>} */
        const levels = [];
        if (levelRange) {
            for (let l = levelRange.from; l <= levelRange.to; l += 1) {
                levels.push(l);
            }
        } else {
            levels.push(null);
        }

        /** @type {string[]} */
        const names = [];
        rows.forEach((r) => {
            cols.forEach((c) => {
                levels.forEach((l) => {
                    /** @type {string[]} */
                    const coords = [];
                    if (r !== null) {
                        coords.push(String(r));
                    }
                    if (c !== null) {
                        coords.push(String(c));
                    }
                    if (l !== null) {
                        coords.push(String(l));
                    }

                    const coordStr = coords.join(separator);
                    if (prefix !== '' && coordStr !== '') {
                        names.push(`${prefix} ${coordStr}`);
                    } else if (prefix !== '') {
                        names.push(prefix);
                    } else if (coordStr !== '') {
                        names.push(coordStr);
                    }
                });
            });
        });

        return names;
    }

    document.addEventListener('DOMContentLoaded', () => {
        const form = document.querySelector('[data-chest-matrix-form]');
        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        const prefixInput = form.querySelector('[data-matrix-prefix]');
        const separatorSelect = form.querySelector('[data-matrix-separator]');
        const rowFromInput = form.querySelector('[data-matrix-row-from]');
        const rowToInput = form.querySelector('[data-matrix-row-to]');
        const colFromInput = form.querySelector('[data-matrix-col-from]');
        const colToInput = form.querySelector('[data-matrix-col-to]');
        const levelFromInput = form.querySelector('[data-matrix-level-from]');
        const levelToInput = form.querySelector('[data-matrix-level-to]');
        const countBadge = form.querySelector('[data-matrix-preview-count]');
        const previewList = form.querySelector('[data-matrix-preview-list]');
        const submitBtn = form.querySelector('[data-matrix-submit-btn]');

        if (
            !(prefixInput instanceof HTMLInputElement)
            || !(separatorSelect instanceof HTMLSelectElement)
            || !(rowFromInput instanceof HTMLInputElement)
            || !(rowToInput instanceof HTMLInputElement)
            || !(colFromInput instanceof HTMLInputElement)
            || !(colToInput instanceof HTMLInputElement)
            || !(levelFromInput instanceof HTMLInputElement)
            || !(levelToInput instanceof HTMLInputElement)
            || !(countBadge instanceof HTMLElement)
            || !(previewList instanceof HTMLElement)
        ) {
            return;
        }

        function setBadge(text, variant) {
            countBadge.textContent = text;
            countBadge.classList.remove('badge--info', 'badge--success', 'badge--warning', 'badge--error', 'badge--neutral');
            countBadge.classList.add(variant);
        }

        function updatePreview() {
            const prefix = prefixInput.value.trim();
            const separator = separatorSelect.value || '-';

            const rowRes = parseRange(rowFromInput.value, rowToInput.value, 'Zeile / Regal');
            const colRes = parseRange(colFromInput.value, colToInput.value, 'Säule');
            const levelRes = parseRange(levelFromInput.value, levelToInput.value, 'Ebene');

            const firstError = rowRes.error || colRes.error || levelRes.error;
            if (firstError !== null) {
                setBadge('Ungültige Eingabe', 'badge--error');
                previewList.textContent = firstError;
                if (submitBtn instanceof HTMLButtonElement) {
                    submitBtn.disabled = true;
                    submitBtn.textContent = 'Lagerplätze anlegen';
                }
                return;
            }

            if (prefix === '' && !rowRes.range && !colRes.range && !levelRes.range) {
                setBadge('0 Lagerplätze', 'badge--neutral');
                previewList.textContent = 'Gib ein Präfix und/oder mindestens eine Dimension (Zeile, Säule, Ebene) ein, um die Vorschau zu sehen.';
                if (submitBtn instanceof HTMLButtonElement) {
                    submitBtn.disabled = false;
                    submitBtn.textContent = 'Lagerplätze anlegen';
                }
                return;
            }

            let plannedCount = 1;
            [rowRes.range, colRes.range, levelRes.range].forEach((r) => {
                if (r) {
                    plannedCount *= (r.to - r.from + 1);
                }
            });

            if (plannedCount > MAX_PER_BATCH) {
                setBadge(`${plannedCount} Lagerplätze (zu viele)`, 'badge--error');
                previewList.textContent = `Es würden ${plannedCount} Lagerplätze erzeugt – pro Durchlauf sind maximal ${MAX_PER_BATCH} zulässig.`;
                if (submitBtn instanceof HTMLButtonElement) {
                    submitBtn.disabled = true;
                    submitBtn.textContent = 'Limit überschritten';
                }
                return;
            }

            const names = buildNames(prefix, rowRes.range, colRes.range, levelRes.range, separator);
            const tooLong = names.some((n) => n.length > MAX_NAME_LENGTH);
            if (tooLong) {
                setBadge('Name zu lang', 'badge--error');
                previewList.textContent = `Mindestens ein generierter Lagerplatzname überschreitet ${MAX_NAME_LENGTH} Zeichen.`;
                if (submitBtn instanceof HTMLButtonElement) {
                    submitBtn.disabled = true;
                    submitBtn.textContent = 'Lagerplätze anlegen';
                }
                return;
            }

            const countText = names.length === 1 ? '1 Lagerplatz' : `${names.length} Lagerplätze`;
            setBadge(countText, 'badge--success');

            if (names.length <= 12) {
                previewList.textContent = names.join(', ');
            } else {
                const head = names.slice(0, 6).join(', ');
                const tail = names.slice(-3).join(', ');
                previewList.textContent = `${head} … ${tail}`;
            }

            if (submitBtn instanceof HTMLButtonElement) {
                submitBtn.disabled = false;
                submitBtn.textContent = `${countText} anlegen`;
            }
        }

        [
            prefixInput,
            separatorSelect,
            rowFromInput,
            rowToInput,
            colFromInput,
            colToInput,
            levelFromInput,
            levelToInput,
        ].forEach((el) => {
            el.addEventListener('input', updatePreview);
            el.addEventListener('change', updatePreview);
        });

        updatePreview();
    });
})();