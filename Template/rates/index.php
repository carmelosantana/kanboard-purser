<section class="purser" data-purser-rates-page>
    <div class="page-header">
        <h2><?= t('Rates') ?></h2>
        <?= $this->render('Purser:purser/nav', ['current' => 'PurserRateController']) ?>
    </div>

    <p class="purser-lede"><?= t('Rates are USD per million tokens. A price change is a new version from its effective date; calls already priced keep the version they were priced with.') ?></p>

    <div class="purser-actions">
        <form method="post" action="<?= $this->url->href('PurserRateController', 'import', ['plugin' => 'Purser']) ?>">
            <?= $this->form->csrf() ?>
            <button type="submit" class="btn"><?= t('Import seed rates') ?></button>
        </form>
        <form method="post" action="<?= $this->url->href('PurserRateController', 'reprice', ['plugin' => 'Purser']) ?>">
            <?= $this->form->csrf() ?>
            <button type="submit" class="btn"><?= t('Reprice unpriced calls') ?></button>
        </form>
    </div>

    <section class="purser-table" aria-labelledby="purser-rate-versions">
        <h3 id="purser-rate-versions"><?= t('Versions') ?></h3>
        <?php if ($rates === []): ?>
            <p class="purser-empty"><?= t('No rates yet. Import the seed rates or add a version below.') ?></p>
        <?php else: ?>
            <div class="table-list purser-scroll">
                <table class="table-striped" data-purser-rates>
                    <thead>
                        <tr>
                            <th scope="col"><?= t('Vendor') ?></th>
                            <th scope="col"><?= t('Model') ?></th>
                            <th scope="col"><?= t('Effective from') ?></th>
                            <th scope="col" class="purser-num"><?= t('Input') ?></th>
                            <th scope="col" class="purser-num"><?= t('Cache read') ?></th>
                            <th scope="col" class="purser-num"><?= t('Cache write') ?></th>
                            <th scope="col" class="purser-num"><?= t('Output') ?></th>
                            <th scope="col"><?= t('Long context') ?></th>
                            <th scope="col"><?= t('Source') ?></th>
                            <th scope="col"><?= t('Verified') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rates as $rate): ?>
                            <tr data-rate="<?= (int) $rate['id'] ?>" data-model="<?= $this->text->e($rate['model']) ?>" data-effective="<?= gmdate('Y-m-d', $rate['effective_from']) ?>">
                                <td><?= $this->text->e($rate['vendor']) ?></td>
                                <th scope="row"><?= $this->text->e($rate['model']) ?></th>
                                <td><?= gmdate('Y-m-d', $rate['effective_from']) ?></td>
                                <?php foreach (['input', 'cache_read', 'cache_write', 'output'] as $column): ?>
                                    <td class="purser-num" data-col="<?= $column ?>"><?= $this->text->e($rate[$column]) ?></td>
                                <?php endforeach ?>
                                <td data-col="long-context">
                                    <?php if ($rate['threshold_tokens'] !== null): ?>
                                        <?php if ($rate['cache_read_above'] === null): ?>
                                            <?= $this->text->e(t('over %s: %s in, %s out', $this->purser->count($rate['threshold_tokens']), $rate['input_above'], $rate['output_above'])) ?>
                                        <?php else: ?>
                                            <?= $this->text->e(t('over %s: %s in, %s out, %s cache read', $this->purser->count($rate['threshold_tokens']), $rate['input_above'], $rate['output_above'], $rate['cache_read_above'])) ?>
                                        <?php endif ?>
                                    <?php else: ?>
                                        —
                                    <?php endif ?>
                                </td>
                                <td class="purser-source"><?= $this->text->e($rate['source_url']) ?></td>
                                <td><?= $rate['verified_at'] === null ? '—' : gmdate('Y-m-d', $rate['verified_at']) ?></td>
                            </tr>
                        <?php endforeach ?>
                    </tbody>
                </table>
            </div>
        <?php endif ?>
    </section>

    <section class="purser-form" aria-labelledby="purser-add-rate">
        <h3 id="purser-add-rate"><?= t('Add a version') ?></h3>
        <?php if ($error !== null): ?>
            <div data-slot="callout" data-tone="error" class="purser-note" data-purser-error role="alert">
                <p><?= $this->text->e($error) ?></p>
            </div>
        <?php endif ?>
        <form method="post" action="<?= $this->url->href('PurserRateController', 'save', ['plugin' => 'Purser']) ?>" data-purser-rate-form autocomplete="off">
            <?= $this->form->csrf() ?>
            <datalist id="purser-vendors">
                <?php foreach ($vendors as $vendor): ?>
                    <option value="<?= $this->text->e($vendor) ?>"></option>
                <?php endforeach ?>
            </datalist>
            <div class="purser-fields">
                <div>
                    <?= $this->form->label(t('Vendor'), 'vendor') ?>
                    <?= $this->form->text('vendor', $values, [], ['required', 'list="purser-vendors"', 'maxlength="191"', 'placeholder="openai or custom:host"']) ?>
                </div>
                <div>
                    <?= $this->form->label(t('Model'), 'model') ?>
                    <?= $this->form->text('model', $values, [], ['required', 'maxlength="191"']) ?>
                </div>
                <div>
                    <?= $this->form->label(t('Effective from (UTC)'), 'effective_from') ?>
                    <?= $this->form->text('effective_from', $values, [], ['required', 'placeholder="YYYY-MM-DD"', 'pattern="\d{4}-\d{2}-\d{2}"']) ?>
                </div>
                <?php foreach (['input' => t('Input'), 'cache_read' => t('Cache read'), 'cache_write' => t('Cache write'), 'output' => t('Output')] as $field => $label): ?>
                    <div>
                        <?= $this->form->label($label.' '.t('(USD / Mtok)'), $field) ?>
                        <?= $this->form->text($field, $values, [], ['required', 'inputmode="decimal"', 'placeholder="0.00"']) ?>
                    </div>
                <?php endforeach ?>
                <div>
                    <?= $this->form->label(t('Long-context threshold (tokens)'), 'threshold_tokens') ?>
                    <?= $this->form->text('threshold_tokens', $values, [], ['inputmode="numeric"']) ?>
                </div>
                <div>
                    <?= $this->form->label(t('Input above threshold'), 'input_above') ?>
                    <?= $this->form->text('input_above', $values, [], ['inputmode="decimal"']) ?>
                </div>
                <div>
                    <?= $this->form->label(t('Output above threshold'), 'output_above') ?>
                    <?= $this->form->text('output_above', $values, [], ['inputmode="decimal"']) ?>
                </div>
                <div>
                    <?= $this->form->label(t('Cache read above threshold'), 'cache_read_above') ?>
                    <?= $this->form->text('cache_read_above', $values, [], ['inputmode="decimal"', 'placeholder="'.$this->text->e(t('Cache read')).'"']) ?>
                </div>
                <div class="purser-wide">
                    <?= $this->form->label(t('Source URL'), 'source_url') ?>
                    <?= $this->form->text('source_url', $values, [], ['required', 'maxlength="512"']) ?>
                </div>
                <div>
                    <?= $this->form->label(t('Verified on'), 'verified_at') ?>
                    <?= $this->form->text('verified_at', $values, [], ['placeholder="YYYY-MM-DD"']) ?>
                </div>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-blue"><?= t('Add version') ?></button>
            </div>
        </form>
    </section>
</section>
