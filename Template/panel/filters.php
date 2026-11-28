<form class="purser-filters" method="get" action="<?= $this->url->dir() ?>" role="search" aria-label="<?= t('Filters') ?>">
    <input type="hidden" name="controller" value="PurserController">
    <input type="hidden" name="action" value="index">
    <input type="hidden" name="plugin" value="Purser">
    <label><?= t('From') ?> <input type="date" name="from" value="<?= $this->text->e($form['from'] ?? '') ?>"></label>
    <label><?= t('To') ?> <input type="date" name="to" value="<?= $this->text->e($form['to'] ?? '') ?>"></label>
    <?php foreach (['vendor' => t('Vendor'), 'ai_plugin' => t('Plugin'), 'feature' => t('Feature')] as $key => $label): ?>
        <label><?= $label ?>
            <select name="<?= $key ?>">
                <option value=""><?= t('All') ?></option>
                <?php $values = $options[$key]; if (isset($form[$key]) && ! in_array($form[$key], $values, true)) { $values[] = $form[$key]; } ?>
                <?php foreach ($values as $value): ?>
                    <option value="<?= $this->text->e($value) ?>"<?= ($form[$key] ?? null) === $value ? ' selected' : '' ?>><?= $this->text->e($value) ?></option>
                <?php endforeach ?>
            </select>
        </label>
    <?php endforeach ?>
    <button type="submit" class="btn btn-blue"><?= t('Filter') ?></button>
    <?= $this->url->link(t('Reset'), 'PurserController', 'index', ['plugin' => 'Purser']) ?>
</form>
