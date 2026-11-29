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
    public const WARN_1 = 80;
    public const WARN_2 = 95;
    /** Dollars with up to two places, below a billion: the micro-USD figure fits the column with room to spare. */
    private const DOLLARS = '/^(\d{1,9})(?:\.(\d{1,2}))?\z/';
    private const PERCENT = '/^\d{1,3}\z/';

    /**
     * Saves the budget for one scope, replacing that scope's budget if it has one. The limit is entered in dollars
     * and converted to micro-USD from its digits, never through a float.
     *
     * @param array<string, mixed> $input scope, limit (dollars), warn_pct_1, warn_pct_2
     * @return array<string, string> field => message; empty when saved
     */
    public function save(array $input): array
    {
        $errors = [];
        $scope = is_string($input['scope'] ?? null) ? $input['scope'] : '';
        if ($scope !== self::ALL && ! VendorResolver::isVendor($scope)) {
            $errors['scope'] = t('Choose "all" or a vendor id such as openai or custom:<host>[:<port>].');
        }
        $limit = self::microUsd($input['limit'] ?? null);
        if ($limit === null) {
            $errors['limit'] = t('Enter a positive amount in dollars, such as 25 or 12.50.');
        }
        $warn1 = self::percent($input['warn_pct_1'] ?? null);
        $warn2 = self::percent($input['warn_pct_2'] ?? null);
        if ($warn1 === null) {
            $errors['warn_pct_1'] = t('Enter a whole percent from 1 to 100.');
        }
        if ($warn2 === null) {
            $errors['warn_pct_2'] = t('Enter a whole percent from 1 to 100.');
        } elseif ($warn1 !== null && $warn1 >= $warn2) {
            $errors['warn_pct_2'] = t('The second warning must be higher than the first.');
        }
        if ($errors !== []) {
            return $errors;
        }

        $row = ['monthly_limit_micro_usd' => $limit, 'warn_pct_1' => $warn1, 'warn_pct_2' => $warn2];
        $table = $this->db->table(self::TABLE);
        $saved = $this->db->table(self::TABLE)->eq('scope', $scope)->exists()
            ? $table->eq('scope', $scope)->update($row)
            : $table->persist($row + ['scope' => $scope]) !== false;

        return $saved ? [] : ['scope' => t('The budget was not saved.')];
    }

    /** @return list<array{scope:string, limit:int, warn_pct_1:int, warn_pct_2:int}> `all` first, then vendors */
    public function all(): array
    {
        $out = [];
        foreach ($this->db->table(self::TABLE)->findAll() as $row) {
            $out[] = [
                'scope' => (string) $row['scope'], 'limit' => (int) $row['monthly_limit_micro_usd'],
                'warn_pct_1' => (int) $row['warn_pct_1'], 'warn_pct_2' => (int) $row['warn_pct_2'],
            ];
        }
        usort($out, static fn (array $a, array $b): int => [$a['scope'] !== self::ALL, $a['scope']] <=> [$b['scope'] !== self::ALL, $b['scope']]);

        return $out;
    }

    public function remove(string $scope): bool
    {
        return $this->db->table(self::TABLE)->eq('scope', $scope)->remove();
    }

    /** "12.50" => 12500000; null unless a positive amount of at most two places. */
    private static function microUsd(mixed $dollars): ?int
    {
        if (! is_string($dollars) || preg_match(self::DOLLARS, $dollars, $m) !== 1) {
            return null;
        }
        $micro = (int) $m[1] * 1_000_000 + (int) str_pad($m[2] ?? '', 2, '0') * 10_000;

        return $micro > 0 ? $micro : null;
    }

    private static function percent(mixed $value): ?int
    {
        if (! is_string($value) || preg_match(self::PERCENT, $value) !== 1) {
            return null;
        }
        $percent = (int) $value;

        return $percent >= 1 && $percent <= 100 ? $percent : null;
    }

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
