<?php

use Kanboard\Core\Plugin\Loader;
use Kanboard\Plugin\Purser\Model\RateModel;
use Kanboard\Plugin\Purser\Model\VendorResolver;
use KanboardTests\units\Base;

// Rates are immutable versions: add() only inserts, find() picks the version in force at call time.
class RateModelTest extends Base
{
    private const T1 = 1_790_000_000;
    private const T2 = 1_795_000_000;

    protected function setUp(): void
    {
        parent::setUp();
        (new Loader($this->container))->loadSchema('Purser');
    }

    private function rates(): RateModel
    {
        return new RateModel($this->container);
    }

    private function rateCount(): int
    {
        return (int) $this->container['db']->getConnection()->query('SELECT COUNT(*) FROM purser_rates')->fetchColumn();
    }

    /** @param array<string, mixed> $overrides */
    private function rate(array $overrides = []): array
    {
        return $overrides + [
            'vendor' => 'openai', 'model' => 'gpt-4o', 'input' => '2.50', 'cache_read' => '1.25', 'cache_write' => '0',
            'output' => '10.00', 'effective_from' => self::T1, 'source_url' => 'https://openai.com/api/pricing/',
        ];
    }

    public function testAddStoresEveryFieldAndHasNoUpdate(): void
    {
        $id = $this->rates()->add($this->rate([
            'vendor' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'input' => '3.00', 'cache_read' => '0.30',
            'cache_write' => '3.75', 'output' => '15.00', 'threshold_tokens' => 200000, 'input_above' => '6.00',
            'output_above' => '22.50', 'cache_read_above' => '0.60', 'source_url' => 'https://www.anthropic.com/pricing', 'verified_at' => '2026-11-28',
        ]));
        $this->assertGreaterThan(0, $id);

        $found = $this->rates()->find('anthropic', 'claude-sonnet-5-5', 'claude-sonnet-5-5', self::T1);
        $this->assertSame($id, $found['id']);
        $this->assertSame(['3.00', '0.30', '3.75', '15.00'], [$found['input'], $found['cache_read'], $found['cache_write'], $found['output']]);
        $this->assertSame(200000, $found['threshold_tokens']);
        $this->assertSame(['6.00', '22.50', '0.60'], [$found['input_above'], $found['output_above'], $found['cache_read_above']]);
        $this->assertSame($found, $this->rates()->versions('anthropic', 'claude-sonnet-5-5')[0] + ['rate_match' => 'returned'], 'versions() reads the same columns');
        $this->assertSame(self::T1, $found['effective_from']);
        $this->assertSame(gmmktime(0, 0, 0, 11, 28, 2026), $found['verified_at'], 'a date string is stored as Unix seconds UTC');
        $this->assertIsInt($found['created_at']);

        $methods = array_map('strtolower', get_class_methods(RateModel::class));
        foreach (['update', 'edit', 'save', 'remove', 'delete'] as $verb) {
            $this->assertEmpty(array_filter($methods, static fn ($m) => str_contains($m, $verb)), "RateModel has no $verb");
        }
    }

    // Storage holds decimal strings only; a float would round.
    public function testAddRefusesNonDecimalRates(): void
    {
        foreach ([['input' => 2.5], ['output' => '1e3'], ['cache_read' => '-1'], ['input_above' => 'free'], ['effective_from' => 'soon'],
            ['threshold_tokens' => 200000, 'input_above' => '6.00', 'output_above' => '22.50', 'cache_read_above' => '0,60'],
            ['threshold_tokens' => 200000, 'input_above' => '6.00', 'output_above' => '22.50', 'cache_read_above' => 0.6]] as $bad) {
            try {
                $this->rates()->add($this->rate($bad));
                $this->fail('accepted '.json_encode($bad));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, (int) $this->container['db']->getConnection()->query('SELECT COUNT(*) FROM purser_rates')->fetchColumn());
    }

    // Long-context pricing is threshold_tokens with both above-rates, or none of them.
    // Mutation that fails it: no all-or-none check.
    public function testAddRefusesHalfFilledLongContextRates(): void
    {
        $full = ['threshold_tokens' => 200000, 'input_above' => '6.00', 'output_above' => '22.50'];
        $shapes = [];
        foreach ([['threshold_tokens'], ['input_above'], ['output_above'], ['threshold_tokens', 'input_above'],
            ['threshold_tokens', 'output_above'], ['input_above', 'output_above']] as $set) {
            $shapes[] = array_intersect_key($full, array_flip($set));
        }
        foreach ($shapes as $shape) {
            try {
                $this->rates()->add($this->rate($shape));
                $this->fail('accepted '.json_encode($shape));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, $this->rateCount());

        $this->rates()->add($this->rate($full));
        $this->rates()->add($this->rate(['effective_from' => self::T2]));
        $this->assertSame(2, $this->rateCount());
    }

    // A vendor the resolver can produce, and names with no padding: find() matches exactly, so ' gpt-4o' would never price.
    // Mutation that fails it: no vendor check.
    // cache_read_above prices cache reads above threshold_tokens, so it means nothing without the long-context group;
    // with the group it is optional, and null leaves cache_read in force above the threshold.
    // Mutation that fails it: allowing cache_read_above without a threshold.
    public function testCacheReadAboveNeedsTheLongContextGroup(): void
    {
        foreach ([['cache_read_above' => '0.60'], ['threshold_tokens' => 200000, 'cache_read_above' => '0.60'],
            ['input_above' => '6.00', 'output_above' => '22.50', 'cache_read_above' => '0.60']] as $shape) {
            try {
                $this->rates()->add($this->rate($shape));
                $this->fail('accepted '.json_encode($shape));
            } catch (InvalidArgumentException $e) {
                // A half group is refused by the all-or-none check before this one.
                $this->assertStringStartsWith(isset($shape['input_above']) || isset($shape['threshold_tokens']) ? 'Purser: ' : 'Purser: cache_read_above ', $e->getMessage(), json_encode($shape));
            }
        }
        $this->assertSame(0, $this->rateCount());

        $group = ['threshold_tokens' => 200000, 'input_above' => '6.00', 'output_above' => '22.50'];
        $without = $this->rates()->add($this->rate($group));
        $with = $this->rates()->add($this->rate($group + ['cache_read_above' => '0.60', 'effective_from' => self::T2]));
        $this->assertNull($this->rates()->find('openai', 'gpt-4o', '', self::T1)['cache_read_above']);
        $this->assertSame('0.60', $this->rates()->find('openai', 'gpt-4o', '', self::T2)['cache_read_above']);
        $this->assertSame([$with, $without], array_column($this->rates()->versions('openai', 'gpt-4o'), 'id'));
    }

    public function testAddRefusesUnknownVendorsAndPaddedNames(): void
    {
        foreach ([['vendor' => 'OpenAI'], ['vendor' => 'azure'], ['vendor' => 'custom:'], ['vendor' => 'custom:bad host'],
            ['vendor' => 'custom:Upper.example'], ['vendor' => ' openai'], ['vendor' => 'openai '],
            ['model' => ' gpt-4o'], ['model' => "gpt-4o\n"]] as $bad) {
            try {
                $this->rates()->add($this->rate($bad));
                $this->fail('accepted '.json_encode($bad));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, $this->rateCount());

        $resolver = new VendorResolver();
        $vendors = ['anthropic', 'openai', 'xai', 'gemini', 'mistral', 'openrouter', 'ollama-local', 'ollama-cloud',
            $resolver->resolve('openai', 'http://192.168.1.5:8000'), $resolver->resolve('openai', 'https://llm.example.com'),
            $resolver->resolve('openai', 'http://[::1]:8080'), $resolver->resolve('openai', 'https://'.str_repeat('a', 300).'.example')];
        foreach ($vendors as $vendor) {
            $this->rates()->add($this->rate(['vendor' => $vendor]));
        }
        $this->assertSame(count($vendors), $this->rateCount());
    }

    // PicoDb turns a duplicate-key error into false; add() must not report that as id 0.
    public function testAddThrowsOnADuplicateVersion(): void
    {
        $this->rates()->add($this->rate());

        $this->expectException(RuntimeException::class);
        $this->rates()->add($this->rate(['input' => '9.99']));
    }

    public function testFindPrefersReturnedOverRequested(): void
    {
        $returned = $this->rates()->add($this->rate(['model' => 'gpt-4o-2024-08-06', 'input' => '2.00']));
        $this->rates()->add($this->rate());

        $found = $this->rates()->find('openai', 'gpt-4o-2024-08-06', 'gpt-4o', self::T1 + 1);
        $this->assertSame($returned, $found['id']);
        $this->assertSame('returned', $found['rate_match']);
    }

    public function testFindFallsBackToRequestedWithRateMatchRequested(): void
    {
        $requested = $this->rates()->add($this->rate());

        $found = $this->rates()->find('openai', 'gpt-4o-2024-08-06', 'gpt-4o', self::T1 + 1);
        $this->assertSame($requested, $found['id']);
        $this->assertSame('requested', $found['rate_match']);
    }

    // Mutation that fails it: ORDER BY effective_from DESC with no effective_from <= at filter.
    public function testFindPicksTheVersionEffectiveAtCallTime(): void
    {
        $v1 = $this->rates()->add($this->rate(['effective_from' => self::T1, 'input' => '2.50']));
        $v2 = $this->rates()->add($this->rate(['effective_from' => self::T2, 'input' => '5.00']));

        $this->assertSame($v1, $this->rates()->find('openai', 'gpt-4o', 'gpt-4o', self::T1 + 1)['id']);
        $this->assertSame($v1, $this->rates()->find('openai', 'gpt-4o', 'gpt-4o', self::T1)['id'], 'effective_from is inclusive');
        $this->assertSame($v2, $this->rates()->find('openai', 'gpt-4o', 'gpt-4o', self::T2 + 1)['id']);
        $this->assertNull($this->rates()->find('openai', 'gpt-4o', 'gpt-4o', self::T1 - 1), 'no rate before the first version');
    }

    public function testNoPrefixMatching(): void
    {
        $this->rates()->add($this->rate(['model' => 'gpt-4o']));

        $this->assertNull($this->rates()->find('openai', 'gpt-4o-mini', 'gpt-4o-mini', self::T1 + 1));
        $this->assertNull($this->rates()->find('openai', 'gpt-4', 'gpt-4', self::T1 + 1));
        $this->assertNull($this->rates()->find('openai', 'gpt-4%', 'gpt-4_o', self::T1 + 1), 'LIKE wildcards are literal');
    }

    // Exact on every driver: MariaDB's default utf8mb4 collation is case-insensitive, SQLite's and Postgres's are not.
    public function testFindIsCaseSensitive(): void
    {
        $this->rates()->add($this->rate(['model' => 'gpt-4o']));

        $this->assertNull($this->rates()->find('openai', 'GPT-4o', 'GPT-4o', self::T1 + 1));
        $this->assertNull($this->rates()->find('OpenAI', 'gpt-4o', 'gpt-4o', self::T1 + 1));
        $this->rates()->add($this->rate(['model' => 'GPT-4o', 'input' => '7.00']));
        $this->assertSame('7.00', $this->rates()->find('openai', 'GPT-4o', 'GPT-4o', self::T1 + 1)['input'], 'case variants are distinct versions');
    }

    public function testFindIsScopedToTheVendor(): void
    {
        $this->rates()->add($this->rate(['vendor' => 'openai']));

        $this->assertNull($this->rates()->find('openrouter', 'gpt-4o', 'gpt-4o', self::T1 + 1));
    }

    public function testImportSeedIsIdempotent(): void
    {
        $seed = __DIR__.'/fixtures/rates.seed.json';
        $this->assertSame(2, $this->rates()->importSeed($seed));
        $this->assertSame(0, $this->rates()->importSeed($seed));

        $found = $this->rates()->find('anthropic', 'claude-sonnet-5-5', 'claude-sonnet-5-5', gmmktime(0, 0, 0, 11, 1, 2026));
        $this->assertSame('3.00', $found['input']);
        $this->assertSame(gmmktime(0, 0, 0, 11, 28, 2026), $found['verified_at']);
        $this->assertSame(2, (int) $this->container['db']->getConnection()->query('SELECT COUNT(*) FROM purser_rates')->fetchColumn());
    }

    // A newer version of a seeded rate is added beside the old one, never over it.
    public function testImportSeedKeepsExistingVersions(): void
    {
        $older = $this->rates()->add($this->rate(['effective_from' => gmmktime(0, 0, 0, 1, 1, 2026), 'input' => '5.00']));

        $this->assertSame(2, $this->rates()->importSeed(__DIR__.'/fixtures/rates.seed.json'));
        $this->assertSame($older, $this->rates()->find('openai', 'gpt-4o', 'gpt-4o', gmmktime(0, 0, 0, 6, 1, 2026))['id']);
        $this->assertSame('2.50', $this->rates()->find('openai', 'gpt-4o', 'gpt-4o', gmmktime(0, 0, 0, 11, 2, 2026))['input']);
    }

    // A seed row with a stored row's (vendor, model, effective_from) never changes it.
    // Mutation that fails it: updating the stored row on a key match.
    public function testImportSeedNeverOverwritesAStoredVersion(): void
    {
        $stored = $this->rates()->add($this->rate(['effective_from' => '2026-11-01', 'input' => '5.00']));

        $this->assertSame(0, $this->rates()->importSeed($this->seedFile([$this->rate(['effective_from' => '2026-11-01', 'input' => '2.50'])])));

        $row = $this->rates()->find('openai', 'gpt-4o', 'gpt-4o', gmmktime(0, 0, 0, 11, 2, 2026));
        $this->assertSame($stored, $row['id']);
        $this->assertSame('5.00', $row['input']);
        $this->assertSame(1, $this->rateCount());
    }

    // All or nothing: one bad row and no row is added. Mutation that fails it: validating each row as it is inserted.
    public function testImportSeedWithABadRowAddsNothing(): void
    {
        $seed = $this->seedFile([
            $this->rate(['model' => 'gpt-4o']),
            $this->rate(['model' => 'gpt-5']),
            $this->rate(['model' => 'o3', 'input' => 2.5]),
        ]);

        try {
            $this->rates()->importSeed($seed);
            $this->fail('a seed with a float rate was imported');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(0, $this->rateCount());
    }

    // The same version twice in one seed is added once, not a duplicate-key failure halfway through.
    public function testImportSeedAddsARepeatedSeedRowOnce(): void
    {
        $this->assertSame(1, $this->rates()->importSeed($this->seedFile([$this->rate(), $this->rate(['input' => '9.99'])])));
        $this->assertSame('2.50', $this->rates()->find('openai', 'gpt-4o', 'gpt-4o', self::T1)['input']);
    }

    /** @param list<array<string, mixed>> $rows */
    private function seedFile(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'purser-seed-');
        file_put_contents($path, json_encode($rows, JSON_THROW_ON_ERROR));
        register_shutdown_function(static fn () => @unlink($path));

        return $path;
    }

    public function testShippedSeedFileIsAList(): void
    {
        $rows = json_decode(file_get_contents(__DIR__.'/../Data/rates.seed.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue(array_is_list($rows));
        $this->assertSame(count($rows), $this->rates()->importSeed());
    }
}
