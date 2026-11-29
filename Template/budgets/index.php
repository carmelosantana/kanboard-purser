<section class="purser" data-purser-budgets-page>
    <div class="page-header">
        <h2><?= t('Budgets') ?></h2>
        <?= $this->render('Purser:purser/nav', ['current' => 'PurserBudgetController']) ?>
    </div>

    <p class="purser-lede"><?= t('Budgets are soft monthly limits: one for all vendors and one per vendor if you like. The panel warns at each percentage; nothing is ever blocked.') ?></p>

    <section class="purser-table" aria-labelledby="purser-budget-list">
        <h3 id="purser-budget-list"><?= t('Monthly budgets') ?></h3>
        <?php if ($budgets === []): ?>
            <p class="purser-empty"><?= t('No budget set.') ?></p>
        <?php else: ?>
            <div class="table-list purser-scroll">
                <table class="table-striped" data-purser-budgets>
                    <thead>
                        <tr>
                            <th scope="col"><?= t('Scope') ?></th>
                            <th scope="col" class="purser-num"><?= t('Monthly limit') ?></th>
                            <th scope="col" class="purser-num"><?= t('Warnings') ?></th>
                            <th scope="col"><?= t('Actions') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($budgets as $budget): ?>
                            <tr data-scope="<?= $this->text->e($budget['scope']) ?>">
                                <th scope="row"><?= $budget['scope'] === 'all' ? t('All vendors') : $this->text->e($budget['scope']) ?></th>
                                <td class="purser-num" data-col="limit"><?= $this->text->e($this->purser->money($budget['limit'])) ?></td>
                                <td class="purser-num" data-col="warnings"><?= $budget['warn_pct_1'] ?>% · <?= $budget['warn_pct_2'] ?>%</td>
                                <td>
                                    <form method="post" action="<?= $this->url->href('PurserBudgetController', 'remove', ['plugin' => 'Purser']) ?>">
                                        <?= $this->form->csrf() ?>
                                        <input type="hidden" name="scope" value="<?= $this->text->e($budget['scope']) ?>">
                                        <button type="submit" class="btn"><?= t('Remove') ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach ?>
                    </tbody>
                </table>
            </div>
        <?php endif ?>
    </section>

    <section class="purser-form" aria-labelledby="purser-set-budget">
        <h3 id="purser-set-budget"><?= t('Set a budget') ?></h3>
        <p><?= t('Saving a scope that already has a budget replaces it.') ?></p>
        <form method="post" action="<?= $this->url->href('PurserBudgetController', 'save', ['plugin' => 'Purser']) ?>" data-purser-budget-form autocomplete="off">
            <?= $this->form->csrf() ?>
            <datalist id="purser-scopes">
                <?php foreach ($scopes as $scope): ?>
                    <option value="<?= $this->text->e($scope) ?>"></option>
                <?php endforeach ?>
            </datalist>
            <div class="purser-fields">
                <?php foreach ([
                    'scope' => [t('Scope (all or a vendor)'), ['required', 'list="purser-scopes"', 'maxlength="191"']],
                    'limit' => [t('Monthly limit (USD)'), ['required', 'inputmode="decimal"', 'placeholder="25.00"']],
                    'warn_pct_1' => [t('First warning (%%)'), ['required', 'inputmode="numeric"']],
                    'warn_pct_2' => [t('Second warning (%%)'), ['required', 'inputmode="numeric"']],
                ] as $field => [$label, $attributes]): ?>
                    <div>
                        <?= $this->form->label($label, $field) ?>
                        <?= $this->form->text($field, $values, [], $attributes) ?>
                        <?php if (isset($errors[$field])): ?>
                            <p class="purser-error" data-purser-error="<?= $field ?>" role="alert"><?= $this->text->e($errors[$field]) ?></p>
                        <?php endif ?>
                    </div>
                <?php endforeach ?>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-blue"><?= t('Save budget') ?></button>
            </div>
        </form>
    </section>
</section>
