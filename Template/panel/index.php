<section class="purser" data-purser-panel>
    <div class="page-header">
        <h2><?= t('Purser') ?></h2>
        <?= $this->render('Purser:purser/nav', ['current' => 'PurserController']) ?>
    </div>

    <?php if (! $recording): ?>
        <div data-slot="callout" data-tone="info" class="purser-note">
            <p><?= t('AiConnector 1.7.0 or later records AI calls. Until it is installed, Purser has no Kanboard calls to show.') ?></p>
        </div>
    <?php endif ?>

    <?= $this->render('Purser:panel/cards', ['month' => $month, 'budgets' => $budgets]) ?>
    <?= $this->render('Purser:panel/filters', ['form' => $form, 'options' => $options]) ?>
    <?= $this->render('Purser:panel/chart', ['daily' => $daily]) ?>

    <div class="purser-tables">
        <?= $this->render('Purser:panel/table', ['dimension' => 'vendor', 'heading' => t('By vendor'), 'rows' => $tables['vendor']]) ?>
        <?= $this->render('Purser:panel/table', ['dimension' => 'model', 'heading' => t('By model'), 'rows' => $tables['model']]) ?>
        <?= $this->render('Purser:panel/plugins', ['rows' => $tables['plugin'], 'features' => $features]) ?>
        <?= $this->render('Purser:panel/table', ['dimension' => 'project', 'heading' => t('By project'), 'rows' => $tables['project']]) ?>
        <?= $this->render('Purser:panel/table', ['dimension' => 'user', 'heading' => t('By user'), 'rows' => $tables['user']]) ?>
        <?= $this->render('Purser:panel/context', ['context' => $context]) ?>
    </div>
</section>
