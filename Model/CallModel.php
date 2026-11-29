<?php

namespace Kanboard\Plugin\Purser\Model;

use Kanboard\Core\Base;
use LogicException;
use RuntimeException;

/**
 * Records one aiconnector.usage payload: resolves the vendor, finds the rate in force, prices the call, then inserts
 * one purser_calls row and one purser_context row per category, in one transaction. Numbers and ids only: the payload
 * carries no prompt or response text, and nothing else is read from it.
 */
class CallModel extends Base
{
    public const TABLE = 'purser_calls';
    public const CONTEXT_TABLE = 'purser_context';

    /** Column widths, in characters (VARCHAR counts characters on MariaDB utf8mb4 and Postgres). */
    private const WIDTHS = [
        'provider' => 32, 'profile_id' => 64, 'requested_model' => 191, 'model' => 191, 'operation' => 32,
        'request_id' => 255, 'response_id' => 255,
    ];
    private const CATEGORY = '/^[a-z][a-z0-9_]{0,31}\z/';
    /** As AiConnector's UsageEmitter caps it. */
    private const CONTEXT_MAX = 16;
    /** The integer columns are 32-bit INT on MariaDB and Postgres. */
    private const INT_MAX = 2147483647;
    private const UNATTRIBUTED = 'unattributed';
    /**
     * AiConnector's own shapes (UsageEmitter's plugin pattern, ProviderRegistry::FEATURE_ID_PATTERN), copied so Purser
     * loads without AiConnector. Anything else is not stored: no space can reach these columns, which matters because
     * MariaDB's utf8mb4_bin ignores trailing spaces when it compares and groups.
     */
    private const PLUGIN_PATTERN = '/^[A-Za-z0-9_]{1,64}\z/';
    private const FEATURE_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,63}\z/';

    /** @param array<string, mixed> $payload the frozen aiconnector.usage keys */
    public function record(array $payload): int
    {
        // Commit, rollback and PicoDb's rollback on any SQL error act on the whole connection: inside a caller's
        // transaction they would commit or erase the caller's work. Refuse before any query.
        if ($this->db->getConnection()->inTransaction()) {
            throw new LogicException('CallModel::record() must not run inside a database transaction.');
        }

        $now = time();
        $vendor = (new VendorResolver())->resolve((string) ($payload['provider_type'] ?? ''), (string) ($payload['base_url'] ?? ''));
        $requested = self::text($payload['requested_model'] ?? null, 'requested_model') ?? '';
        $model = self::text($payload['model'] ?? null, 'model');
        $failed = (bool) ($payload['failed'] ?? false);
        $usage = [];
        foreach (['input', 'cache_read', 'cache_write', 'output', 'reasoning'] as $field) {
            $usage[$field] = self::count($payload[$field] ?? null);
        }

        $rate = (new RateModel($this->container))->find($vendor, $model ?? '', $requested, $now);
        $price = (new Pricer())->price($usage, $rate, $vendor);
        $priced = $price['priced'] === 'priced';

        $row = [
            'created_at' => $now,
            'source' => 'kanboard',
            'vendor' => $vendor,
            'provider' => self::text($payload['provider_type'] ?? null, 'provider') ?? '',
            'profile_id' => self::text($payload['profile_id'] ?? null, 'profile_id'),
            'requested_model' => $requested,
            'model' => $model,
            'operation' => self::text($payload['operation'] ?? null, 'operation') ?? '',
            'plugin' => self::matching($payload['plugin'] ?? null, self::PLUGIN_PATTERN) ?? self::UNATTRIBUTED,
            'feature' => self::matching($payload['feature'] ?? null, self::FEATURE_PATTERN),
            'user_id' => $this->existingUser(self::id($payload['user_id'] ?? null)),
            'project_id' => self::id($payload['project_id'] ?? null),
            'task_id' => self::id($payload['task_id'] ?? null),
            'run_id' => self::id($payload['run_id'] ?? null),
            'request_id' => self::text($payload['request_id'] ?? null, 'request_id'),
            'response_id' => self::text($payload['response_id'] ?? null, 'response_id'),
            'duration_ms' => self::count($payload['duration_ms'] ?? null),
            'outcome' => $failed ? 'failed' : 'ok',
            'usage_complete' => ($payload['usage_complete'] ?? false) === true ? 1 : 0,
            'rate_id' => $priced ? $rate['id'] : null,
            'rate_match' => $priced ? $rate['rate_match'] : null,
            'value_micro_usd' => $price['value_micro_usd'],
            'priced' => $price['priced'],
        ] + $usage;

        $this->db->startTransaction();
        try {
            $callId = $this->db->table(self::TABLE)->persist($row);
            if ($callId === false) {
                throw new RuntimeException('Purser: the call row was not inserted');
            }
            foreach (self::context($payload['context'] ?? []) as $category => $tokens) {
                $added = $this->db->table(self::CONTEXT_TABLE)->insert(['call_id' => (int) $callId, 'category' => $category, 'est_tokens' => $tokens]);
                if (! $added) {
                    throw new RuntimeException('Purser: a context row was not inserted');
                }
            }
            $this->db->closeTransaction();
        } catch (\Throwable $e) {
            $this->db->cancelTransaction();
            throw $e;
        }

        return (int) $callId;
    }

    /** Unpriced rows read and written per batch, each batch in its own short transaction. */
    public const REPRICE_BATCH = 500;
    protected int $batchSize = self::REPRICE_BATCH;

    /** @var array<string, list<array<string, mixed>>> rate versions by vendor and model, for one reprice run */
    private array $versions = [];

    /**
     * Prices the calls stored as unpriced, each with the rate version in force at its own created_at, and returns
     * how many it priced. Calls that still have no rate stay unpriced; priced and local calls are never read or
     * written, so a priced call keeps the version it was priced with.
     *
     * The backlog is paged by id, and each batch commits on its own: on SQLite a long write transaction would make
     * record() wait, and a call record() cannot store is lost. Each pair's rate versions are read once per run.
     */
    public function repriceUnpriced(): int
    {
        // As in record(): the transactions below would commit or roll back a caller's work.
        if ($this->db->getConnection()->inTransaction()) {
            throw new LogicException('CallModel::repriceUnpriced() must not run inside a database transaction.');
        }

        $this->versions = [];
        $pricer = new Pricer();
        $repriced = 0;
        $lastId = 0;
        do {
            $rows = $this->db->table(self::TABLE)
                ->columns('id', 'created_at', 'vendor', 'requested_model', 'model', 'input', 'cache_read', 'cache_write', 'output', 'reasoning')
                ->eq('priced', 'unpriced')
                ->gt('id', $lastId)
                ->asc('id')
                ->limit($this->batchSize)
                ->findAll();

            $updates = [];
            foreach ($rows as $row) {
                $lastId = (int) $row['id'];
                $usage = [];
                foreach (['input', 'cache_read', 'cache_write', 'output', 'reasoning'] as $field) {
                    $usage[$field] = $row[$field] === null ? null : (int) $row[$field];
                }
                $vendor = (string) $row['vendor'];
                $rate = $this->rateAt($vendor, (string) ($row['model'] ?? ''), (string) $row['requested_model'], (int) $row['created_at']);
                $price = $pricer->price($usage, $rate, $vendor);
                if ($price['priced'] === 'priced') {
                    $updates[$lastId] = [$price['value_micro_usd'], $rate['id'], $rate['rate_match']];
                }
            }
            $repriced += $this->writePrices($updates);
        } while (count($rows) === $this->batchSize);

        return $repriced;
    }

    /**
     * RateModel::find() from memory: the newest version in force at $at for the returned model, else the requested.
     *
     * @return array<string, mixed>|null
     */
    protected function rateAt(string $vendor, string $returnedModel, string $requestedModel, int $at): ?array
    {
        foreach (['returned' => $returnedModel, 'requested' => $requestedModel] as $match => $model) {
            if ($model === '') {
                continue;
            }
            $key = $vendor."\n".$model;
            $this->versions[$key] ??= (new RateModel($this->container))->versions($vendor, $model);
            foreach ($this->versions[$key] as $version) {
                if ($version['effective_from'] <= $at) {
                    return $version + ['rate_match' => $match];
                }
            }
        }

        return null;
    }

    /**
     * One batch's prices in one short transaction. Each write re-checks that the row is still unpriced, so a row
     * priced meanwhile keeps its price; only rows actually written are counted.
     *
     * @param array<int, array{int, int, string}> $updates id => [value_micro_usd, rate_id, rate_match]
     */
    private function writePrices(array $updates): int
    {
        if ($updates === []) {
            return 0;
        }
        $written = 0;
        $this->db->startTransaction();
        try {
            foreach ($updates as $id => [$value, $rateId, $match]) {
                $statement = $this->db->execute(
                    'UPDATE '.self::TABLE.' SET priced = ?, value_micro_usd = ?, rate_id = ?, rate_match = ? WHERE id = ? AND priced = ?',
                    ['priced', $value, $rateId, $match, $id, 'unpriced'],
                );
                if ($statement === false) {
                    throw new RuntimeException('Purser: an unpriced call was not repriced');
                }
                $written += $statement->rowCount();
            }
            $this->db->closeTransaction();
        } catch (\Throwable $e) {
            $this->db->cancelTransaction();
            throw $e;
        }

        return $written;
    }

    /** A user deleted since the call began would fail the foreign key and lose the call: store NULL instead. */
    private function existingUser(?int $userId): ?int
    {
        return $userId !== null && $this->db->table('users')->eq('id', $userId)->exists() ? $userId : null;
    }

    /** A string cut to its column's width, or null. */
    private static function text(mixed $value, string $column): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return mb_substr($value, 0, self::WIDTHS[$column], 'UTF-8');
    }

    /** The string when it matches $pattern, else null. */
    private static function matching(mixed $value, string $pattern): ?string
    {
        return is_string($value) && preg_match($pattern, $value) === 1 ? $value : null;
    }

    /** A positive id, else null. */
    private static function id(mixed $value): ?int
    {
        return is_int($value) && $value > 0 && $value <= self::INT_MAX ? $value : null;
    }

    /** A non-negative count that fits the column, else null (null keeps "not reported" apart from 0). */
    private static function count(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 && $value <= self::INT_MAX ? $value : null;
    }

    /** @return array<string, int> the first CONTEXT_MAX well-formed category => estimated tokens; anything else is dropped */
    private static function context(mixed $context): array
    {
        $rows = [];
        foreach (is_array($context) ? $context : [] as $category => $tokens) {
            if (count($rows) === self::CONTEXT_MAX) {
                break;
            }
            $tokens = self::count($tokens);
            if (is_string($category) && preg_match(self::CATEGORY, $category) === 1 && $tokens !== null) {
                $rows[$category] = $tokens;
            }
        }

        return $rows;
    }
}
