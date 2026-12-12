<?php

declare(strict_types=1);

/**
 * Gemeinsames Formular zum Anlegen und Bearbeiten eines Lagerplatzes (/chests/create & /chests/{id}/edit).
 *
 * @var \ValheimWms\Core\View $view
 * @var string $csrfToken
 * @var bool $isEdit
 * @var \ValheimWms\Model\Chest|null $chest
 * @var array{
 *     name: string,
 *     code: string,
 *     location: string,
 *     storage_type: string,
 *     chest_type: string,
 *     chest_count: string,
 *     slot_capacity: string,
 *     notes: string
 * } $formData
 * @var array<string, string> $errors
 * @var array<int, string> $storageTypeOptions
 * @var list<array{id: int, label: string, description: string, badgeClass: string}> $storageTypeDetails
 * @var array<string, string> $chestTypeOptions
 * @var list<string> $existingLocations
 */

$actionUrl = ($isEdit && $chest !== null)
    ? $view->url('/chests/' . $chest->id . '/edit')
    : $view->url('/chests/create');

$heading = $isEdit ? 'Lagerplatz bearbeiten' : 'Neuer Lagerplatz';
$subtitle = ($isEdit && $chest !== null)
    ? 'Stammdaten von „' . $chest->name . '“ anpassen'
    : 'Frei benennbaren Lagerplatz (einzelne Kiste oder Kisten-Gruppe) anlegen';
?>

<section class="page-header" aria-labelledby="chest-form-heading">
    <div class="page-header-text">
        <h1 id="chest-form-heading"><?= $view->e($heading) ?></h1>
        <p class="page-subtitle"><?= $view->e($subtitle) ?></p>
    </div>
    <div>
        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/chests')) ?>">
            Zurück zur Übersicht
        </a>
    </div>
</section>

<?php if ($errors !== []): ?>
    <div class="alert alert--error" role="alert">
        Bitte prüfe die markierten Eingaben und korrigiere die Fehler.
    </div>
<?php endif; ?>

<section class="section" aria-label="Lagerplatz-Formular">
    <form class="card" method="post" action="<?= $view->e($actionUrl) ?>">
        <input type="hidden" name="_csrf_token" value="<?= $view->e($csrfToken) ?>">

        <div class="form-grid">
            <div class="form-group">
                <label class="form-label" for="chest-name">
                    Lagerplatzname <span class="required-mark" aria-hidden="true">*</span>
                </label>
                <input
                    id="chest-name"
                    name="name"
                    type="text"
                    class="form-control<?= isset($errors['name']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['name']) ?>"
                    maxlength="100"
                    required
                    placeholder="z. B. Steine, Holz oder 3-2-2"
                    aria-invalid="<?= isset($errors['name']) ? 'true' : 'false' ?>"
                    aria-describedby="<?= isset($errors['name']) ? 'error-chest-name' : 'help-chest-name' ?>"
                >
                <?php if (isset($errors['name'])): ?>
                    <p id="error-chest-name" class="field-error" role="alert">
                        <?= $view->e($errors['name']) ?>
                    </p>
                <?php else: ?>
                    <span id="help-chest-name" class="form-help">
                        Frei wählbarer, eindeutiger Name (Text oder Koordinate wie Zeile-Säule-Ebene).
                    </span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="chest-code">Kurzzeichen (optional)</label>
                <input
                    id="chest-code"
                    name="code"
                    type="text"
                    class="form-control<?= isset($errors['code']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['code']) ?>"
                    maxlength="20"
                    placeholder="z. B. KUE-01"
                    aria-invalid="<?= isset($errors['code']) ? 'true' : 'false' ?>"
                    aria-describedby="<?= isset($errors['code']) ? 'error-chest-code' : 'help-chest-code' ?>"
                >
                <?php if (isset($errors['code'])): ?>
                    <p id="error-chest-code" class="field-error" role="alert">
                        <?= $view->e($errors['code']) ?>
                    </p>
                <?php else: ?>
                    <span id="help-chest-code" class="form-help">
                        Optionales eindeutiges Kürzel (max. 20 Zeichen), z. B. für Schilder.
                    </span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="chest-location">Standort / Bereich (optional)</label>
                <input
                    id="chest-location"
                    name="location"
                    type="text"
                    class="form-control<?= isset($errors['location']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['location']) ?>"
                    maxlength="100"
                    list="chest-locations-datalist"
                    placeholder="z. B. Haupthaus, Küche, Schmiede"
                    aria-invalid="<?= isset($errors['location']) ? 'true' : 'false' ?>"
                    aria-describedby="<?= isset($errors['location']) ? 'error-chest-location' : 'help-chest-location' ?>"
                >
                <datalist id="chest-locations-datalist">
                    <?php foreach ($existingLocations as $existingLocation): ?>
                        <option value="<?= $view->e($existingLocation) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
                <?php if (isset($errors['location'])): ?>
                    <p id="error-chest-location" class="field-error" role="alert">
                        <?= $view->e($errors['location']) ?>
                    </p>
                <?php else: ?>
                    <span id="help-chest-location" class="form-help">
                        Optionaler Raum oder Lagerbereich zur Gruppierung in der Übersicht.
                    </span>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-grid form-section-gap">
            <div class="form-group">
                <label class="form-label" for="chest-storage-type">
                    Lagerplatz-Typ <span class="required-mark" aria-hidden="true">*</span>
                </label>
                <select
                    id="chest-storage-type"
                    name="storage_type"
                    class="form-control<?= isset($errors['storage_type']) ? ' is-invalid' : '' ?>"
                    required
                    aria-invalid="<?= isset($errors['storage_type']) ? 'true' : 'false' ?>"
                    aria-describedby="<?= isset($errors['storage_type']) ? 'error-chest-storage-type' : 'help-chest-storage-type' ?>"
                >
                    <?php foreach ($storageTypeOptions as $typeId => $typeLabel): ?>
                        <option
                            value="<?= $view->e((string) $typeId) ?>"
                            <?= $formData['storage_type'] === (string) $typeId ? 'selected' : '' ?>
                        >
                            <?= $view->e($typeLabel) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['storage_type'])): ?>
                    <p id="error-chest-storage-type" class="field-error" role="alert">
                        <?= $view->e($errors['storage_type']) ?>
                    </p>
                <?php else: ?>
                    <span id="help-chest-storage-type" class="form-help">
                        Standardlager = reguläres Ziel · Vernichter = Überschüsse &gt; Max · Sperrlager = reserviert · Wareneingang = Puffer.
                    </span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="chest-type">
                    Kistentyp <span class="required-mark" aria-hidden="true">*</span>
                </label>
                <select
                    id="chest-type"
                    name="chest_type"
                    class="form-control<?= isset($errors['chest_type']) ? ' is-invalid' : '' ?>"
                    required
                    aria-invalid="<?= isset($errors['chest_type']) ? 'true' : 'false' ?>"
                    aria-describedby="<?= isset($errors['chest_type']) ? 'error-chest-type' : 'help-chest-type' ?>"
                >
                    <?php foreach ($chestTypeOptions as $value => $label): ?>
                        <option
                            value="<?= $view->e($value) ?>"
                            <?= $formData['chest_type'] === $value ? 'selected' : '' ?>
                        >
                            <?= $view->e($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['chest_type'])): ?>
                    <p id="error-chest-type" class="field-error" role="alert">
                        <?= $view->e($errors['chest_type']) ?>
                    </p>
                <?php else: ?>
                    <span id="help-chest-type" class="form-help">
                        Bei gemischten Kisten am selben Lagerplatz „Sonstige / Gemischt“ wählen.
                    </span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="chest-count">
                    Anzahl Kisten <span class="required-mark" aria-hidden="true">*</span>
                </label>
                <input
                    id="chest-count"
                    name="chest_count"
                    type="number"
                    min="1"
                    max="1000"
                    step="1"
                    class="form-control<?= isset($errors['chest_count']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['chest_count']) ?>"
                    required
                    aria-invalid="<?= isset($errors['chest_count']) ? 'true' : 'false' ?>"
                    aria-describedby="<?= isset($errors['chest_count']) ? 'error-chest-count' : 'help-chest-count' ?>"
                >
                <?php if (isset($errors['chest_count'])): ?>
                    <p id="error-chest-count" class="field-error" role="alert">
                        <?= $view->e($errors['chest_count']) ?>
                    </p>
                <?php else: ?>
                    <span id="help-chest-count" class="form-help">
                        Anzahl physischer Kisten unter diesem Label (z. B. 12 für 12× Holzkiste).
                    </span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="chest-slot-capacity">Gesamt-Slotkapazität (optional)</label>
                <input
                    id="chest-slot-capacity"
                    name="slot_capacity"
                    type="number"
                    min="1"
                    max="65535"
                    step="1"
                    class="form-control<?= isset($errors['slot_capacity']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['slot_capacity']) ?>"
                    placeholder="Automatisch (Typ × Anzahl)"
                    aria-invalid="<?= isset($errors['slot_capacity']) ? 'true' : 'false' ?>"
                    aria-describedby="<?= isset($errors['slot_capacity']) ? 'error-chest-slots' : 'help-chest-slots' ?>"
                >
                <?php if (isset($errors['slot_capacity'])): ?>
                    <p id="error-chest-slots" class="field-error" role="alert">
                        <?= $view->e($errors['slot_capacity']) ?>
                    </p>
                <?php else: ?>
                    <span id="help-chest-slots" class="form-help">
                        Leer lassen für automatische Berechnung (Kistentyp × Anzahl) oder manuell überschreiben.
                    </span>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-group form-section-gap">
            <label class="form-label" for="chest-notes">Notiz (optional)</label>
            <textarea
                id="chest-notes"
                name="notes"
                rows="3"
                maxlength="2000"
                class="form-control<?= isset($errors['notes']) ? ' is-invalid' : '' ?>"
                placeholder="z. B. Normale Steine, Feuersteine und Steinfreunde"
                aria-invalid="<?= isset($errors['notes']) ? 'true' : 'false' ?>"
                aria-describedby="<?= isset($errors['notes']) ? 'error-chest-notes' : 'help-chest-notes' ?>"
            ><?= $view->e($formData['notes']) ?></textarea>
            <?php if (isset($errors['notes'])): ?>
                <p id="error-chest-notes" class="field-error" role="alert">
                    <?= $view->e($errors['notes']) ?>
                </p>
            <?php else: ?>
                <span id="help-chest-notes" class="form-help">
                    Optionale Beschreibung zu Inhalt, Sortierung oder Besonderheiten.
                </span>
            <?php endif; ?>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn--primary">
                <?= $view->e($isEdit ? 'Änderungen speichern' : 'Lagerplatz anlegen') ?>
            </button>
            <a class="btn btn--secondary" href="<?= $view->e($view->url('/chests')) ?>">
                Abbrechen
            </a>
        </div>
    </form>
</section>