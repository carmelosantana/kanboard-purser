<section class="purser-table" aria-labelledby="purser-<?= $dimension ?>">
    <h3 id="purser-<?= $dimension ?>"><?= $heading ?></h3>
    <?php if ($rows === []): ?>
        <p class="purser-empty"><?= t('No calls match.') ?></p>
    <?php else: ?>
        <div class="table-list purser-scroll">
            <table class="table-striped" data-dimension="<?= $dimension ?>">
                <thead>
                    <tr>
                        <th scope="col"><?= ['vendor' => t('Vendor'), 'model' => t('Model'), 'project' => t('Project'), 'user' => t('User')][$dimension] ?></th>
                        <?php if ($dimension === 'model'): ?><th scope="col"><?= t('Vendor') ?></th><?php endif ?>
                        <th scope="col" class="purser-num"><?= t('Value') ?></th>
                        <th scope="col" class="purser-num"><?= t('Calls') ?></th>
                        <th scope="col" class="purser-num"><?= t('Tokens') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <?php $vendor = $dimension === 'vendor' ? $row['key'] : ($row['vendor'] ?? null); ?>
                        <tr data-key="<?= $this->text->e((string) $row['key']) ?>">
                            <th scope="row">
                                <?php if ($row['key'] === null): ?>
                                    <em><?= $dimension === 'user' ? t('No user') : t('No project') ?></em>
                                <?php else: ?>
                                    <?= $this->text->e((string) $row['label']) ?>
                                    <?php if (! empty($row['deleted'])): ?><small>(<?= t('deleted') ?>)</small><?php endif ?>
                                <?php endif ?>
                            </th>
                            <?php if ($dimension === 'model'): ?><td><?= $this->text->e($row['vendor']) ?></td><?php endif ?>
                            <td class="purser-num" data-col="value"><?= $this->purser->value($row, $vendor) ?></td>
                            <td class="purser-num" data-col="calls"><?= $this->purser->count($row['calls']) ?></td>
                            <td class="purser-num" data-col="tokens"><?= $this->purser->count($row['tokens']) ?></td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
</section>
