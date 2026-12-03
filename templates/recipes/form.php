<?php

declare(strict_types=1);

/**
 * Gemeinsames Formular zum Anlegen und Bearbeiten eines Rezepts (/recipes/create & /recipes/{id}/edit).
 *
 * @var \ValheimWms\Core\View $view
 * @var string $csrfToken
 * @var bool $isEdit
 * @var \ValheimWms\Model\Recipe|null $recipe
 * @var array{
 *     name: string,
 *     recipe_type: string,
 *     station_id: string,
 *     station_level: string,
 *     output_item_id: string,
 *     output_item_label: string,
 *     output_quantity: string,
 *     notes: string
 * } $formData
 * @var list<array{itemId: int, itemName: string, categoryLabel: string, quantity: string}> $ingredientRows
 * @var array{id: string, label: string, qty: string} $newIngredientDraft
 * @var array<string, string> $errors
 * @var array<string, string> $recipeTypeOptions
 * @var list<array{id: int, name: string}> $stations
 */

$actionUrl = ($isEdit && $recipe !== null)
    ? $view->url('/recipes/' . $recipe->id . '/edit')
    : $view->url('/recipes/create');

$heading = $isEdit ? 'Rezept bearbeiten' : 'Neues Rezept';
$subtitle = ($isEdit && $recipe !== null)
    ? 'Rezept „' . $recipe->name . '“ und Zutatenliste anpassen'
    : 'Neues Rezept (Kochen, Met, Waffe, Upgrade-Stufe oder Bauwerk) anlegen';
?>

<section class="page-header" aria-labelledby="recipe-form-heading">
    <div class="page-header-text">
        <h1 id="recipe-form-heading"><?= $view->e($heading) ?></h1>
        <p class="page-subtitle"><?= $view->e($subtitle) ?></p>
    </div>
    <div class="row-actions">
        <?php if ($isEdit && $recipe !== null): ?>
            <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/recipes/' . $recipe->id)) ?>">
                Zum Rezept
            </a>
        <?php endif; ?>
        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/recipes')) ?>">
            Zur Übersicht
        </a>
    </div>
</section>

<?php if ($errors !== []): ?>
    <div class="alert alert--error" role="alert">
        Bitte prüfe die markierten Eingaben und korrigiere die Fehler.
    </div>
<?php endif; ?>

<section class="section" aria-label="Rezept-Formular">
    <form class="card" method="post" action="<?= $view->e($actionUrl) ?>" data-recipe-form>
        <input type="hidden" name="_csrf_token" value="<?= $view->e($csrfToken) ?>">

        <div class="form-grid">
            <div class="form-group">
                <label class="form-label" for="recipe-name">
                    Rezeptname <span class="required-mark" aria-hidden="true">*</span>
                </label>
                <input
                    id="recipe-name"
                    name="name"
                    type="text"
                    maxlength="120"
                    required
                    class="form-control<?= isset($errors['name']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['name']) ?>"
                    placeholder="z. B. Hirscheintopf oder Eisenschwert Level 2"
                    aria-invalid="<?= isset($errors['name']) ? 'true' : 'false' ?>"
                >
                <?php if (isset($errors['name'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['name']) ?></p>
                <?php else: ?>
                    <span class="form-help">Eindeutiger Name; Upgrades als eigenes Rezept anlegen (ADR-0003).</span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="recipe-type">
                    Rezepttyp <span class="required-mark" aria-hidden="true">*</span>
                </label>
                <select
                    id="recipe-type"
                    name="recipe_type"
                    required
                    class="form-control<?= isset($errors['recipe_type']) ? ' is-invalid' : '' ?>"
                    aria-invalid="<?= isset($errors['recipe_type']) ? 'true' : 'false' ?>"
                >
                    <?php foreach ($recipeTypeOptions as $value => $label): ?>
                        <option
                            value="<?= $view->e($value) ?>"
                            <?= $formData['recipe_type'] === $value ? 'selected' : '' ?>
                        >
                            <?= $view->e($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['recipe_type'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['recipe_type']) ?></p>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="recipe-station">Herstellungsstation (optional)</label>
                <select
                    id="recipe-station"
                    name="station_id"
                    class="form-control<?= isset($errors['station_id']) ? ' is-invalid' : '' ?>"
                    aria-invalid="<?= isset($errors['station_id']) ? 'true' : 'false' ?>"
                >
                    <option value="">Keine / Nicht festgelegt</option>
                    <?php foreach ($stations as $station): ?>
                        <option
                            value="<?= $view->e($station['id']) ?>"
                            <?= $formData['station_id'] === (string) $station['id'] ? 'selected' : '' ?>
                        >
                            <?= $view->e($station['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['station_id'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['station_id']) ?></p>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="recipe-station-level">
                    Stationslevel <span class="required-mark" aria-hidden="true">*</span>
                </label>
                <input
                    id="recipe-station-level"
                    name="station_level"
                    type="number"
                    min="1"
                    max="20"
                    step="1"
                    required
                    class="form-control<?= isset($errors['station_level']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['station_level']) ?>"
                    aria-invalid="<?= isset($errors['station_level']) ? 'true' : 'false' ?>"
                >
                <?php if (isset($errors['station_level'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['station_level']) ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-grid form-section-gap">
            <div class="form-group">
                <label class="form-label" for="recipe-output-item">Erzeugtes Item (optional)</label>
                <div
                    class="smart-search"
                    data-smart-search
                    data-endpoint="<?= $view->e($view->url('/api/search/items')) ?>"
                    data-mode="select"
                    data-min-chars="0"
                    data-quick-create="item"
                >
                    <input
                        type="hidden"
                        name="output_item_id"
                        value="<?= $view->e($formData['output_item_id']) ?>"
                        data-smart-search-value
                    >
                    <input
                        id="recipe-output-item"
                        name="output_item_label"
                        type="text"
                        class="form-control<?= isset($errors['output_item_id']) ? ' is-invalid' : '' ?>"
                        value="<?= $view->e($formData['output_item_label']) ?>"
                        placeholder="Optional – leer lassen bei Bauwerken …"
                        autocomplete="off"
                        role="combobox"
                        aria-autocomplete="list"
                        aria-expanded="false"
                        aria-controls="recipe-output-item-list"
                        aria-invalid="<?= isset($errors['output_item_id']) ? 'true' : 'false' ?>"
                        data-smart-search-input
                    >
                    <ul
                        id="recipe-output-item-list"
                        class="smart-search__list"
                        role="listbox"
                        aria-label="Output-Item-Vorschläge"
                        hidden
                        data-smart-search-list
                    ></ul>
                </div>
                <?php if (isset($errors['output_item_id'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['output_item_id']) ?></p>
                <?php else: ?>
                    <span class="form-help">Rein informativ (Basis-Ertrag ohne Skill-Bonus).</span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="recipe-output-qty">Basis-Ertrag (Menge)</label>
                <input
                    id="recipe-output-qty"
                    name="output_quantity"
                    type="number"
                    min="1"
                    max="65535"
                    step="1"
                    class="form-control<?= isset($errors['output_quantity']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['output_quantity']) ?>"
                    aria-invalid="<?= isset($errors['output_quantity']) ? 'true' : 'false' ?>"
                >
                <?php if (isset($errors['output_quantity'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['output_quantity']) ?></p>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="recipe-notes">Notiz (optional)</label>
                <input
                    id="recipe-notes"
                    name="notes"
                    type="text"
                    maxlength="255"
                    class="form-control<?= isset($errors['notes']) ? ' is-invalid' : '' ?>"
                    value="<?= $view->e($formData['notes']) ?>"
                    placeholder="z. B. +45 Leben, +15 Ausdauer (25 Min.)"
                    aria-invalid="<?= isset($errors['notes']) ? 'true' : 'false' ?>"
                >
                <?php if (isset($errors['notes'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['notes']) ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-section-gap">
            <div class="card-header">
                <h2 class="card-title">Zutatenliste</h2>
                <span class="badge badge--neutral" data-recipe-ingredients-count>
                    <?= $view->e(count($ingredientRows)) ?> Zutat(en)
                </span>
            </div>

            <?php if (isset($errors['ingredients'])): ?>
                <div class="alert alert--error" role="alert">
                    <?= $view->e($errors['ingredients']) ?>
                </div>
            <?php endif; ?>

            <div class="table-wrap">
                <table class="data-table data-table--compact" data-recipe-ingredients-table>
                    <thead>
                        <tr>
                            <th scope="col">Zutat (Item)</th>
                            <th scope="col">Kategorie</th>
                            <th scope="col" class="text-right">Benötigte Menge (pro 1×)</th>
                            <th scope="col" class="text-right">Aktion</th>
                        </tr>
                    </thead>
                    <tbody data-recipe-ingredients-tbody>
                        <?php if ($ingredientRows === []): ?>
                            <tr data-recipe-ingredients-empty-row>
                                <td colspan="4" class="text-muted empty-table-cell">
                                    Noch keine Zutaten hinzugefügt – wähle unten mindestens ein Item aus.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($ingredientRows as $row): ?>
                                <?php
                                $ingErrorKey = 'ing_' . $row['itemId'];
                                $hasIngError = isset($errors[$ingErrorKey]);
                                ?>
                                <tr data-recipe-ingredient-row data-item-id="<?= $view->e($row['itemId']) ?>">
                                    <td><strong><?= $view->e($row['itemName']) ?></strong></td>
                                    <td class="text-nowrap">
                                        <span class="badge badge--neutral">
                                            <?= $view->e($row['categoryLabel']) ?>
                                        </span>
                                    </td>
                                    <td class="text-right">
                                        <input
                                            type="number"
                                            name="ingredients[<?= $view->e($row['itemId']) ?>]"
                                            min="1"
                                            max="65535"
                                            step="1"
                                            required
                                            class="form-control form-control--compact inventory-qty-input<?= $hasIngError ? ' is-invalid' : '' ?>"
                                            value="<?= $view->e($row['quantity']) ?>"
                                            aria-label="Benötigte Menge für <?= $view->e($row['itemName']) ?>"
                                            aria-invalid="<?= $hasIngError ? 'true' : 'false' ?>"
                                        >
                                        <?php if ($hasIngError): ?>
                                            <p class="field-error" role="alert">
                                                <?= $view->e($errors[$ingErrorKey]) ?>
                                            </p>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-right text-nowrap">
                                        <button
                                            type="button"
                                            class="btn btn--danger btn--sm"
                                            data-recipe-remove-ingredient
                                        >
                                            Entfernen
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="inventory-add-box" data-recipe-add-box>
                <h3 class="inventory-add-box__title">Zutat zur Rezeptliste hinzufügen</h3>
                <div class="inventory-add-grid">
                    <div class="form-group">
                        <label class="form-label" for="recipe-add-item">Item suchen</label>
                        <div
                            class="smart-search"
                            data-smart-search
                            data-recipe-add-search
                            data-endpoint="<?= $view->e($view->url('/api/search/items')) ?>"
                            data-mode="select"
                            data-min-chars="0"
                            data-quick-create="item"
                        >
                            <input
                                type="hidden"
                                name="new_ingredient_id"
                                value="<?= $view->e($newIngredientDraft['id']) ?>"
                                data-smart-search-value
                            >
                            <input
                                id="recipe-add-item"
                                name="new_ingredient_label"
                                type="text"
                                class="form-control<?= isset($errors['new_ingredient']) ? ' is-invalid' : '' ?>"
                                value="<?= $view->e($newIngredientDraft['label']) ?>"
                                placeholder="Item eintippen (z. B. Hirschfleisch, Karotte, auge) …"
                                autocomplete="off"
                                role="combobox"
                                aria-autocomplete="list"
                                aria-expanded="false"
                                aria-controls="recipe-add-item-list"
                                data-smart-search-input
                            >
                            <ul
                                id="recipe-add-item-list"
                                class="smart-search__list"
                                role="listbox"
                                aria-label="Zutat-Vorschläge"
                                hidden
                                data-smart-search-list
                            ></ul>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="recipe-add-qty">Menge pro 1×</label>
                        <input
                            id="recipe-add-qty"
                            name="new_ingredient_qty"
                            type="number"
                            min="1"
                            max="65535"
                            step="1"
                            class="form-control"
                            value="<?= $view->e($newIngredientDraft['qty']) ?>"
                            placeholder="z. B. 2"
                            data-recipe-add-qty
                        >
                    </div>

                    <div class="form-group filter-bar__actions">
                        <button
                            type="button"
                            class="btn btn--secondary btn--sm"
                            data-recipe-add-btn
                        >
                            + Zutat hinzufügen
                        </button>
                    </div>
                </div>

                <?php if (isset($errors['new_ingredient'])): ?>
                    <p class="field-error" role="alert"><?= $view->e($errors['new_ingredient']) ?></p>
                <?php endif; ?>
                <p class="form-help" data-recipe-add-feedback aria-live="polite"></p>
            </div>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn--primary">
                <?= $view->e($isEdit ? 'Änderungen speichern' : 'Rezept anlegen') ?>
            </button>
            <a
                class="btn btn--secondary"
                href="<?= $view->e($isEdit && $recipe !== null ? $view->url('/recipes/' . $recipe->id) : $view->url('/recipes')) ?>"
            >
                Abbrechen
            </a>
        </div>
    </form>
</section>