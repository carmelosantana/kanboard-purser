<?php

namespace Kanboard\Plugin\Purser\Model;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Kanboard\Core\Base;
use RuntimeException;

/**
 * Read-only aggregates over purser_calls for the panel and the budgets.
 *
 * Value is the sum of value_micro_usd, so an unpriced call (NULL) adds nothing and is counted in `unpriced` instead,
 * and a local call adds its stored 0 and is counted in `local`. Tokens are input + output: input already holds cache reads and writes, output
 * already holds reasoning. Every sum is cast to int in PHP, because MariaDB returns DECIMAL and Postgres NUMERIC for
 * SUM over BIGINT, and every sort happens in PHP, because the databases order NULLs differently.
 *
 * Filter keys: `from` (Unix seconds, inclusive), `to` (Unix seconds, exclusive), `vendor`, `plugin`, `feature`
 * (exact strings). A null or '' filter is no filter.
 */
class LedgerQuery extends Base
{
    public const DIMENSIONS = ['vendor', 'model', 'plugin', 'feature', 'project', 'user'];

    private const TIME_FILTERS = ['from' => '>=', 'to' => '<'];
    private const TEXT_FILTERS = ['vendor', 'plugin', 'feature'];
    private const MAX_DAYS = 366;

    /** One aggregate list shared by every query; its two placeholders are the 'unpriced' and 'local' states. */
    private const AGGREGATES = 'SUM(c.value_micro_usd) AS value_micro_usd, COUNT(*) AS calls, '
        .'SUM(c.input) AS input_tokens, SUM(c.output) AS output_tokens, '
        .'SUM(CASE WHEN c.priced = ? THEN 1 ELSE 0 END) AS unpriced, '
        .'SUM(CASE WHEN c.priced = ? THEN 1 ELSE 0 END) AS local_calls';
    private const AGGREGATE_PARAMS = ['unpriced', 'local'];

    /**
     * @param array<string, mixed> $filter
     * @return array{value_micro_usd:int, calls:int, tokens:int, unpriced:int, local:int}
     */
    public function totals(array $filter): array
    {
        [$where, $params] = self::where($filter);
        $rows = $this->fetch('SELECT '.self::AGGREGATES.' FROM purser_calls c'.$where, [...self::AGGREGATE_PARAMS, ...$params]);

        return self::aggregates($rows[0] ?? []);
    }

    /**
     * Priced spend per app-timezone day for the $days days ending on the day of $now (default: the current time), or
     * on the day before `to` when that filter is set, stacked by
     * vendor. Every day in the window is a key, in order; a day with no spend is []. Unpriced and local calls are
     * left out: the chart shows money.
     *
     * @param array<string, mixed> $filter
     * @return array<string, array<string, int>> Y-m-d => vendor => micro-USD
     */
    public function daily(array $filter, int $days = 90, ?int $now = null): array
    {
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException('Purser: days must be between 1 and '.self::MAX_DAYS);
        }
        [$where, $params] = self::where($filter);
        $tz = $this->timezone();
        $last = isset($filter['to']) && $filter['to'] !== '' ? $filter['to'] - 1 : ($now ?? time());
        $start = (new DateTimeImmutable('@'.$last))->setTimezone($tz)->setTime(0, 0)->modify('-'.($days - 1).' days');

        // boundaries[i] is local midnight starting day i; boundaries[$days] ends the window. Stepping by calendar day
        // keeps 23- and 25-hour days right, and setTime() again on each day keeps a skipped midnight (the zone
        // springs forward at 00:00, as America/Santiago does) from moving every later boundary to 01:00.
        $boundaries = [];
        $out = [];
        for ($i = 0; $i <= $days; $i++) {
            $day = $start->modify("+$i days")->setTime(0, 0);
            $boundaries[] = $day->getTimestamp();
            if ($i < $days) {
                $out[$day->format('Y-m-d')] = [];
            }
        }
        $dates = array_keys($out);

        $case = [];
        $caseParams = [];
        // Newest day first: recent rows are the most numerous and match on an early WHEN.
        for ($i = $days - 1; $i >= 0; $i--) {
            $case[] = 'WHEN c.created_at >= ? THEN ?';
            array_push($caseParams, $boundaries[$i], $i);
        }
        $sql = 'SELECT d.bucket, d.vendor, SUM(d.value_micro_usd) AS value_micro_usd FROM ('
            .'SELECT CASE '.implode(' ', $case).' END AS bucket, c.vendor, c.value_micro_usd FROM purser_calls c'
            .self::and($where, 'c.priced = ? AND c.created_at >= ? AND c.created_at < ?')
            .') d GROUP BY d.bucket, d.vendor';
        $rows = $this->fetch($sql, [...$caseParams, ...$params, 'priced', $boundaries[0], $boundaries[$days]]);

        foreach ($rows as $row) {
            $out[$dates[(int) $row['bucket']]][(string) $row['vendor']] = (int) $row['value_micro_usd'];
        }
        foreach ($out as &$vendors) {
            ksort($vendors, SORT_STRING);
        }

        return $out;
    }

    /**
     * Aggregates grouped by one dimension, highest value first (then most calls, then key, NULL last). Each row has
     * key, label, value_micro_usd, calls, tokens, unpriced and local; `model` rows add `vendor` (the same model name at two
     * vendors is two rows, and a call with no returned model counts under its requested model); `feature` rows add
     * `plugin`; `project` rows add `deleted`, and a deleted project is labelled `#<id>`. A NULL key (no feature,
     * project or user) has a NULL label.
     *
     * @param array<string, mixed> $filter
     * @return list<array<string, mixed>>
     */
    public function by(string $dimension, array $filter): array
    {
        [$where, $params] = self::where($filter);
        [$select, $join, $group] = match ($dimension) {
            'vendor' => ['c.vendor AS k', '', 'c.vendor'],
            'model' => ['c.vendor AS vendor, COALESCE(c.model, c.requested_model) AS k', '', 'c.vendor, COALESCE(c.model, c.requested_model)'],
            'plugin' => ['c.plugin AS k', '', 'c.plugin'],
            'feature' => ['c.plugin AS plugin, c.feature AS k', '', 'c.plugin, c.feature'],
            'project' => ['c.project_id AS k, p.name AS name', ' LEFT JOIN projects p ON p.id = c.project_id', 'c.project_id, p.name'],
            'user' => ['c.user_id AS k, u.name AS name, u.username AS username', ' LEFT JOIN users u ON u.id = c.user_id', 'c.user_id, u.name, u.username'],
            default => throw new InvalidArgumentException('Purser: unknown ledger dimension'),
        };
        $rows = $this->fetch(
            'SELECT '.$select.', '.self::AGGREGATES.' FROM purser_calls c'.$join.$where.' GROUP BY '.$group,
            [...self::AGGREGATE_PARAMS, ...$params],
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = self::label($dimension, $row) + self::aggregates($row);
        }
        // Value and calls descending, then key ascending with NULL last, then vendor or plugin. String keys go
        // through strcmp: <=> would compare numeric strings such as "10" and "9" as numbers.
        usort($out, static fn (array $a, array $b): int => [$b['value_micro_usd'], $b['calls'], $b['key'] !== null] <=> [$a['value_micro_usd'], $a['calls'], $a['key'] !== null]
            ?: self::compareKeys($a['key'], $b['key'])
            ?: strcmp($a['vendor'] ?? $a['plugin'] ?? '', $b['vendor'] ?? $b['plugin'] ?? ''));

        return $out;
    }

    /**
     * Estimated context tokens per category over the filtered calls, largest first.
     *
     * @param array<string, mixed> $filter
     * @return array<string, int>
     */
    public function context(array $filter): array
    {
        [$where, $params] = self::where($filter);
        $rows = $this->fetch(
            'SELECT x.category, SUM(x.est_tokens) AS tokens FROM purser_context x JOIN purser_calls c ON c.id = x.call_id'
            .$where.' GROUP BY x.category',
            $params,
        );

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['category']] = (int) $row['tokens'];
        }
        uksort($out, static fn (string $a, string $b): int => [$out[$b], $a] <=> [$out[$a], $b]);

        return $out;
    }

    /** Ids compare as numbers, names as strings. */
    private static function compareKeys(int|string|null $a, int|string|null $b): int
    {
        return is_string($a) && is_string($b) ? strcmp($a, $b) : $a <=> $b;
    }

    /** The application timezone (not the viewer's), so every admin sees the same days and budgets; UTC if unset or invalid. */
    public function timezone(): DateTimeZone
    {
        try {
            return new DateTimeZone((string) $this->configModel->get('application_timezone', 'UTC'));
        } catch (\Exception) {
            return new DateTimeZone('UTC');
        }
    }

    /** Local midnight starting the date $value (Y-m-d) in the app timezone, or null when it is not a real date. */
    public function day(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $this->timezone());

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    /** Local midnight starting the app-timezone month that holds $now. */
    public function monthStart(int $now): DateTimeImmutable
    {
        return (new DateTimeImmutable('@'.$now))->setTimezone($this->timezone())->modify('first day of this month')->setTime(0, 0);
    }

    /**
     * @param array<string, mixed> $filter
     * @return array{0: string, 1: list<int|string>} a WHERE clause (or '') and its bound values
     */
    private static function where(array $filter): array
    {
        $unknown = array_diff(array_keys($filter), [...array_keys(self::TIME_FILTERS), ...self::TEXT_FILTERS]);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Purser: unknown ledger filter');
        }

        $conditions = [];
        $params = [];
        foreach (self::TIME_FILTERS as $key => $operator) {
            $value = $filter[$key] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (! is_int($value) || $value < 0) {
                throw new InvalidArgumentException("Purser: the $key filter must be Unix seconds");
            }
            $conditions[] = "c.created_at $operator ?";
            $params[] = $value;
        }
        foreach (self::TEXT_FILTERS as $key) {
            $value = $filter[$key] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (! is_string($value)) {
                throw new InvalidArgumentException("Purser: the $key filter must be a string");
            }
            $conditions[] = "c.$key = ?";
            $params[] = $value;
        }

        return [$conditions === [] ? '' : ' WHERE '.implode(' AND ', $conditions), $params];
    }

    /** Appends conditions to a WHERE clause from where(). */
    private static function and(string $where, string $conditions): string
    {
        return $where === '' ? ' WHERE '.$conditions : $where.' AND '.$conditions;
    }

    /**
     * @param list<int|string> $params
     * @return list<array<string, mixed>>
     */
    private function fetch(string $sql, array $params): array
    {
        $statement = $this->db->execute($sql, $params);
        if ($statement === false) {
            throw new RuntimeException('Purser: a ledger query failed');
        }

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{value_micro_usd:int, calls:int, tokens:int, unpriced:int, local:int}
     */
    private static function aggregates(array $row): array
    {
        return [
            'value_micro_usd' => (int) ($row['value_micro_usd'] ?? 0),
            'calls' => (int) ($row['calls'] ?? 0),
            'tokens' => (int) ($row['input_tokens'] ?? 0) + (int) ($row['output_tokens'] ?? 0),
            'unpriced' => (int) ($row['unpriced'] ?? 0),
            'local' => (int) ($row['local_calls'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function label(string $dimension, array $row): array
    {
        if ($dimension === 'project' || $dimension === 'user') {
            $id = $row['k'] === null ? null : (int) $row['k'];
            $name = $dimension === 'user' ? (($row['name'] ?? '') !== '' ? $row['name'] : $row['username']) : $row['name'];
            $out = ['key' => $id, 'label' => $id === null ? null : ($name ?? '#'.$id)];

            return $dimension === 'project' ? $out + ['deleted' => $id !== null && $name === null] : $out;
        }

        $key = $row['k'] === null ? null : (string) $row['k'];
        $out = ['key' => $key, 'label' => $key];

        return match ($dimension) {
            'model' => $out + ['vendor' => (string) $row['vendor']],
            'feature' => $out + ['plugin' => (string) $row['plugin']],
            default => $out,
        };
    }
}
