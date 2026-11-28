<div class="purser-cards" role="list" aria-label="<?= t('This month') ?>">
    <div data-slot="stat-tile" class="purser-card" role="listitem" data-card="value">
        <span><?= t('Value this month') ?></span>
        <strong><?= $month['calls'] > 0 && $month['calls'] === $month['unpriced'] ? '—' : $this->text->e($this->purser->money($month['value_micro_usd'])) ?></strong>
    </div>
    <div data-slot="stat-tile" class="purser-card" role="listitem" data-card="calls">
        <span><?= t('Calls') ?></span>
        <strong><?= $this->purser->count($month['calls']) ?></strong>
    </div>
    <div data-slot="stat-tile" class="purser-card" role="listitem" data-card="tokens">
        <span><?= t('Tokens') ?></span>
        <strong><?= $this->purser->count($month['tokens']) ?></strong>
    </div>
    <div data-slot="stat-tile" class="purser-card" role="listitem" data-card="unpriced" data-level="<?= $month['unpriced'] > 0 ? 'warn80' : 'ok' ?>">
        <span><?= t('Unpriced calls') ?></span>
        <strong><?= $this->purser->count($month['unpriced']) ?></strong>
    </div>
    <?php if ($budgets === []): ?>
        <div data-slot="stat-tile" class="purser-card" role="listitem" data-card="budget">
            <span><?= t('Budget left') ?></span>
            <strong><?= t('No budget set') ?></strong>
        </div>
    <?php endif ?>
    <?php foreach ($budgets as $budget): ?>
        <div data-slot="stat-tile" class="purser-card" role="listitem" data-card="budget-<?= $this->text->e($budget['scope']) ?>" data-level="<?= $this->text->e($budget['level']) ?>">
            <span><?= $budget['scope'] === 'all' ? t('Budget left') : $this->text->e(t('Budget left: %s', $budget['scope'])) ?></span>
            <strong><?= $this->text->e($this->purser->money($budget['remaining'])) ?></strong>
            <small>
                <?= $this->text->e(t('%s of %s', $this->purser->money($budget['spent']), $this->purser->money($budget['limit']))) ?>
                <?php if ($budget['unpriced'] > 0): ?>
                    · <?= $this->text->e(t('%s unpriced', $this->purser->count($budget['unpriced']))) ?>
                <?php endif ?>
            </small>
        </div>
    <?php endforeach ?>
</div>
