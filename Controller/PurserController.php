<?php

namespace Kanboard\Plugin\Purser\Controller;

use DateTimeImmutable;
use DateTimeZone;
use Kanboard\Controller\BaseController;
use Kanboard\Plugin\Purser\Model\LedgerQuery;

/**
 * The admin panel (the application ACL in Plugin.php makes it admin-only). Cards are month to date and unfiltered, so
 * they line up with the budgets; the chart, tables and context breakdown follow the filters. Days are app-timezone days.
 */
class PurserController extends BaseController
{
    private const DEFAULT_DAYS = 90;
    private const MAX_DAYS = 366;
    private const TABLES = ['vendor', 'model', 'plugin', 'project', 'user'];
    /** GET name => ledger filter key. The plugin filter cannot be `plugin`: that query parameter routes the request. */
    public const TEXT_PARAMS = ['vendor' => 'vendor', 'ai_plugin' => 'plugin', 'feature' => 'feature'];

    public function index(): void
    {
        $ledger = $this->ledger();
        $tz = $ledger->timezone();
        $now = time();
        [$filter, $form, $days] = $this->filter($tz, $now);

        $monthStart = (new DateTimeImmutable('@'.$now))->setTimezone($tz)
            ->modify('first day of this month')->setTime(0, 0)->getTimestamp();
        $tables = [];
        foreach (self::TABLES as $dimension) {
            $tables[$dimension] = $ledger->by($dimension, $filter);
        }
        $features = [];
        foreach ($ledger->by('feature', $filter) as $row) {
            $features[$row['plugin']][] = $row;
        }

        $this->response->html($this->helper->layout->app('Purser:panel/index', [
            'title' => t('Purser'),
            'month' => $ledger->totals(['from' => $monthStart, 'to' => $now + 1]),
            'budgets' => $this->container['purserBudgetModel']->status($now),
            'daily' => $ledger->daily($filter, $days, $now),
            'tables' => $tables,
            'features' => $features,
            'context' => $ledger->context($filter),
            'form' => $form,
            'options' => [
                'vendor' => array_column($ledger->by('vendor', []), 'key'),
                'ai_plugin' => array_column($ledger->by('plugin', []), 'key'),
                'feature' => array_values(array_filter(array_column($ledger->by('feature', []), 'key'), 'is_string')),
            ],
            'recording' => $this->container['purserAiConnectorProbe']->recordsUsage(),
        ]));
    }

    private function ledger(): LedgerQuery
    {
        return $this->container['purserLedgerQuery'];
    }

    /**
     * Reads the GET filters. `from` and `to` are inclusive app-timezone dates (Y-m-d); `to` becomes the next local
     * midnight, because the ledger's `to` is exclusive. A value that is not a real date is dropped; a backwards range is swapped. The chart spans the
     * range (at most a year); daily() ends its window on the day before `to`, or today.
     *
     * @return array{0: array<string, int|string>, 1: array<string, string>, 2: int}
     */
    private function filter(DateTimeZone $tz, int $now): array
    {
        $filter = [];
        $form = [];
        $from = $this->date('from', $tz);
        $to = $this->date('to', $tz);
        if ($from !== null && $to !== null && $to < $from) {
            [$from, $to] = [$to, $from];
        }
        if ($from !== null) {
            $filter['from'] = $from->getTimestamp();
            $form['from'] = $from->format('Y-m-d');
        }
        if ($to !== null) {
            $filter['to'] = $to->modify('+1 day')->setTime(0, 0)->getTimestamp();
            $form['to'] = $to->format('Y-m-d');
        }
        foreach (self::TEXT_PARAMS as $param => $key) {
            $value = trim($this->request->getStringParam($param));
            if ($value !== '') {
                $filter[$key] = $value;
                $form[$param] = $value;
            }
        }

        $days = self::DEFAULT_DAYS;
        if ($from !== null) {
            $end = $to ?? (new DateTimeImmutable('@'.$now))->setTimezone($tz)->setTime(0, 0);
            $span = (int) $from->diff($end)->format('%r%a') + 1;
            $days = max(1, min(self::MAX_DAYS, $span));
        }

        return [$filter, $form, $days];
    }

    private function date(string $key, DateTimeZone $tz): ?DateTimeImmutable
    {
        $value = $this->request->getStringParam($key);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $tz);

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
