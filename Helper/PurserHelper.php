<?php

namespace Kanboard\Plugin\Purser\Helper;

use Kanboard\Core\Base;

/** Formatting for the Purser templates: money from integer micro-USD, token counts, and a row's value cell. */
class PurserHelper extends Base
{
    /** Whole cents, or four places under a cent so a small non-zero spend never reads as $0.00. */
    public function money(int $micro): string
    {
        $abs = abs($micro);
        $places = $abs !== 0 && $abs < 10_000 ? 4 : 2;

        return ($micro < 0 ? '-' : '').'$'.number_format($abs / 1_000_000, $places);
    }

    public function count(int $n): string
    {
        return number_format($n);
    }

    /**
     * The money part of a row, unescaped: the priced value when any call is priced, "local ($0)" when the rest are
     * local, and null when every call is unpriced, which is never shown as $0.
     *
     * @param array{value_micro_usd:int, calls:int, unpriced:int, local:int} $row
     */
    public function amount(array $row): ?string
    {
        return match (true) {
            $row['calls'] - $row['unpriced'] - $row['local'] > 0, $row['calls'] === 0 => $this->money($row['value_micro_usd']),
            $row['local'] > 0 => t('local ($0)'),
            default => null,
        };
    }

    /**
     * A row's value cell as escaped HTML: the amount, then the unpriced calls as a count.
     *
     * @param array{value_micro_usd:int, calls:int, unpriced:int, local:int} $row
     */
    public function value(array $row): string
    {
        $amount = $this->amount($row);
        $parts = $amount === null ? [] : [$this->helper->text->e($amount)];
        if ($row['unpriced'] > 0) {
            $parts[] = '<span data-slot="pill" data-tone="warning">'.$this->helper->text->e(t('%s unpriced', $this->count($row['unpriced']))).'</span>';
        }

        return implode(' ', $parts);
    }
}
