<?php

declare(strict_types=1);

/**
 * Regal- / Lagerplatz-Generator (/chests/matrix, v0.7.3.4).
 *
 * @var \ValheimWms\Core\View $view
 * @var string $csrfToken
 * @var array{
 *     prefix: string,
 *     row_from: string,
 *     row_to: string,
 *     col_from: string,
 *     col_to: string,
 *     level_from: string,
 *     level_to: string,
 *     separator: string,
 *     location: string,
 *     storage_type: string,
 *     chest_type: string,
 *     chest_count: string,
 *     slot_capacity: string,
 *     notes: string
 * } $formData
 * @var array<string, string> $errors
 * @var array<int, string> $storageTypeOptions
 * @var array<string, string> $chestTypeOptions
 * @var list<string> $existingLocations
 */

$separatorOptions = [
    '-' => 'Bindestrich (z. B. 1-1-1)',
    '.' => 'Punkt (z. B. 1.1.1)',
    '/' => 'Schrägstrich (z. B. 1/1/1)',
    '_' => 'Unterstrich (z. B. 1_1_1)',
    ' ' => 'Leerzeichen (z. B. 1 1 1)',
];
?>

<section class="page-header" aria-labelledby="chest-matrix-heading">
    <div class="page-header-text">
        <h1 id="chest-matrix-heading">Regal / Lagerplatz-Serie anlegen</h1>
        <p class="page-subtitle">
            Mehrere Lagerplätze auf einmal erzeugen (z. B. „Acker 1–3“, „Material 7-1 bis 15-4“ oder „Trophäen 1-1-1 bis 2-3-2“)
        </p>
    </div>
    <div class="row-actions">
        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/chests/create')) ?>">
            Einzelnen Lagerplatz anlegen
        </a>
        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/chests')) ?>">
            Zurück zur Übersicht
        </a>
    </div>
</section>

<?php if (isset($errors['general'])): ?>
    <div class="alert alert--error" role="alert">
        <?= $view->e($errors['general']) ?>
    </div>
<?php elseif ($errors !== []): ?>
    <div class="alert alert--error" role="alert">
        Bitte prüfe die markierten Eingaben und korrigiere die Fehler.
    </div>
<?php endif; ?>

<section class="section" aria-label="Regal-Generator-Formular">
    <form
        class="card"
        method="post"
        action="<?= $view->e($view->url('/chests/matrix')) ?>"
        data-chest-matrix-form
    >
        <input type="hidden" name="_csrf_token" value="<?= $view->e($csrfToken) ?>">

        <div class="card-header">
            <h2 class="card-title">1. Namensschema &amp; Dimensionen (alles optional kombinierbar)</h2>
            <span class="badge badge--neutral">Max. 200 Plätze pro Durchlauf</span>
        </div>

        <div class="form-grid">
            <div class="form-group">
                <label class="form-label" for="matrix-prefix">Präfix / Thema (optional)</label>
                <input
                    id="matrix-prefix"
                    name="prefix"
                    type="text"
                    maxlength="60"
                    class="form-control<?= isset($errors['prefix']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['prefix']) ?>"
                    placeholder="z. B. Trophäen, Material, Acker (oder leer)"
                    aria-invalid="<?= isset($errors['prefix']) ? 'true' : 'false' ?>"
                    data-matrix-prefix
                >
                <?php if (isset($errors['prefix'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['prefix']) ?></p>
                <?php else: ?>
                    <span class="form-help">Steht vor den Koordinaten (leer lassen für reine Nummern wie „1-1-1“).</span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="matrix-separator">Trennzeichen zwischen Dimensionen</label>
                <select
                    id="matrix-separator"
                    name="separator"
                    class="form-control"
                    data-matrix-separator
                >
                    <?php foreach ($separatorOptions as $sepVal => $sepLabel): ?>
                        <option
                            value="<?= $view->e($sepVal) ?>"
                            <?= $formData['separator'] === $sepVal ? 'selected' : '' ?>
                        >
                            <?= $view->e($sepLabel) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <span class="form-help">Wird nur verwendet, wenn mindestens zwei Dimensionen aktiv sind.</span>
            </div>
        </div>

        <div class="form-grid form-section-gap">
            <div class="form-group">
                <label class="form-label" for="matrix-row-from">Zeile / Regal – Von (optional)</label>
                <input
                    id="matrix-row-from"
                    name="row_from"
                    type="number"
                    min="0"
                    max="9999"
                    step="1"
                    class="form-control<?= isset($errors['row']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['row_from']) ?>"
                    placeholder="z. B. 1"
                    data-matrix-row-from
                >
            </div>

            <div class="form-group">
                <label class="form-label" for="matrix-row-to">Zeile / Regal – Bis (optional)</label>
                <input
                    id="matrix-row-to"
                    name="row_to"
                    type="number"
                    min="0"
                    max="9999"
                    step="1"
                    class="form-control<?= isset($errors['row']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['row_to']) ?>"
                    placeholder="z. B. 2 (leer = nur Von-Wert)"
                    data-matrix-row-to
                >
                <?php if (isset($errors['row'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['row']) ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-grid form-section-gap">
            <div class="form-group">
                <label class="form-label" for="matrix-col-from">Säule – Von (optional)</label>
                <input
                    id="matrix-col-from"
                    name="col_from"
                    type="number"
                    min="0"
                    max="9999"
                    step="1"
                    class="form-control<?= isset($errors['col']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['col_from']) ?>"
                    placeholder="z. B. 1 oder 7"
                    data-matrix-col-from
                >
            </div>

            <div class="form-group">
                <label class="form-label" for="matrix-col-to">Säule – Bis (optional)</label>
                <input
                    id="matrix-col-to"
                    name="col_to"
                    type="number"
                    min="0"
                    max="9999"
                    step="1"
                    class="form-control<?= isset($errors['col']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['col_to']) ?>"
                    placeholder="z. B. 3 oder 15"
                    data-matrix-col-to
                >
                <?php if (isset($errors['col'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['col']) ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-grid form-section-gap">
            <div class="form-group">
                <label class="form-label" for="matrix-level-from">Ebene – Von (optional)</label>
                <input
                    id="matrix-level-from"
                    name="level_from"
                    type="number"
                    min="0"
                    max="9999"
                    step="1"
                    class="form-control<?= isset($errors['level']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['level_from']) ?>"
                    placeholder="z. B. 1"
                    data-matrix-level-from
                >
            </div>

            <div class="form-group">
                <label class="form-label" for="matrix-level-to">Ebene – Bis (optional)</label>
                <input
                    id="matrix-level-to"
                    name="level_to"
                    type="number"
                    min="0"
                    max="9999"
                    step="1"
                    class="form-control<?= isset($errors['level']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['level_to']) ?>"
                    placeholder="z. B. 2 oder 4"
                    data-matrix-level-to
                >
                <?php if (isset($errors['level'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['level']) ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="inventory-add-box form-section-gap" data-matrix-preview-box>
            <div class="crafting-ingredient__header">
                <strong class="inventory-add-box__title">Live-Vorschau der erzeugten Lagerplätze</strong>
                <span class="badge badge--info" data-matrix-preview-count>0 Lagerplätze</span>
            </div>
            <p class="form-help" data-matrix-preview-list aria-live="polite">
                Gib ein Präfix und/oder mindestens eine Dimension (Zeile, Säule, Ebene) ein, um die Vorschau zu sehen.
            </p>
        </div>

        <div class="card-header form-section-gap">
            <h2 class="card-title">2. Gemeinsame Eigenschaften aller erzeugten Lagerplätze</h2>
        </div>

        <div class="form-grid">
            <div class="form-group">
                <label class="form-label" for="matrix-location">Standort / Bereich (optional)</label>
                <input
                    id="matrix-location"
                    name="location"
                    type="text"
                    maxlength="100"
                    list="matrix-locations-datalist"
                    class="form-control<?= isset($errors['location']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['location']) ?>"
                    placeholder="z. B. Hauptlager, Acker Hauptinsel, Werkstatt"
                >
                <datalist id="matrix-locations-datalist">
                    <?php foreach ($existingLocations as $loc): ?>
                        <option value="<?= $view->e($loc) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
                <?php if (isset($errors['location'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['location']) ?></p>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="matrix-storage-type">
                    Lagerplatz-Typ <span class="required-mark" aria-hidden="true">*</span>
                </label>
                <select
                    id="matrix-storage-type"
                    name="storage_type"
                    required
                    class="form-control<?= isset($errors['storage_type']) ? ' is-invalid' : '' ?>"
                >
                    <?php foreach ($storageTypeOptions as $stId => $stLabel): ?>
                        <option
                            value="<?= $view->e((string) $stId) ?>"
                            <?= $formData['storage_type'] === (string) $stId ? 'selected' : '' ?>
                        >
                            <?= $view->e($stLabel) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['storage_type'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['storage_type']) ?></p>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="matrix-chest-type">
                    Kistentyp <span class="required-mark" aria-hidden="true">*</span>
                </label>
                <select
                    id="matrix-chest-type"
                    name="chest_type"
                    required
                    class="form-control<?= isset($errors['chest_type']) ? ' is-invalid' : '' ?>"
                >
                    <?php foreach ($chestTypeOptions as $ctVal => $ctLabel): ?>
                        <option
                            value="<?= $view->e($ctVal) ?>"
                            <?= $formData['chest_type'] === $ctVal ? 'selected' : '' ?>
                        >
                            <?= $view->e($ctLabel) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['chest_type'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['chest_type']) ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-grid form-section-gap">
            <div class="form-group">
                <label class="form-label" for="matrix-chest-count">
                    Kisten pro Lagerplatz <span class="required-mark" aria-hidden="true">*</span>
                </label>
                <input
                    id="matrix-chest-count"
                    name="chest_count"
                    type="number"
                    min="1"
                    max="1000"
                    step="1"
                    required
                    class="form-control<?= isset($errors['chest_count']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['chest_count']) ?>"
                >
                <?php if (isset($errors['chest_count'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['chest_count']) ?></p>
                <?php else: ?>
                    <span class="form-help">Üblicherweise 1 pro Koordinate (oder mehr für Cluster).</span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="matrix-slot-capacity">Slots pro Lagerplatz (optional)</label>
                <input
                    id="matrix-slot-capacity"
                    name="slot_capacity"
                    type="number"
                    min="1"
                    max="65535"
                    step="1"
                    class="form-control<?= isset($errors['slot_capacity']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['slot_capacity']) ?>"
                    placeholder="Automatisch (Typ × Anzahl)"
                >
                <?php if (isset($errors['slot_capacity'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['slot_capacity']) ?></p>
                <?php else: ?>
                    <span class="form-help">Leer lassen für automatische Berechnung.</span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="matrix-notes">Notiz (optional)</label>
                <input
                    id="matrix-notes"
                    name="notes"
                    type="text"
                    maxlength="2000"
                    class="form-control<?= isset($errors['notes']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['notes']) ?>"
                    placeholder="Optionale gemeinsame Notiz …"
                >
                <?php if (isset($errors['notes'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['notes']) ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn--primary" data-matrix-submit-btn>
                Lagerplätze anlegen
            </button>
            <a class="btn btn--secondary" href="<?= $view->e($view->url('/chests')) ?>">
                Abbrechen
            </a>
        </div>
    </form>
</section>