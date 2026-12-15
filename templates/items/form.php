<?php

declare(strict_types=1);

/**
 * Gemeinsames Formular zum Anlegen und Bearbeiten eines Items (/items/create & /items/{id}/edit).
 *
 * @var \ValheimWms\Core\View $view
 * @var string $csrfToken
 * @var bool $isEdit
 * @var \ValheimWms\Model\Item|null $item
 * @var array{
 *     name: string,
 *     category: string,
 *     stack_size: string,
 *     min_stock: string,
 *     max_stock: string,
 *     storage_limits: array<int, array{min_stock: string, max_stock: string}>,
 *     notes: string
 * } $formData
 * @var array<string, string> $errors
 * @var array<string, string> $categoryOptions
 * @var list<\ValheimWms\Model\StorageType\AbstractStorageType> $limitStorageTypes
 */

$actionUrl = ($isEdit && $item !== null)
    ? $view->url('/items/' . $item->id . '/edit')
    : $view->url('/items/create');

$heading = $isEdit ? 'Item bearbeiten' : 'Neues Item';
$subtitle = ($isEdit && $item !== null)
    ? 'Stammdaten von „' . $item->name . '“ anpassen'
    : 'Neues Item für Lagerverwaltung, Inventur und Rezepte anlegen';
?>

<section class="page-header" aria-labelledby="item-form-heading">
    <div class="page-header-text">
        <h1 id="item-form-heading"><?= $view->e($heading) ?></h1>
        <p class="page-subtitle"><?= $view->e($subtitle) ?></p>
    </div>
    <div>
        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/items')) ?>">
            Zurück zur Übersicht
        </a>
    </div>
</section>

<?php if ($errors !== []): ?>
    <div class="alert alert--error" role="alert">
        Bitte prüfe die markierten Eingaben und korrigiere die Fehler.
    </div>
<?php endif; ?>

<section class="section" aria-label="Item-Formular">
    <form class="card" method="post" action="<?= $view->e($actionUrl) ?>">
        <input type="hidden" name="_csrf_token" value="<?= $view->e($csrfToken) ?>">

        <div class="form-grid">
            <div class="form-group">
                <label class="form-label" for="item-name">
                    Item-Name <span class="required-mark" aria-hidden="true">*</span>
                </label>
                <input
                    id="item-name"
                    name="name"
                    type="text"
                    class="form-control<?= isset($errors['name']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['name']) ?>"
                    maxlength="120"
                    required
                    placeholder="z. B. Grauzwergen-Augen, Stein oder Himbeeren"
                    aria-invalid="<?= isset($errors['name']) ? 'true' : 'false' ?>"
                    aria-describedby="<?= isset($errors['name']) ? 'error-item-name' : 'help-item-name' ?>"
                >
                <?php if (isset($errors['name'])): ?>
                    <p id="error-item-name" class="field-error" role="alert">
                        <?= $view->e($errors['name']) ?>
                    </p>
                <?php else: ?>
                    <span id="help-item-name" class="form-help">
                        Eindeutiger Name des Items (max. 120 Zeichen).
                    </span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="item-category">
                    Kategorie <span class="required-mark" aria-hidden="true">*</span>
                </label>
                <select
                    id="item-category"
                    name="category"
                    class="form-control<?= isset($errors['category']) ? ' is-invalid' : '' ?>"
                    required
                    aria-invalid="<?= isset($errors['category']) ? 'true' : 'false' ?>"
                    aria-describedby="<?= isset($errors['category']) ? 'error-item-category' : 'help-item-category' ?>"
                >
                    <?php foreach ($categoryOptions as $value => $label): ?>
                        <option
                            value="<?= $view->e($value) ?>"
                            <?= $formData['category'] === $value ? 'selected' : '' ?>
                        >
                            <?= $view->e($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['category'])): ?>
                    <p id="error-item-category" class="field-error" role="alert">
                        <?= $view->e($errors['category']) ?>
                    </p>
                <?php else: ?>
                    <span id="help-item-category" class="form-help">
                        Dient zur Filterung im Item-Katalog und als Standard für die Stackgröße.
                    </span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="item-stack-size">Stackgröße (optional)</label>
                <input
                    id="item-stack-size"
                    name="stack_size"
                    type="number"
                    min="1"
                    max="65535"
                    step="1"
                    class="form-control<?= isset($errors['stack_size']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['stack_size']) ?>"
                    placeholder="Automatisch (Kategorie-Standard)"
                    aria-invalid="<?= isset($errors['stack_size']) ? 'true' : 'false' ?>"
                    aria-describedby="<?= isset($errors['stack_size']) ? 'error-item-stack' : 'help-item-stack' ?>"
                >
                <?php if (isset($errors['stack_size'])): ?>
                    <p id="error-item-stack" class="field-error" role="alert">
                        <?= $view->e($errors['stack_size']) ?>
                    </p>
                <?php else: ?>
                    <span id="help-item-stack" class="form-help">
                        Leer lassen für Kategorie-Standard (z. B. Rohstoff 50, Erz 30, Nahrung 10, Ausrüstung 1).
                    </span>
                <?php endif; ?>
            </div>
        </div>

        <div class="inventory-add-box form-section-gap">
            <h2 class="inventory-add-box__title">Bestandsgrenzen nach Lagerplatz-Typ (optional)</h2>
            <p class="form-help">
                Leer = unbegrenzt. Automatische Einlagerungsvorschläge befüllen zuerst das Standardlager bis Max,
                danach das Nachschublager bis Max und leiten erst weiteren Überschuss an den Vernichter.
            </p>
            <div class="table-wrap form-section-gap--xs">
                <table class="data-table data-table--compact">
                    <thead>
                        <tr>
                            <th scope="col">Lagerplatz-Typ</th>
                            <th scope="col" class="text-right">Mindestbestand</th>
                            <th scope="col" class="text-right">Maximalbestand</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($limitStorageTypes as $st): ?>
                            <?php
                            $stId = $st->id();
                            $pair = $formData['storage_limits'][$stId] ?? ['min_stock' => '', 'max_stock' => ''];
                            $minErrKey = 'min_stock_' . $stId;
                            $maxErrKey = 'max_stock_' . $stId;
                            ?>
                            <tr>
                                <td>
                                    <strong><?= $view->e($st->label()) ?></strong>
                                    <div class="table-cell-sub text-muted">
                                        <?= $view->e($st->isStandard()
                                            ? 'Hauptlager / normale Lagerplätze'
                                            : 'Puffer- &amp; Reservekisten (z. B. Acker 4)') ?>
                                    </div>
                                </td>
                                <td class="text-right">
                                    <input
                                        id="item-min-stock-<?= $view->e($stId) ?>"
                                        name="storage_limits[<?= $view->e($stId) ?>][min_stock]"
                                        type="number"
                                        min="0"
                                        max="1000000000"
                                        step="1"
                                        class="form-control form-control--compact inventory-qty-input<?= isset($errors[$minErrKey]) ? ' is-invalid' : '' ?>"
                                        value="<?= $view->e($pair['min_stock']) ?>"
                                        placeholder="Optional"
                                        aria-label="Mindestbestand <?= $view->e($st->label()) ?>"
                                        aria-invalid="<?= isset($errors[$minErrKey]) ? 'true' : 'false' ?>"
                                    >
                                    <?php if (isset($errors[$minErrKey])): ?>
                                        <p class="field-error" role="alert"><?= $view->e($errors[$minErrKey]) ?></p>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right">
                                    <input
                                        id="item-max-stock-<?= $view->e($stId) ?>"
                                        name="storage_limits[<?= $view->e($stId) ?>][max_stock]"
                                        type="number"
                                        min="0"
                                        max="1000000000"
                                        step="1"
                                        class="form-control form-control--compact inventory-qty-input<?= isset($errors[$maxErrKey]) ? ' is-invalid' : '' ?>"
                                        value="<?= $view->e($pair['max_stock']) ?>"
                                        placeholder="Optional"
                                        aria-label="Maximalbestand <?= $view->e($st->label()) ?>"
                                        aria-invalid="<?= isset($errors[$maxErrKey]) ? 'true' : 'false' ?>"
                                    >
                                    <?php if (isset($errors[$maxErrKey])): ?>
                                        <p class="field-error" role="alert"><?= $view->e($errors[$maxErrKey]) ?></p>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="form-group form-section-gap">
            <label class="form-label" for="item-notes">Notiz (optional)</label>
            <textarea
                id="item-notes"
                name="notes"
                rows="2"
                maxlength="255"
                class="form-control<?= isset($errors['notes']) ? ' is-invalid' : '' ?>"
                placeholder="z. B. Fundort Dunkelwald, für Portale &amp; Met"
                aria-invalid="<?= isset($errors['notes']) ? 'true' : 'false' ?>"
                aria-describedby="<?= isset($errors['notes']) ? 'error-item-notes' : 'help-item-notes' ?>"
            ><?= $view->e($formData['notes']) ?></textarea>
            <?php if (isset($errors['notes'])): ?>
                <p id="error-item-notes" class="field-error" role="alert">
                    <?= $view->e($errors['notes']) ?>
                </p>
            <?php else: ?>
                <span id="help-item-notes" class="form-help">
                    Optionale Zusatzinfo (max. 255 Zeichen), wird in der intelligenten Suche mit durchsucht.
                </span>
            <?php endif; ?>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn--primary">
                <?= $view->e($isEdit ? 'Änderungen speichern' : 'Item anlegen') ?>
            </button>
            <a class="btn btn--secondary" href="<?= $view->e($view->url('/items')) ?>">
                Abbrechen
            </a>
        </div>
    </form>
</section>