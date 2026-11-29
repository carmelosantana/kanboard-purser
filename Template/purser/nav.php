<nav class="purser-nav" aria-label="<?= t('Purser') ?>">
    <ul>
        <?php foreach (['PurserController' => t('Ledger'), 'PurserRateController' => t('Rates'), 'PurserBudgetController' => t('Budgets')] as $controller => $label): ?>
            <li<?= $controller === $current ? ' class="active"' : '' ?>>
                <?= $this->url->link($label, $controller, 'index', ['plugin' => 'Purser'], false, '', '', false, '', false) ?>
            </li>
        <?php endforeach ?>
    </ul>
</nav>
