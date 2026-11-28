<?php if ($this->user->hasAccess('PurserController', 'index')): ?>
<li>
    <?= $this->url->icon('money', t('Purser'), 'PurserController', 'index', ['plugin' => 'Purser']) ?>
</li>
<?php endif ?>
