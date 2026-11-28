<?php

namespace Kanboard\Plugin\Purser\Model;

use DateTimeImmutable;
use Kanboard\Core\Base;

/**
 * Soft monthly budgets: scope `all` or one vendor id. Spent is the priced month-to-date value in the app timezone;
 * unpriced calls add nothing to it and are counted beside it, so an understated figure is visible. Nothing is ever
 * blocked: over the limit, remaining goes negative and the level stays warn95.
 */
class BudgetModel extends Base
{
    public const TABLE = 'purser_budgets';
    public const ALL = 'all';

    /** @return list<array{scope:string, limit:int, spent:int, remaining:int, level:string, unpriced:int}> `all` first, then vendors */
    public function status(int $now): array
    {
        $budgets = $this->db->table(self::TABLE)->findAll();
        if ($budgets === []) {
            return [];
        }

        $ledger = new LedgerQuery($this->container);
        $monthStart = (new DateTimeImmutable('@'.$now))->setTimezone($ledger->timezone())
            ->modify('first day of this month')->setTime(0, 0)->getTimestamp();
        $vendors = $ledger->by('vendor', ['from' => $monthStart, 'to' => $now + 1]);

        $out = [];
        foreach ($budgets as $budget) {
            $scope = (string) $budget['scope'];
            $spent = 0;
            $unpriced = 0;
            foreach ($vendors as $vendor) {
                // Compared in PHP: exact, whatever the column collation does with case or trailing spaces.
                if ($scope === self::ALL || $vendor['key'] === $scope) {
                    $spent += $vendor['value_micro_usd'];
                    $unpriced += $vendor['unpriced'];
                }
            }
            $limit = (int) $budget['monthly_limit_micro_usd'];
            $level = match (true) {
                $spent * 100 >= $limit * (int) $budget['warn_pct_2'] => 'warn95',
                $spent * 100 >= $limit * (int) $budget['warn_pct_1'] => 'warn80',
                default => 'ok',
            };
            $out[] = ['scope' => $scope, 'limit' => $limit, 'spent' => $spent, 'remaining' => $limit - $spent, 'level' => $level, 'unpriced' => $unpriced];
        }
        usort($out, static fn (array $a, array $b): int => [$a['scope'] !== self::ALL, $a['scope']] <=> [$b['scope'] !== self::ALL, $b['scope']]);

        return $out;
    }
}
