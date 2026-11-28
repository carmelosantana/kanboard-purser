<section class="purser-table" aria-labelledby="purser-plugin">
    <h3 id="purser-plugin"><?= t('By plugin and feature') ?></h3>
    <?php if ($rows === []): ?>
        <p class="purser-empty"><?= t('No calls match.') ?></p>
    <?php else: ?>
        <div class="table-list purser-scroll">
            <table class="table-striped" data-dimension="plugin">
                <thead>
                    <tr>
                        <th scope="col"><?= t('Plugin / feature') ?></th>
                        <th scope="col" class="purser-num"><?= t('Value') ?></th>
                        <th scope="col" class="purser-num"><?= t('Calls') ?></th>
                        <th scope="col" class="purser-num"><?= t('Tokens') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr data-key="<?= $this->text->e($row['key']) ?>" data-plugin="<?= $this->text->e($row['key']) ?>">
                            <th scope="row"><?= $this->text->e($row['label']) ?></th>
                            <td class="purser-num" data-col="value"><?= $this->purser->value($row) ?></td>
                            <td class="purser-num" data-col="calls"><?= $this->purser->count($row['calls']) ?></td>
                            <td class="purser-num" data-col="tokens"><?= $this->purser->count($row['tokens']) ?></td>
                        </tr>
                        <?php foreach ($features[$row['key']] ?? [] as $feature): ?>
                            <tr class="purser-sub" data-key="<?= $this->text->e((string) $feature['key']) ?>" data-feature-of="<?= $this->text->e($row['key']) ?>">
                                <th scope="row"><?= $feature['key'] === null ? '<em>'.t('No feature').'</em>' : $this->text->e($feature['label']) ?></th>
                                <td class="purser-num" data-col="value"><?= $this->purser->value($feature) ?></td>
                                <td class="purser-num" data-col="calls"><?= $this->purser->count($feature['calls']) ?></td>
                                <td class="purser-num" data-col="tokens"><?= $this->purser->count($feature['tokens']) ?></td>
                            </tr>
                        <?php endforeach ?>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
</section>
