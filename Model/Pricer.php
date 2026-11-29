<?php

namespace Kanboard\Plugin\Purser\Model;

/**
 * Prices one call in integer micro-USD. A rate is USD per million tokens, so tokens × rate is micro-USD exactly.
 * Rates are decimal strings with up to 9 places; the sum is kept in integers (whole micro-USD plus a remainder in
 * 1e-9 micro-USD) and rounded half-up once, on the total. No floats.
 */
final class Pricer
{
    private const NANO = 1_000_000_000;

    /**
     * @param array<string, ?int> $usage input, cache_read, cache_write, output, reasoning (php-agents' figures)
     * @param array<string, mixed>|null $rate a purser_rates row
     * @return array{priced: string, value_micro_usd: ?int}
     */
    public function price(array $usage, ?array $rate, string $vendor): array
    {
        if ($vendor === 'ollama-local') {
            return ['priced' => 'local', 'value_micro_usd' => 0];
        }
        $input = $usage['input'] ?? null;
        $output = $usage['output'] ?? null;
        if ($rate === null || $input === null || $output === null) {
            return ['priced' => 'unpriced', 'value_micro_usd' => null];
        }

        $cacheRead = (int) ($usage['cache_read'] ?? 0);
        $cacheWrite = (int) ($usage['cache_write'] ?? 0);
        // promptTokens includes cache reads and writes; reasoning is already inside completionTokens.
        $plainInput = max(0, (int) $input - $cacheRead - $cacheWrite);

        $above = $rate['threshold_tokens'] !== null && (int) $input > (int) $rate['threshold_tokens'];
        $value = self::sum([
            [$plainInput, $above ? $rate['input_above'] : $rate['input']],
            // No vendor publishes an above-threshold cache-write price, so cache_write has no above rate.
            [$cacheRead, $above ? ($rate['cache_read_above'] ?? $rate['cache_read']) : $rate['cache_read']],
            [$cacheWrite, $rate['cache_write']],
            [(int) $output, $above ? $rate['output_above'] : $rate['output']],
        ]);

        return $value === null
            ? ['priced' => 'unpriced', 'value_micro_usd' => null]
            : ['priced' => 'priced', 'value_micro_usd' => $value];
    }

    /**
     * Σ tokens × rate in micro-USD, rounded half-up. Null if the total does not fit an integer.
     *
     * @param list<array{int, string}> $terms
     */
    private static function sum(array $terms): ?int
    {
        $whole = 0;
        $remainder = 0;
        foreach ($terms as [$tokens, $rate]) {
            [$units, $nanos] = self::decimal((string) $rate);
            // $nanos < 1e9, so $tokens × $nanos fits for any token count below 9.2e9.
            $fraction = $tokens * $nanos;
            $product = $tokens * $units;
            if (! is_int($fraction) || ! is_int($product)) {
                return null;
            }
            $whole += $product + intdiv($fraction, self::NANO);
            if (! is_int($whole)) {
                return null;
            }
            $remainder += $fraction % self::NANO;
        }
        $whole += intdiv($remainder, self::NANO);
        if (! is_int($whole)) {
            return null;
        }
        if ($remainder % self::NANO < self::NANO / 2) {
            return $whole;
        }

        return $whole < PHP_INT_MAX ? $whole + 1 : null;
    }

    /** "12.5" => [12, 500000000]: the whole part and the fraction in 1e-9 units. */
    private static function decimal(string $rate): array
    {
        [$units, $fraction] = array_pad(explode('.', $rate, 2), 2, '');

        return [(int) $units, (int) str_pad($fraction, 9, '0')];
    }
}
