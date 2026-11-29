<?php

use Kanboard\Core\Plugin\Loader;
use Kanboard\Plugin\AiConnector\Model\ProviderRegistry;
use Kanboard\Plugin\Purser\Model\RateModel;
use Kanboard\Plugin\Purser\Model\VendorResolver;
use KanboardTests\units\Base;

// The shipped seed: every row checked by hand against the vendor's own pricing page on VERIFIED, and every
// priced AiConnector default (plus the dated snapshot its alias resolves to) has a rate.
class SeedRatesTest extends Base
{
    private const VERIFIED = '2026-11-28';

    /** Where each vendor publishes its prices: a seed row's source_url is on one of these hosts or a subdomain. */
    private const DOMAINS = [
        'anthropic' => ['anthropic.com', 'claude.com'],
        'openai' => ['openai.com'],
        'xai' => ['x.ai'],
        'gemini' => ['ai.google.dev', 'aistudio.google.com'],
        'mistral' => ['mistral.ai'],
    ];

    /**
     * The model each default alias resolves to, from the vendor's own docs: OpenAI's default snapshot, xAI's
     * retirement redirect of grok-3 to grok-4.3, Mistral's model ids for Large 4 (where -latest is the "Latest
     * version, across generations"), and Google's published routing of gemini-2.5-flash from 2026-12-01.
     * claude-sonnet-5-5 is itself a pinned snapshot, so it is not listed. Keys must stay AiConnector defaults.
     */
    private const SNAPSHOTS = [
        'gpt-4o' => 'gpt-4o-2024-08-06',
        'gpt-5' => 'gpt-5-2025-08-07',
        'grok-3' => 'grok-4.3',
        'mistral-large-latest' => 'mistral-large-4-0',
        'gemini-2.5-flash' => 'gemini-3.5-flash-lite',
    ];

    private const RATES = ['input', 'cache_read', 'cache_write', 'output'];
    private const DECIMAL = '/^\d{1,12}(\.\d{1,9})?\z/';

    protected function setUp(): void
    {
        parent::setUp();
        (new Loader($this->container))->loadSchema('Purser');
    }

    /** @return list<array<string, mixed>> */
    private function seed(): array
    {
        $rows = json_decode((string) file_get_contents(RateModel::SEED), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($rows);
        $this->assertTrue(array_is_list($rows), 'the seed is a JSON list');

        return $rows;
    }

    /** @return array<string, true> "vendor\nmodel" => true */
    private function seedKeys(): array
    {
        $keys = [];
        foreach ($this->seed() as $row) {
            $keys[$row['vendor']."\n".$row['model']] = true;
        }

        return $keys;
    }

    public function testEveryRowIsVerifiedOnTheVendorsOwnPage(): void
    {
        $rows = $this->seed();
        $this->assertNotEmpty($rows, 'the seed ships rates');
        foreach ($rows as $i => $row) {
            $label = "seed row $i (".($row['vendor'] ?? '?').' '.($row['model'] ?? '?').')';
            $this->assertContains($row['vendor'] ?? null, VendorResolver::VENDORS, "$label: a frozen vendor id");
            $this->assertArrayHasKey($row['vendor'], self::DOMAINS, "$label: a vendor with a known pricing domain");
            $this->assertIsString($row['model'] ?? null, "$label: model");
            $this->assertNotSame('', $row['model'], "$label: model");
            foreach (self::RATES as $rate) {
                $this->assertIsString($row[$rate] ?? null, "$label: $rate is a decimal string");
                $this->assertMatchesRegularExpression(self::DECIMAL, $row[$rate], "$label: $rate is a decimal string");
            }
            $this->assertArrayHasKey('effective_from', $row, "$label: effective_from");
            $this->assertSame(self::VERIFIED, $row['verified_at'] ?? null, "$label: verified_at is the verification day");

            $url = parse_url((string) ($row['source_url'] ?? ''));
            $this->assertSame('https', $url['scheme'] ?? null, "$label: source_url is https");
            $host = strtolower((string) ($url['host'] ?? ''));
            $onDomain = array_filter(self::DOMAINS[$row['vendor']], static fn ($d) => $host === $d || str_ends_with($host, '.'.$d));
            $this->assertNotEmpty($onDomain, "$label: source_url $host is on the vendor's own domain");

            $long = array_filter([$row['threshold_tokens'] ?? null, $row['input_above'] ?? null, $row['output_above'] ?? null], static fn ($v) => $v !== null);
            $this->assertContains(count($long), [0, 3], "$label: long-context fields are all set or all absent");
            if (($row['cache_read_above'] ?? null) !== null) {
                $this->assertIsString($row['cache_read_above'], "$label: cache_read_above is a decimal string");
                $this->assertMatchesRegularExpression(self::DECIMAL, $row['cache_read_above'], "$label: cache_read_above is a decimal string");
                $this->assertCount(3, $long, "$label: cache_read_above comes with the long-context group");
            }
        }
    }

    public function testEveryPricedDefaultModelAndItsSnapshotHasARate(): void
    {
        if (! class_exists(ProviderRegistry::class)) {
            $this->markTestSkipped('AiConnector is not loadable here, so ProviderRegistry::DEFAULT_MODELS cannot be read');
        }
        $keys = $this->seedKeys();
        $resolver = new VendorResolver();
        $defaults = [];
        foreach (ProviderRegistry::DEFAULT_MODELS as $type => $model) {
            $vendor = $resolver->resolve($type, ProviderRegistry::DEFAULT_BASE_URLS[$type] ?? '');
            if ($vendor === 'ollama-local') {
                continue; // local, value 0, never needs a rate
            }
            $defaults[] = $model;
            $this->assertArrayHasKey("$vendor\n$model", $keys, "the $type default $model has a $vendor rate");
            if (isset(self::SNAPSHOTS[$model])) {
                $snapshot = self::SNAPSHOTS[$model];
                $this->assertArrayHasKey("$vendor\n$snapshot", $keys, "$model's snapshot $snapshot has a $vendor rate");
            }
        }
        foreach (array_keys(self::SNAPSHOTS) as $alias) {
            $this->assertContains($alias, $defaults, "$alias is listed here but is no longer a priced AiConnector default");
        }
    }

    public function testTheSeedImportsOnceOnThisDatabase(): void
    {
        $rates = new RateModel($this->container);
        $rows = $this->seed();
        $this->assertSame(count($rows), $rates->importSeed(), 'every seed row is added');
        $this->assertSame(0, $rates->importSeed(), 'a second import adds nothing');

        foreach ($rows as $row) {
            // Read each version back at its own effective_from, so a later version of the same model does not mask it.
            $from = (new DateTimeImmutable($row['effective_from'], new DateTimeZone('UTC')))->getTimestamp();
            $found = $rates->find($row['vendor'], $row['model'], '', $from);
            $this->assertNotNull($found, "{$row['vendor']} {$row['model']} is findable after import");
            $this->assertSame($from, $found['effective_from'], "{$row['vendor']} {$row['model']} {$row['effective_from']} is its own version");
            foreach (self::RATES as $rate) {
                $this->assertSame($row[$rate], $found[$rate], "{$row['vendor']} {$row['model']} $rate round-trips");
            }
            $this->assertSame($row['cache_read_above'] ?? null, $found['cache_read_above'], "{$row['vendor']} {$row['model']} cache_read_above round-trips");
        }
    }

    /**
     * The long-context cached-input prices as published on VERIFIED: xAI doubles grok-4.3's (which grok-3 is billed at)
     * at or above 200k prompt tokens, and Google doubles Gemini 2.5 Pro's context caching above 200k. No other row
     * has one.
     */
    public function testCacheReadAboveIsSetOnlyWhereTheVendorPublishesIt(): void
    {
        $set = [];
        foreach ($this->seed() as $row) {
            if (($row['cache_read_above'] ?? null) !== null) {
                $set["{$row['vendor']} {$row['model']} {$row['effective_from']}"] = $row['cache_read_above'];
            }
        }
        $this->assertSame([
            'xai grok-3 2026-11-28' => '0.40',
            'xai grok-4.3 2026-11-28' => '0.40',
            'gemini gemini-2.5-pro 2026-11-28' => '0.25',
        ], $set);
    }

    public function testGeminiProTakesTheGemini38FlashRatesItIsRoutedTo(): void
    {
        $rates = new RateModel($this->container);
        $rates->importSeed();
        $at = static fn (string $date) => gmmktime(12, 0, 0, (int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
        $pick = static function (string $date) use ($rates, $at): ?array {
            $rate = $rates->find('gemini', 'gemini-2.5-pro', '', $at($date));
            if ($rate === null) {
                return null;
            }
            $threshold = $rate['threshold_tokens'] === null ? null : (string) $rate['threshold_tokens'];

            return ['input' => $rate['input'], 'cache_read' => $rate['cache_read'], 'output' => $rate['output'], 'threshold_tokens' => $threshold];
        };

        $this->assertSame(['input' => '1.25', 'cache_read' => '0.125', 'output' => '10.00', 'threshold_tokens' => '200000'], $pick('2026-11-29'), 'before the routing: 2.5 Pro rates');
        $this->assertSame(['input' => '0.75', 'cache_read' => '0.075', 'output' => '3.75', 'threshold_tokens' => null], $pick('2026-12-02'), 'December: 3.8 Flash introductory rates');
        $this->assertSame(['input' => '1.50', 'cache_read' => '0.15', 'output' => '7.50', 'threshold_tokens' => null], $pick('2027-01-02'), 'from 2027: 3.8 Flash rates');
    }
}
