<?php

namespace Kanboard\Plugin\Purser\Model;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Kanboard\Core\Base;
use RuntimeException;

/**
 * Versioned rates in USD per million tokens, stored as decimal strings. A version is identified by
 * (vendor, model, effective_from) and is never updated: a price change is a new version.
 */
class RateModel extends Base
{
    public const TABLE = 'purser_rates';
    public const SEED = __DIR__.'/../Data/rates.seed.json';

    private const RATES = ['input', 'cache_read', 'cache_write', 'output'];
    /** cache_read_above is optional within the long-context group: null leaves cache_read in force above the threshold. */
    private const ABOVE_RATES = ['input_above', 'output_above', 'cache_read_above'];
    private const INT_COLUMNS = ['id', 'threshold_tokens', 'effective_from', 'verified_at', 'created_at'];
    /** Up to 9 decimal places, so Pricer can scale a rate to integer nano-USD per token-million. */
    private const DECIMAL = '/^\d{1,12}(\.\d{1,9})?\z/';

    /**
     * Inserts one rate version. effective_from and verified_at take Unix seconds or a YYYY-MM-DD date (UTC midnight).
     *
     * @param array<string, mixed> $rate
     * @throws InvalidArgumentException on a malformed rate
     */
    public function add(array $rate): int
    {
        $row = self::row($rate);
        $id = $this->db->table(self::TABLE)->persist($row);
        if ($id === false) {
            // PicoDb reports a duplicate key as false, not an exception.
            throw new RuntimeException('Purser: a rate version for that vendor, model and effective_from already exists');
        }

        return (int) $id;
    }

    /**
     * The validated row add() inserts.
     *
     * @param array<string, mixed> $rate
     * @return array<string, mixed>
     * @throws InvalidArgumentException
     */
    private static function row(array $rate): array
    {
        $row = [
            'vendor' => self::vendor($rate),
            'model' => self::text($rate, 'model', 191),
            'threshold_tokens' => self::positiveIntOrNull($rate['threshold_tokens'] ?? null, 'threshold_tokens'),
            'effective_from' => self::timestamp($rate['effective_from'] ?? null, 'effective_from'),
            'source_url' => self::text($rate, 'source_url', 512),
            'verified_at' => ($rate['verified_at'] ?? null) === null ? null : self::timestamp($rate['verified_at'], 'verified_at'),
            'created_at' => time(),
        ];
        foreach (self::RATES as $column) {
            $row[$column] = self::decimal($rate[$column] ?? null, $column);
        }
        foreach (self::ABOVE_RATES as $column) {
            $row[$column] = ($rate[$column] ?? null) === null ? null : self::decimal($rate[$column], $column);
        }
        $longContext = array_filter([$row['threshold_tokens'], $row['input_above'], $row['output_above']], static fn ($v) => $v !== null);
        if (count($longContext) !== 0 && count($longContext) !== 3) {
            throw new InvalidArgumentException('Purser: threshold_tokens, input_above and output_above are all set or all null');
        }
        if ($row['cache_read_above'] !== null && count($longContext) !== 3) {
            throw new InvalidArgumentException('Purser: cache_read_above must be null unless threshold_tokens, input_above and output_above are set');
        }

        return $row;
    }

    /**
     * The version in force at $at for the returned model, else for the requested model, with rate_match saying which.
     * Model names match exactly: a dated snapshot never borrows its alias's rate by prefix.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $vendor, string $returnedModel, string $requestedModel, int $at): ?array
    {
        foreach (['returned' => $returnedModel, 'requested' => $requestedModel] as $match => $model) {
            if ($model === '') {
                continue;
            }
            $row = $this->db->table(self::TABLE)
                ->eq('vendor', $vendor)
                ->eq('model', $model)
                ->lte('effective_from', $at)
                ->desc('effective_from')
                ->findOne();
            if ($row) {
                return self::normalise($row) + ['rate_match' => $match];
            }
        }

        return null;
    }

    /**
     * Every version of one vendor and model, newest effective_from first, as find() reads them: the same exact
     * match on the same columns, so a caller that picks the first one in force at a time gets find()'s answer.
     *
     * @return list<array<string, mixed>>
     */
    public function versions(string $vendor, string $model): array
    {
        return array_map(self::normalise(...), $this->db->table(self::TABLE)
            ->eq('vendor', $vendor)
            ->eq('model', $model)
            ->desc('effective_from')
            ->findAll());
    }

    /**
     * Every version, newest first within each vendor and model.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return array_map(self::normalise(...), $this->db->table(self::TABLE)
            ->asc('vendor')
            ->asc('model')
            ->desc('effective_from')
            ->findAll());
    }

    /**
     * Adds the seed rows not already present (same vendor, model and effective_from); the table's unique key on
     * those three columns is the backstop. Returns how many rows it added.
     */
    public function importSeed(?string $path = null): int
    {
        $json = @file_get_contents($path ?? self::SEED);
        if ($json === false) {
            throw new RuntimeException('Purser: the seed rates file cannot be read');
        }
        $rows = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('Purser: the seed rates file is not a list');
        }

        // Validate every row before inserting any, so a bad seed adds nothing.
        $new = [];
        foreach ($rows as $rate) {
            if (! is_array($rate)) {
                throw new InvalidArgumentException('Purser: a seed rate is not an object');
            }
            $row = self::row($rate);
            $key = $row['vendor']."\n".$row['model']."\n".$row['effective_from'];
            $exists = isset($new[$key]) || $this->db->table(self::TABLE)
                ->eq('vendor', $row['vendor'])
                ->eq('model', $row['model'])
                ->eq('effective_from', $row['effective_from'])
                ->exists();
            if (! $exists) {
                $new[$key] = $row;
            }
        }

        $this->db->startTransaction();
        try {
            foreach ($new as $row) {
                if ($this->db->table(self::TABLE)->persist($row) === false) {
                    throw new RuntimeException('Purser: a seed rate version was added by someone else during the import');
                }
            }
            $this->db->closeTransaction();
        } catch (\Throwable $e) {
            $this->db->cancelTransaction();
            throw $e;
        }
        return count($new);
    }

    /** @param array<string, mixed> $row */
    private static function normalise(array $row): array
    {
        foreach (self::INT_COLUMNS as $column) {
            $row[$column] = $row[$column] === null ? null : (int) $row[$column];
        }

        return $row;
    }

    /** @param array<string, mixed> $rate */
    private static function vendor(array $rate): string
    {
        $vendor = self::text($rate, 'vendor', 191);
        if (! VendorResolver::isVendor($vendor)) {
            throw new InvalidArgumentException('Purser: vendor must be a known vendor id or custom:<host>[:<port>]');
        }

        return $vendor;
    }

    /** @param array<string, mixed> $rate */
    private static function text(array $rate, string $field, int $max): string
    {
        $value = $rate[$field] ?? null;
        if (! is_string($value) || $value === '' || trim($value) !== $value || strlen($value) > $max) {
            throw new InvalidArgumentException("Purser: $field must be a non-empty, unpadded string of at most $max bytes");
        }

        return $value;
    }

    private static function decimal(mixed $value, string $field): string
    {
        if (! is_string($value) || preg_match(self::DECIMAL, $value) !== 1) {
            throw new InvalidArgumentException("Purser: $field must be a decimal string such as \"3.00\"");
        }

        return $value;
    }

    private static function positiveIntOrNull(mixed $value, string $field): ?int
    {
        if ($value === null) {
            return null;
        }
        if (! is_int($value) || $value <= 0) {
            throw new InvalidArgumentException("Purser: $field must be a positive integer or null");
        }

        return $value;
    }

    /** Unix seconds, or a YYYY-MM-DD date taken as midnight UTC. */
    private static function timestamp(mixed $value, string $field): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value)) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
            if ($date !== false && $date->format('Y-m-d') === $value) {
                return $date->getTimestamp();
            }
        }
        throw new InvalidArgumentException("Purser: $field must be Unix seconds or a YYYY-MM-DD date");
    }
}
