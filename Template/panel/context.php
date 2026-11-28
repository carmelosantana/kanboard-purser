<?php $total = array_sum($context); ?>
<section class="purser-table" aria-labelledby="purser-context">
    <h3 id="purser-context"><?= t('Context breakdown') ?></h3>
    <?php if ($context === []): ?>
        <p class="purser-empty"><?= t('No context estimates for these calls.') ?></p>
    <?php else: ?>
        <div class="table-list purser-scroll">
            <table class="table-striped" data-purser-context>
                <thead>
                    <tr>
                        <th scope="col"><?= t('Category') ?></th>
                        <th scope="col" class="purser-num"><?= t('Estimated tokens') ?></th>
                        <th scope="col" class="purser-num"><?= t('Share') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($context as $category => $tokens): ?>
                        <tr data-key="<?= $this->text->e($category) ?>">
                            <th scope="row"><?= $this->text->e($category) ?></th>
                            <td class="purser-num" data-col="tokens"><?= $this->purser->count($tokens) ?></td>
                            <td class="purser-num" data-col="share"><?= $total > 0 ? (int) round($tokens * 100 / $total) : 0 ?>%</td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
</section>
