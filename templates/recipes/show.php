<?php

declare(strict_types=1);

/**
 * Detailansicht eines Rezepts & Crafting-Zutatenausbuchung (/recipes/{id}).
 *
 * @var \ValheimWms\Core\View $view
 * @var string $csrfToken
 * @var \ValheimWms\Model\Recipe $recipe
 * @var int $maxCraftable
 * @var array{
 *     directMax: int,
 *     withPrecursorsMax: int,
 *     status: 'direct'|'precursor'|'missing'|'inactive',
 *     ingredients: array<int, array{
 *         status: 'ok'|'craftable'|'missing',
 *         directQty: int,
 *         missingDirectQty: int,
 *         craftableQty: int,
 *         producerRecipeId: ?int,
 *         producerRecipeName: ?string
 *     }>
 * }|null $craftability
 * @var int $batches
 * @var list<array{
 *     itemId: int,
 *     itemName: string,
 *     itemCategory: string,
 *     itemIsActive: bool,
 *     perBatchQty: int,
 *     requiredTotal: int,
 *     availableTotal: int,
 *     missingQty: int,
 *     satisfied: bool,
 *     allocations: list<array{
 *         chestId: int,
 *         chestName: string,
 *         availableQty: int,
 *         suggestedQty: int
 *     }>
 * }> $plan
 * @var array<int, array<int, string>>|null $submittedAllocations
 * @var string $userNote
 * @var array<string, string> $errors
 */

$outputLabel = $recipe->outputDisplay();
$canConsume = $recipe->isActive && $maxCraftable > 0;
$withPrecursorsMax = $craftability['withPrecursorsMax'] ?? $maxCraftable;
$recipeStatus = $craftability['status']
    ?? ($recipe->isActive ? ($maxCraftable > 0 ? 'direct' : 'missing') : 'inactive');
?>

<section class="page-header" aria-labelledby="recipe-show-heading">
    <div class="page-header-text">
        <div class="page-title-row">
            <h1 id="recipe-show-heading"><?= $view->e($recipe->name) ?></h1>
            <span class="badge badge--neutral"><?= $view->e($recipe->recipeType->label()) ?></span>
            <?php if (!$recipe->isActive): ?>
                <span class="badge badge--neutral">Inaktiv</span>
            <?php elseif ($recipeStatus === 'direct'): ?>
                <span class="badge badge--success">
                    <?= $view->e(number_format($maxCraftable, 0, ',', '.')) ?>× machbar
                </span>
            <?php elseif ($recipeStatus === 'precursor'): ?>
                <span class="badge badge--warning">
                    <?= $view->e(number_format($withPrecursorsMax, 0, ',', '.')) ?>× (mit Vorstufe)
                </span>
            <?php else: ?>
                <span class="badge badge--error">Fehlt Material</span>
            <?php endif; ?>
        </div>
        <p class="page-subtitle">
            Station: <?= $view->e($recipe->stationDisplay()) ?>
            <?php if ($outputLabel !== null): ?>
                · Basis-Ertrag: <?= $view->e($outputLabel) ?>
            <?php endif; ?>
        </p>
        <?php if ($recipe->notes !== null): ?>
            <p class="page-subtitle text-muted"><?= $view->e($recipe->notes) ?></p>
        <?php endif; ?>
    </div>

    <div class="row-actions">
        <?php if ($recipe->outputItemId !== null): ?>
            <a
                class="btn btn--secondary btn--sm"
                href="<?= $view->e($view->url('/bookings') . '?mode=receipt&item_id=' . $recipe->outputItemId) ?>"
            >
                + Ergebnis einbuchen
            </a>
        <?php endif; ?>
        <a
            class="btn btn--secondary btn--sm"
            href="<?= $view->e($view->url('/recipes/' . $recipe->id . '/edit')) ?>"
        >
            Bearbeiten
        </a>
        <a class="btn btn--secondary btn--sm" href="<?= $view->e($view->url('/recipes')) ?>">
            Alle Rezepte
        </a>
    </div>
</section>

<section class="section" aria-label="Rezept-Kennzahlen">
    <div class="kpi-grid">
        <article class="kpi-card">
            <span class="kpi-label">Maximal herstellbar</span>
            <strong class="kpi-value">
                <?= $view->e(number_format($maxCraftable, 0, ',', '.')) ?>×
            </strong>
            <?php if ($recipe->isActive && $withPrecursorsMax > $maxCraftable): ?>
                <span class="badge badge--warning">
                    Mit Vorstufen: <?= $view->e(number_format($withPrecursorsMax, 0, ',', '.')) ?>×
                </span>
            <?php endif; ?>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Zutaten-Positionen</span>
            <strong class="kpi-value"><?= $view->e(count($recipe->ingredients)) ?></strong>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Station</span>
            <strong class="kpi-value kpi-value--sm"><?= $view->e($recipe->stationDisplay()) ?></strong>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Basis-Ertrag (ohne Bonus)</span>
            <strong class="kpi-value kpi-value--sm">
                <?= $view->e($outputLabel ?? 'Bauwerk / kein Item') ?>
            </strong>
        </article>
    </div>
</section>

<?php if (!$recipe->isActive): ?>
    <div class="alert alert--warning" role="status">
        Dieses Rezept ist aktuell deaktiviert. Reaktiviere es in der Rezeptübersicht, um Zutaten auszubuchen.
    </div>
<?php endif; ?>

<?php if ($canConsume): ?>
    <section class="section" aria-labelledby="crafting-consume-heading">
        <div class="card">
            <div class="card-header">
                <div>
                    <h2 id="crafting-consume-heading" class="card-title">
                        Zutaten für Herstellung ausbuchen (ADR-0003)
                    </h2>
                    <p class="form-help">
                        Entnahmestrategie: <strong>Kleinster Bestand zuerst</strong> (leert angebrochene Kisten zuerst).
                        Du kannst die Verteilung pro Kiste bei Bedarf anpassen.
                    </p>
                </div>
                <span class="badge badge--success">
                    Bis zu <?= $view->e(number_format($maxCraftable, 0, ',', '.')) ?>× möglich
                </span>
            </div>

            <?php if (isset($errors['general'])): ?>
                <div class="alert alert--error" role="alert">
                    <?= $view->e($errors['general']) ?>
                </div>
            <?php elseif ($errors !== []): ?>
                <div class="alert alert--error" role="alert">
                    Bitte prüfe die markierten Entnahme-Eingaben.
                </div>
            <?php endif; ?>

            <form
                method="post"
                action="<?= $view->e($view->url('/recipes/' . $recipe->id . '/consume')) ?>"
                data-crafting-consume-form
                data-max-craftable="<?= $view->e($maxCraftable) ?>"
            >
                <input type="hidden" name="_csrf_token" value="<?= $view->e($csrfToken) ?>">

                <div class="crafting-batch-bar">
                    <div class="form-group">
                        <label class="form-label" for="crafting-batches">
                            Anzahl Herstellungen <span class="required-mark" aria-hidden="true">*</span>
                        </label>
                        <div class="row-actions">
                            <input
                                id="crafting-batches"
                                name="batches"
                                type="number"
                                min="1"
                                max="<?= $view->e($maxCraftable) ?>"
                                step="1"
                                required
                                class="form-control form-control--compact inventory-qty-input<?= isset($errors['batches']) ? ' is-invalid' : '' ?>"
                                value="<?= $view->e($batches) ?>"
                                data-crafting-batches-input
                            >
                            <button
                                type="button"
                                class="btn btn--secondary btn--sm"
                                data-crafting-set-batches="1"
                            >
                                1×
                            </button>
                            <?php if ($maxCraftable > 1): ?>
                                <button
                                    type="button"
                                    class="btn btn--secondary btn--sm"
                                    data-crafting-set-batches="<?= $view->e($maxCraftable) ?>"
                                >
                                    Max (<?= $view->e(number_format($maxCraftable, 0, ',', '.')) ?>×)
                                </button>
                            <?php endif; ?>
                            <button
                                type="button"
                                class="btn btn--secondary btn--sm"
                                data-crafting-recalc-btn
                            >
                                Auto-Plan neu berechnen
                            </button>
                        </div>
                        <?php if (isset($errors['batches'])): ?>
                            <p class="field-error" role="alert"><?= $view->e($errors['batches']) ?></p>
                        <?php endif; ?>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="crafting-note">Optionale Buchungsnotiz</label>
                        <input
                            id="crafting-note"
                            name="reference_note"
                            type="text"
                            maxlength="200"
                            class="form-control<?= isset($errors['reference_note']) ? ' is-invalid' : '' ?>"
                            value="<?= $view->e($userNote) ?>"
                            placeholder="z. B. Vorbereitung für Sumpf-Boss"
                        >
                        <?php if (isset($errors['reference_note'])): ?>
                            <p class="field-error" role="alert"><?= $view->e($errors['reference_note']) ?></p>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="crafting-ingredients-stack">
                    <?php foreach ($plan as $ing): ?>
                        <?php
                        $selectedSum = 0;
                        foreach ($ing['allocations'] as $alloc) {
                            $rawVal = $submittedAllocations[$ing['itemId']][$alloc['chestId']]
                                ?? (string) $alloc['suggestedQty'];
                            if (ctype_digit($rawVal)) {
                                $selectedSum += (int) $rawVal;
                            }
                        }
                        $sumMatches = $selectedSum === $ing['requiredTotal'];
                        ?>
                        <div
                            class="crafting-ingredient"
                            data-crafting-ingredient
                            data-item-id="<?= $view->e($ing['itemId']) ?>"
                            data-per-batch="<?= $view->e($ing['perBatchQty']) ?>"
                        >
                            <div class="crafting-ingredient__header">
                                <div class="table-cell-title">
                                    <a href="<?= $view->e($view->url('/items/' . $ing['itemId'])) ?>">
                                        <strong><?= $view->e($ing['itemName']) ?></strong>
                                    </a>
                                    <span class="badge badge--neutral"><?= $view->e($ing['itemCategory']) ?></span>
                                    <span class="text-muted">
                                        (<?= $view->e($ing['perBatchQty']) ?> Stk. pro 1× · Gesamt benötigt:
                                        <strong data-crafting-required-display>
                                            <?= $view->e(number_format($ing['requiredTotal'], 0, ',', '.')) ?>
                                        </strong>
                                        Stk.)
                                    </span>
                                </div>
                                <span
                                    class="badge <?= $sumMatches ? 'badge--success' : 'badge--warning' ?>"
                                    data-crafting-ingredient-status
                                >
                                    Gewählt: <?= $view->e(number_format($selectedSum, 0, ',', '.')) ?>
                                    / <?= $view->e(number_format($ing['requiredTotal'], 0, ',', '.')) ?> Stk.
                                </span>
                            </div>

                            <div class="table-wrap">
                                <table class="data-table data-table--compact">
                                    <thead>
                                        <tr>
                                            <th scope="col">Prio</th>
                                            <th scope="col">Lagerplatz</th>
                                            <th scope="col" class="text-right">Bestand</th>
                                            <th scope="col" class="text-right">Entnahme</th>
                                            <th scope="col" class="text-right">Rest danach</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($ing['allocations'] as $idx => $alloc): ?>
                                            <?php
                                            $allocErrKey = 'alloc_' . $ing['itemId'] . '_' . $alloc['chestId'];
                                            $hasAllocErr = isset($errors[$allocErrKey]);
                                            $inputValue = $submittedAllocations[$ing['itemId']][$alloc['chestId']]
                                                ?? (string) $alloc['suggestedQty'];
                                            $parsedAlloc = ctype_digit($inputValue) ? (int) $inputValue : 0;
                                            $remainingAfter = $alloc['availableQty'] - $parsedAlloc;
                                            ?>
                                            <tr>
                                                <td class="text-nowrap text-muted">#<?= $view->e($idx + 1) ?></td>
                                                <td>
                                                    <a href="<?= $view->e($view->url('/chests/' . $alloc['chestId'])) ?>">
                                                        <strong><?= $view->e($alloc['chestName']) ?></strong>
                                                    </a>
                                                </td>
                                                <td class="text-right text-nowrap">
                                                    <?= $view->e(number_format($alloc['availableQty'], 0, ',', '.')) ?> Stk.
                                                </td>
                                                <td class="text-right">
                                                    <input
                                                        type="number"
                                                        name="allocations[<?= $view->e($ing['itemId']) ?>][<?= $view->e($alloc['chestId']) ?>]"
                                                        min="0"
                                                        max="<?= $view->e($alloc['availableQty']) ?>"
                                                        step="1"
                                                        required
                                                        class="form-control form-control--compact inventory-qty-input<?= $hasAllocErr ? ' is-invalid' : '' ?>"
                                                        value="<?= $view->e($inputValue) ?>"
                                                        aria-label="Entnahme von <?= $view->e($ing['itemName']) ?> aus <?= $view->e($alloc['chestName']) ?>"
                                                        aria-invalid="<?= $hasAllocErr ? 'true' : 'false' ?>"
                                                        data-crafting-alloc-input
                                                        data-available-qty="<?= $view->e($alloc['availableQty']) ?>"
                                                    >
                                                    <?php if ($hasAllocErr): ?>
                                                        <p class="field-error" role="alert">
                                                            <?= $view->e($errors[$allocErrKey]) ?>
                                                        </p>
                                                    <?php endif; ?>
                                                </td>
                                                <td
                                                    class="text-right text-nowrap"
                                                    data-crafting-remaining
                                                >
                                                    <?php if ($remainingAfter < 0): ?>
                                                        <span class="delta-negative">Überzogen!</span>
                                                    <?php elseif ($parsedAlloc > 0 && $remainingAfter === 0): ?>
                                                        <span class="delta-positive">0 (wird leer)</span>
                                                    <?php else: ?>
                                                        <span class="text-muted">
                                                            <?= $view->e(number_format($remainingAfter, 0, ',', '.')) ?> Stk.
                                                        </span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="form-actions">
                    <button
                        type="submit"
                        class="btn btn--primary"
                        data-crafting-submit-btn
                    >
                        Zutaten für
                        <span data-crafting-submit-batches><?= $view->e(number_format($batches, 0, ',', '.')) ?></span>×
                        Herstellung ausbuchen
                    </button>
                    <span class="form-help">
                        Es werden nur die Zutaten als <code class="code-inline">CRAFTING</code>-Beleg ausgebucht.
                        Das Endprodukt (inkl. eventuellem Skill-Bonus) buchst du danach regulär ein.
                    </span>
                </div>
            </form>
        </div>
    </section>
<?php else: ?>
    <section class="section" aria-labelledby="recipe-ingredients-readonly-heading">
        <div class="card">
            <div class="card-header">
                <h2 id="recipe-ingredients-readonly-heading" class="card-title">
                    Zutaten &amp; Verfügbarkeit (für 1× Herstellung)
                </h2>
                <?php if ($recipeStatus === 'precursor'): ?>
                    <span class="badge badge--warning">
                        Mit Vorstufen machbar (<?= $view->e(number_format($withPrecursorsMax, 0, ',', '.')) ?>×)
                    </span>
                <?php else: ?>
                    <span class="badge badge--error">Nicht genügend Material</span>
                <?php endif; ?>
            </div>

            <?php if ($plan === []): ?>
                <div class="empty-state">
                    <p>Für dieses Rezept sind noch keine Zutaten hinterlegt.</p>
                    <a
                        class="btn btn--primary btn--sm"
                        href="<?= $view->e($view->url('/recipes/' . $recipe->id . '/edit')) ?>"
                    >
                        Zutaten ergänzen
                    </a>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table data-table--compact">
                        <thead>
                            <tr>
                                <th scope="col">Zutat</th>
                                <th scope="col" class="text-right">Benötigt (1×)</th>
                                <th scope="col" class="text-right">Auf Lager</th>
                                <th scope="col" class="text-right">Fehlt</th>
                                <th scope="col">Fundorte (kleinster Bestand zuerst)</th>
                                <th scope="col">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($plan as $ing): ?>
                                <tr>
                                    <td>
                                        <a href="<?= $view->e($view->url('/items/' . $ing['itemId'])) ?>">
                                            <strong><?= $view->e($ing['itemName']) ?></strong>
                                        </a>
                                        <?php if (!$ing['itemIsActive']): ?>
                                            <span class="badge badge--neutral">Inaktiv</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-right text-nowrap">
                                        <?= $view->e(number_format($ing['requiredTotal'], 0, ',', '.')) ?>
                                    </td>
                                    <td class="text-right text-nowrap">
                                        <strong><?= $view->e(number_format($ing['availableTotal'], 0, ',', '.')) ?></strong>
                                    </td>
                                    <td class="text-right text-nowrap <?= $ing['missingQty'] > 0 ? 'delta-negative' : 'delta-neutral' ?>">
                                        <strong>
                                            <?= $ing['missingQty'] > 0
                                                ? '-' . $view->e(number_format($ing['missingQty'], 0, ',', '.'))
                                                : '0' ?>
                                        </strong>
                                    </td>
                                    <td>
                                        <?php if ($ing['allocations'] === []): ?>
                                            <span class="text-muted">Nicht auf Lager</span>
                                        <?php else: ?>
                                            <?php foreach ($ing['allocations'] as $idx => $alloc): ?>
                                                <?php if ($idx > 0): ?>, <?php endif; ?>
                                                <a href="<?= $view->e($view->url('/chests/' . $alloc['chestId'])) ?>">
                                                    <?= $view->e($alloc['chestName']) ?>
                                                </a>
                                                <span class="text-muted">
                                                    (<?= $view->e(number_format($alloc['availableQty'], 0, ',', '.')) ?>)
                                                </span>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-nowrap">
                                        <?php $ingInfo = $craftability['ingredients'][$ing['itemId']] ?? null; ?>
                                        <?php if ($ing['satisfied']): ?>
                                            <span class="badge badge--success">Vorhanden</span>
                                        <?php elseif ($ingInfo !== null && $ingInfo['status'] === 'craftable'): ?>
                                            <div class="row-actions">
                                                <span class="badge badge--warning">
                                                    Vorstufe machbar (<?= $view->e(number_format($ingInfo['craftableQty'], 0, ',', '.')) ?>×)
                                                </span>
                                                <?php if ($ingInfo['producerRecipeId'] !== null): ?>
                                                    <a
                                                        class="btn btn--secondary btn--sm"
                                                        href="<?= $view->e($view->url('/recipes/' . $ingInfo['producerRecipeId'])) ?>"
                                                    >
                                                        → <?= $view->e($ingInfo['producerRecipeName'] ?? 'Vorstufe') ?>
                                                    </a>
                                                <?php endif; ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="badge badge--error">Fehlt</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>