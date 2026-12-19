<?php

namespace Kanboard\Plugin\Purser\Model;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/**
 * The handlers behind mcp-tools.json: the panel's figures and the Budgets form, for app admins. The application ACL in
 * Plugin.php covers routes only, so every handler checks the role itself. Refusals are InvalidArgumentException, whose
 * message reaches the caller.
 *
 * Money leaves as exact decimal strings made from the integer micro-USD. An unpriced call is never shown as $0.
 */
final class McpSpending extends Base
{
    private const MAX_DAYS = 366;
    private const MAX_DAILY_DAYS = 92;
    private const MAX_DAILY_ROWS = 1000;
    private const MAX_BUDGETS = 100;
    private const MAX_UNPRICED_MODELS = 10;
    private const MAX_LABEL = 191;
    private const LEVELS = ['ok' => 'ok', 'warn80' => 'first_warning', 'warn95' => 'second_warning'];

    /** @param ?\Closure(): int $clock Unix seconds; null uses the current time */
    public function __construct($container, private ?\Closure $clock = null)
    {
        parent::__construct($container);
    }

    public function spendingSummary(array $args): array
    {
        $this->requireAdmin();
        $ledger = $this->ledger();
        $now = $this->now();
        $start = $ledger->monthStart($now);
        // The panel's cards: from the start of the month to this second.
        $filter = ['from' => $start->getTimestamp(), 'to' => $now + 1];

        $percentages = array_column($this->budgets()->all(), null, 'scope');
        $budgets = [];
        $status = $this->budgets()->status($now);
        foreach (array_slice($status, 0, self::MAX_BUDGETS) as $budget) {
            $budgets[] = [
                'scope' => $budget['scope'],
                'limit_usd' => self::usd($budget['limit']),
                'spent_usd' => self::usd($budget['spent']),
                'remaining_usd' => self::usd($budget['remaining']),
                'unpriced_calls' => $budget['unpriced'],
                'first_warning_percent' => $percentages[$budget['scope']]['warn_pct_1'],
                'second_warning_percent' => $percentages[$budget['scope']]['warn_pct_2'],
                'level' => $budget['remaining'] < 0 ? 'over_limit' : self::LEVELS[$budget['level']],
            ];
        }

        $unpriced = array_values(array_filter($ledger->by('model', $filter), static fn (array $row): bool => $row['unpriced'] > 0));
        usort($unpriced, static fn (array $a, array $b): int => $b['unpriced'] <=> $a['unpriced']);

        return [
            'from' => $start->format('Y-m-d'),
            'to' => $this->today()->format('Y-m-d'),
            'timezone' => $ledger->timezone()->getName(),
            'total' => self::figures($ledger->totals($filter)),
            'budgets' => $budgets,
            'budgets_total' => count($status),
            // A call is unpriced because its model had no rate, or because it came back without token counts.
            'unpriced_models' => array_map(fn (array $row): array => [
                'vendor' => $row['vendor'],
                'model' => $row['key'],
                'unpriced_calls' => $row['unpriced'],
                'has_rate' => $this->container['purserRateModel']->find($row['vendor'], $row['key'], '', $now) !== null,
            ], array_slice($unpriced, 0, self::MAX_UNPRICED_MODELS)),
            'unpriced_models_total' => count($unpriced),
            'rates_url' => $this->helper->url->to('PurserRateController', 'index', ['plugin' => 'Purser'], '', true),
            'recording' => $this->container['purserAiConnectorProbe']->recordsUsage(),
        ];
    }

    public function spendingBreakdown(array $args): array
    {
        $this->requireAdmin();
        $limit = $args['limit'] ?? 50;
        $offset = $args['offset'] ?? 0;
        if ($limit < 1 || $limit > 200 || $offset < 0) {
            throw new InvalidArgumentException(t('limit must be from 1 to 200, and offset must be 0 or more.'));
        }
        [$range, $filter] = $this->range($args, self::MAX_DAYS);
        $rows = $this->ledger()->by($args['by'], $filter);
        $next = $offset + $limit;

        return $range + [
            'by' => $args['by'],
            'total' => self::figures($this->ledger()->totals($filter)),
            'rows' => array_map(self::row(...), array_slice($rows, $offset, $limit)),
            'next_offset' => $next < count($rows) ? $next : null,
        ];
    }

    public function dailySpending(array $args): array
    {
        $this->requireAdmin();
        [$range, $filter, $days] = $this->range($args, self::MAX_DAILY_DAYS);
        $rows = [];
        foreach ($this->ledger()->daily($filter, $days) as $date => $vendors) {
            foreach ($vendors as $vendor => $micro) {
                $rows[] = ['date' => $date, 'vendor' => (string) $vendor, 'value_usd' => self::usd($micro)];
            }
        }

        return $range + [
            'total' => self::figures($this->ledger()->totals($filter)),
            'rows' => array_slice($rows, 0, self::MAX_DAILY_ROWS),
            'truncated' => count($rows) > self::MAX_DAILY_ROWS,
        ];
    }

    public function setBudget(array $args): array
    {
        $this->requireAdmin();
        $scope = $args['scope'];
        $previous = $this->budget($scope);
        $errors = $this->budgets()->save([
            'scope' => $scope,
            'limit' => $args['monthly_limit_usd'],
            'warn_pct_1' => (string) ($args['first_warning_percent'] ?? $previous['first_warning_percent'] ?? BudgetModel::WARN_1),
            'warn_pct_2' => (string) ($args['second_warning_percent'] ?? $previous['second_warning_percent'] ?? BudgetModel::WARN_2),
        ]);
        if ($errors !== []) {
            throw new InvalidArgumentException(implode(' ', array_unique($errors)));
        }

        return ['budget' => $this->budget($scope), 'previous' => $previous];
    }

    private function requireAdmin(): void
    {
        if (! $this->userSession->isAdmin()) {
            throw new AccessDeniedException();
        }
    }

    private function ledger(): LedgerQuery
    {
        return $this->container['purserLedgerQuery'];
    }

    private function budgets(): BudgetModel
    {
        return $this->container['purserBudgetModel'];
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    private function today(): DateTimeImmutable
    {
        return (new DateTimeImmutable('@'.$this->now()))->setTimezone($this->ledger()->timezone());
    }

    /** @return ?array{scope: string, limit_usd: string, first_warning_percent: int, second_warning_percent: int} */
    private function budget(string $scope): ?array
    {
        $row = array_column($this->budgets()->all(), null, 'scope')[$scope] ?? null;

        return $row === null ? null : [
            'scope' => $scope,
            'limit_usd' => self::usd($row['limit']),
            'first_warning_percent' => $row['warn_pct_1'],
            'second_warning_percent' => $row['warn_pct_2'],
        ];
    }

    /**
     * The range asked for, by default the month to date, with the text filters. Unlike the panel, a bad date or a
     * backwards range is refused, so an answer never covers days nobody asked for.
     *
     * @return array{0: array{from: string, to: string, timezone: string}, 1: array<string, int|string>, 2: int} the
     *         range as shown, the ledger filter, and the number of days
     */
    private function range(array $args, int $maxDays): array
    {
        $ledger = $this->ledger();
        $from = $args['from'] ?? $ledger->monthStart($this->now())->format('Y-m-d');
        $to = $args['to'] ?? $this->today()->format('Y-m-d');
        $first = $ledger->day($from);
        $last = $ledger->day($to);
        if ($first === null || $last === null) {
            throw new InvalidArgumentException(t('Dates must be real days written as YYYY-MM-DD.'));
        }
        // Counted in UTC: a local day that a clock change shortens is still one day.
        $utc = new DateTimeZone('UTC');
        $days = (int) (new DateTimeImmutable($from, $utc))->diff(new DateTimeImmutable($to, $utc))->format('%r%a') + 1;
        if ($days < 1) {
            throw new InvalidArgumentException(e('The range is backwards: from is %s and to is %s.', $from, $to));
        }
        if ($days > $maxDays) {
            throw new InvalidArgumentException(t('The range may cover at most %d days.', $maxDays));
        }

        // The ledger's `to` is exclusive: the next local midnight.
        $filter = ['from' => $first->getTimestamp(), 'to' => $last->modify('+1 day')->setTime(0, 0)->getTimestamp()];
        foreach (['vendor', 'plugin', 'feature'] as $key) {
            $filter[$key] = trim($args[$key] ?? '');
        }

        return [['from' => $from, 'to' => $to, 'timezone' => $ledger->timezone()->getName()], $filter, $days];
    }

    /** One LedgerQuery::by() row: its key, label and dimension extras, then the figures. */
    private static function row(array $row): array
    {
        $names = array_diff_key($row, ['value_micro_usd' => 0, 'calls' => 0, 'tokens' => 0, 'unpriced' => 0, 'local' => 0]);
        if ($names['label'] !== null) {
            $names['label'] = mb_substr($names['label'], 0, self::MAX_LABEL, 'UTF-8');
        }

        return $names + self::figures($row);
    }

    /** value_usd is null when every call is unpriced, as in PurserHelper::amount(). */
    private static function figures(array $row): array
    {
        return [
            'value_usd' => $row['calls'] > 0 && $row['unpriced'] === $row['calls'] ? null : self::usd($row['value_micro_usd']),
            'calls' => $row['calls'],
            'tokens' => $row['tokens'],
            'unpriced_calls' => $row['unpriced'],
            'local_calls' => $row['local'],
        ];
    }

    private static function usd(int $micro): string
    {
        return sprintf('%s%d.%06d', $micro < 0 ? '-' : '', intdiv(abs($micro), 1_000_000), abs($micro) % 1_000_000);
    }
}
