<?php

namespace Kanboard\Plugin\Purser\Helper;

use Kanboard\Core\Base;

/** Formatting for the Purser templates: money from integer micro-USD, token counts, and a row's value cell. */
class PurserHelper extends Base
{
    /** The only vendor Pricer stores as `local`, at $0. */
    private const LOCAL_VENDOR = 'ollama-local';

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
     * A row's value as escaped HTML: "local ($0)" for a local vendor; unpriced calls as a count beside the priced
     * value, and alone (never $0) when every call is unpriced.
     *
     * @param array{value_micro_usd:int, calls:int, unpriced:int} $row
     */
    public function value(array $row, ?string $vendor = null): string
    {
        if ($vendor === self::LOCAL_VENDOR) {
            return $this->helper->text->e(t('local ($0)'));
        }
        $parts = [];
        if ($row['calls'] > $row['unpriced']) {
            $parts[] = $this->helper->text->e($this->money($row['value_micro_usd']));
        }
        if ($row['unpriced'] > 0) {
            $parts[] = '<span data-slot="pill" data-tone="warning">'.$this->helper->text->e(t('%s unpriced', $this->count($row['unpriced']))).'</span>';
        }

        return implode(' ', $parts);
    }
}
