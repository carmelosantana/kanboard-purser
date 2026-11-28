<?php
$vendors = [];
$max = 0;
$total = 0;
foreach ($daily as $day) {
    $vendors += array_fill_keys(array_keys($day), true);
    $max = max($max, array_sum($day));
    $total += array_sum($day);
}
$vendors = array_keys($vendors);
sort($vendors, SORT_STRING);
$series = array_flip($vendors);
$dates = array_keys($daily);
$summary = t('%s from %s to %s', $this->purser->money($total), reset($dates), end($dates));
?>
<figure class="purser-chart" data-purser-chart>
    <figcaption>
        <strong><?= t('Daily value by vendor') ?></strong>
        <output data-purser-readout data-default="<?= $this->text->e($summary) ?>"><?= $this->text->e($summary) ?></output>
    </figcaption>
    <svg viewBox="0 0 <?= count($daily) ?> 100" preserveAspectRatio="none" role="img" aria-label="<?= $this->text->e(t('Daily value by vendor').': '.$summary) ?>">
        <?php $x = 0; foreach ($daily as $date => $day): ?>
            <?php
            $dayTotal = array_sum($day);
            $detail = [];
            foreach ($day as $vendor => $value) {
                $detail[] = $vendor.' '.$this->purser->money($value);
            }
            $detail = $date.': '.$this->purser->money($dayTotal).($detail === [] ? '' : ' ('.implode(', ', $detail).')');
            ?>
            <g data-date="<?= $this->text->e($date) ?>" data-total="<?= $this->text->e($this->purser->money($dayTotal)) ?>" data-detail="<?= $this->text->e($detail) ?>" tabindex="0" aria-label="<?= $this->text->e($detail) ?>">
                <title><?= $this->text->e($detail) ?></title>
                <rect class="purser-chart-hit" x="<?= $x ?>" y="0" width="1" height="100"></rect>
                <?php $y = 100.0; foreach ($day as $vendor => $value): ?>
                    <?php $h = $max > 0 ? round($value / $max * 100, 3) : 0; $y -= $h; ?>
                    <rect data-vendor="<?= $this->text->e($vendor) ?>" data-series="<?= $series[$vendor] % 5 + 1 ?>" x="<?= $x + 0.1 ?>" y="<?= round($y, 3) ?>" width="0.8" height="<?= $h ?>"></rect>
                <?php endforeach ?>
            </g>
        <?php $x++; endforeach ?>
    </svg>
    <?php if ($vendors === []): ?>
        <p class="purser-empty"><?= t('No priced spend in this window.') ?></p>
    <?php else: ?>
        <ul class="purser-legend">
            <?php foreach ($vendors as $vendor): ?>
                <li><span class="purser-swatch" data-series="<?= $series[$vendor] % 5 + 1 ?>" aria-hidden="true"></span><?= $this->text->e($vendor) ?></li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>
</figure>
