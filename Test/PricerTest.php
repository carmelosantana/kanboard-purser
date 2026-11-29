<?php

use Kanboard\Plugin\Purser\Model\Pricer;
use PHPUnit\Framework\TestCase;

// Value = Σ tokens × rate (USD per Mtok), which is micro-USD exactly; rounded half-up once, on the total.
class PricerTest extends TestCase
{
    /** @param array<string, mixed> $overrides */
    private static function rate(array $overrides = []): array
    {
        return $overrides + [
            'input' => '3.00', 'cache_read' => '0.30', 'cache_write' => '3.75', 'output' => '15.00',
            'threshold_tokens' => null, 'input_above' => null, 'output_above' => null, 'cache_read_above' => null,
        ];
    }

    /** @param array<string, mixed> $overrides */
    private static function usage(array $overrides = []): array
    {
        return $overrides + ['input' => 10000, 'cache_read' => 4000, 'cache_write' => 1000, 'output' => 2000, 'reasoning' => null];
    }

    private static function value(array $usage, array $rate, string $vendor = 'anthropic'): ?int
    {
        return (new Pricer())->price($usage, $rate, $vendor)['value_micro_usd'];
    }

    // php-agents' promptTokens includes cache reads and writes, so plain input is what is left.
    // Mutation that fails it: not subtracting cache from input.
    public function testCacheIsSplitOutOfInput(): void
    {
        $this->assertSame(
            ['priced' => 'priced', 'value_micro_usd' => 15000 + 1200 + 3750 + 30000],
            (new Pricer())->price(self::usage(), self::rate(), 'anthropic'),
        );
        $this->assertSame(49950, self::value(self::usage(), self::rate()));
    }

    public function testNullCacheCountsAsZero(): void
    {
        $usage = self::usage(['input' => 10000, 'cache_read' => null, 'cache_write' => null]);
        $this->assertSame(30000 + 30000, self::value($usage, self::rate()));
    }

    // completionTokens already includes reasoning tokens.
    public function testReasoningIsNotDoubleCounted(): void
    {
        $this->assertSame(49950, self::value(self::usage(['reasoning' => 1500]), self::rate()));
        $this->assertSame(49950, self::value(self::usage(['reasoning' => 0]), self::rate()));
    }

    // Above threshold_tokens (compared with input), input_above and output_above replace the plain input and output
    // rates; with no cache_read_above, the cache rates stay.
    public function testThresholdSwitchesRates(): void
    {
        $rate = self::rate(['threshold_tokens' => 200000, 'input_above' => '6.00', 'output_above' => '22.50']);

        $above = self::usage(['input' => 250000, 'cache_read' => 40000, 'cache_write' => 10000, 'output' => 1000]);
        $this->assertSame(1200000 + 12000 + 37500 + 22500, self::value($above, $rate));

        $at = self::usage(['input' => 200000, 'cache_read' => 0, 'cache_write' => 0, 'output' => 1000]);
        $this->assertSame(200000 * 3 + 1000 * 15, self::value($at, $rate), 'at the threshold the plain rates apply');
    }

    /** grok-4.3 as xAI publishes it: every rate doubles at or above 200k prompt tokens, cached input included. */
    private static function grok(array $overrides = []): array
    {
        return self::rate($overrides + [
            'input' => '1.25', 'cache_read' => '0.20', 'cache_write' => '1.25', 'output' => '2.50',
            'threshold_tokens' => 199999, 'input_above' => '2.50', 'output_above' => '5.00', 'cache_read_above' => '0.40',
        ]);
    }

    // Above the threshold, cache_read_above replaces cache_read; cache_write has no above-threshold price.
    // Mutation that fails it: the Pricer ignoring cache_read_above.
    public function testCacheReadAboveAppliesAboveTheThreshold(): void
    {
        $usage = self::usage(['input' => 250000, 'cache_read' => 100000, 'cache_write' => 10000, 'output' => 1000]);
        $this->assertSame(350000 + 40000 + 12500 + 5000, self::value($usage, self::grok()), '100k cache reads at 0.40');

        $below = self::usage(['input' => 150000, 'cache_read' => 100000, 'cache_write' => 0, 'output' => 1000]);
        $this->assertSame(62500 + 20000 + 2500, self::value($below, self::grok()), 'below the threshold the base cache_read applies');
    }

    // A null cache_read_above means the base cache_read applies above the threshold too.
    // Mutation that fails it: the null fallback not using cache_read.
    public function testNullCacheReadAboveFallsBackToCacheRead(): void
    {
        $usage = self::usage(['input' => 250000, 'cache_read' => 100000, 'cache_write' => 0, 'output' => 1000]);
        $this->assertSame(375000 + 20000 + 5000, self::value($usage, self::grok(['cache_read_above' => null])));
        $this->assertSame(375000 + 20000 + 5000, self::value($usage, array_diff_key(self::grok(), ['cache_read_above' => 1])), 'a row read without the column');
    }

    public function testNullRateIsUnpricedWithNullValue(): void
    {
        $this->assertSame(['priced' => 'unpriced', 'value_micro_usd' => null], (new Pricer())->price(self::usage(), null, 'openai'));
    }

    public function testOllamaLocalIsLocalWithValueZero(): void
    {
        $expected = ['priced' => 'local', 'value_micro_usd' => 0];
        $this->assertSame($expected, (new Pricer())->price(self::usage(), null, 'ollama-local'));
        $this->assertSame($expected, (new Pricer())->price(self::usage(), self::rate(), 'ollama-local'), 'a rate never prices local');
        $this->assertSame($expected, (new Pricer())->price(self::usage(['input' => null, 'output' => null]), null, 'ollama-local'));
        $this->assertSame('priced', (new Pricer())->price(self::usage(), self::rate(), 'ollama-cloud')['priced']);
    }

    // A call with no usage figures (stopped before the provider reported) has no value to state: unpriced, never 0.
    public function testMissingInputOrOutputIsUnpriced(): void
    {
        foreach ([['input' => null], ['output' => null]] as $missing) {
            $this->assertSame(['priced' => 'unpriced', 'value_micro_usd' => null], (new Pricer())->price(self::usage($missing), self::rate(), 'anthropic'));
        }
    }

    public function testRoundsHalfUpOnceOnTheTotal(): void
    {
        $rate = self::rate(['input' => '0.5', 'cache_read' => '0', 'cache_write' => '0', 'output' => '0.499999999']);
        $none = ['cache_read' => 0, 'cache_write' => 0];
        $this->assertSame(1, self::value(self::usage(['input' => 1, 'output' => 0] + $none), $rate), '0.5 rounds up');
        $this->assertSame(0, self::value(self::usage(['input' => 0, 'output' => 1] + $none), $rate), '0.499999999 rounds down');
        $this->assertSame(1, self::value(self::usage(['input' => 1, 'output' => 1] + $none), $rate), '0.999999999 is rounded on the total');
        $fourTenths = self::rate(['input' => '0.4', 'cache_read' => '0', 'cache_write' => '0', 'output' => '0.4']);
        $this->assertSame(1, self::value(self::usage(['input' => 1, 'output' => 1] + $none), $fourTenths), 'no per-component rounding (0 + 0)');
    }

    // Nine decimal places at two billion tokens, beyond what a float carries exactly.
    public function testLargeCountsStayExact(): void
    {
        $rate = self::rate(['input' => '1000.123456789', 'output' => '0.000000001']);
        $usage = self::usage(['input' => 2_000_000_000, 'cache_read' => 0, 'cache_write' => 0, 'output' => 2_000_000_000]);
        $this->assertSame(2_000_246_913_578 + 2, self::value($usage, $rate));
    }

    // Fractions that add up past one micro-USD carry into the whole part before rounding.
    // Mutation that fails it: dropping the carry of the summed remainders.
    public function testSummedFractionsCarry(): void
    {
        $none = ['cache_read' => 0, 'cache_write' => 0];
        $sixTenths = self::rate(['input' => '0.6', 'output' => '0.6']);
        $this->assertSame(1, self::value(self::usage(['input' => 1, 'output' => 1] + $none), $sixTenths), '1.2 is 1');
        $twoAndAHalf = self::rate(['input' => '1.9', 'output' => '0.6']);
        $this->assertSame(3, self::value(self::usage(['input' => 1, 'output' => 1] + $none), $twoAndAHalf), '2.5 carries to 2, rounds to 3');
    }

    // A total past PHP_INT_MAX is unpriced, never a TypeError (the caller would lose the call) or a wrong number.
    public function testOverflowIsUnpricedNotAnError(): void
    {
        $unpriced = ['priced' => 'unpriced', 'value_micro_usd' => null];
        $usage = self::usage(['input' => 9223373, 'cache_read' => 1, 'cache_write' => 0, 'output' => 0]);

        // Whole part is exactly PHP_INT_MAX; the .5 round-up overflows.
        $roundUp = self::rate(['input' => '999999999999', 'cache_read' => '36863999179.5']);
        $this->assertSame($unpriced, (new Pricer())->price($usage, $roundUp, 'anthropic'));

        // Whole part is PHP_INT_MAX; 0.6 + 0.6 carries one more.
        $carry = self::rate(['input' => '999999999999', 'cache_read' => '36863999179.6', 'output' => '0.6']);
        $this->assertSame($unpriced, (new Pricer())->price(['output' => 1] + $usage, $carry, 'anthropic'));

        // One below: still priced, exactly.
        $max = self::rate(['input' => '999999999999', 'cache_read' => '36863999179.4']);
        $this->assertSame(['priced' => 'priced', 'value_micro_usd' => PHP_INT_MAX], (new Pricer())->price($usage, $max, 'anthropic'));
    }

    // Cache figures larger than input cannot make plain input negative.
    public function testPlainInputIsNeverNegative(): void
    {
        $this->assertSame(1200 + 3750 + 30000, self::value(self::usage(['input' => 3000]), self::rate()));
    }
}
