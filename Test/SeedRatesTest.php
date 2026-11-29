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
     * The model each default alias resolved to on VERIFIED, from the vendor's own docs: OpenAI's "default snapshot",
     * and xAI's retirement redirect of grok-3 to grok-4.3. claude-sonnet-5-5 is itself a pinned snapshot, and
     * gemini-2.5-flash is served under that name, so neither is listed. Keys must stay AiConnector defaults.
     */
    private const SNAPSHOTS = [
        'gpt-4o' => 'gpt-4o-2024-08-06',
        'gpt-5' => 'gpt-5-2025-08-07',
        'grok-3' => 'grok-4.3',
    ];

    /**
     * Defaults with no seed row because their price could not be verified on the vendor's own pages on VERIFIED.
     * A row is never guessed; an entry here must have no row, so it is removed when one is verified.
     */
    private const UNVERIFIED = [
        'mistral-large-latest' => "Mistral's pricing and model pages never name this alias or the model it resolves to",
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
            if (isset(self::UNVERIFIED[$model])) {
                $this->assertArrayNotHasKey("$vendor\n$model", $keys, "$model has a row, so drop it from UNVERIFIED");
                continue;
            }
            $this->assertArrayHasKey("$vendor\n$model", $keys, "the $type default $model has a $vendor rate");
            if (isset(self::SNAPSHOTS[$model])) {
                $snapshot = self::SNAPSHOTS[$model];
                $this->assertArrayHasKey("$vendor\n$snapshot", $keys, "$model's snapshot $snapshot has a $vendor rate");
            }
        }
        foreach ([...array_keys(self::SNAPSHOTS), ...array_keys(self::UNVERIFIED)] as $alias) {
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
            $found = $rates->find($row['vendor'], $row['model'], '', PHP_INT_MAX);
            $this->assertNotNull($found, "{$row['vendor']} {$row['model']} is findable after import");
            foreach (self::RATES as $rate) {
                $this->assertSame($row[$rate], $found[$rate], "{$row['vendor']} {$row['model']} $rate round-trips");
            }
        }
    }
}
