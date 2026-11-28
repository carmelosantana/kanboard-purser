<?php if ($this->user->hasAccess('PanelController', 'index')): ?>
<li>
    <?= $this->url->icon('money', t('Purser'), 'PanelController', 'index', ['plugin' => 'Purser']) ?>
</li>
<?php endif ?>
