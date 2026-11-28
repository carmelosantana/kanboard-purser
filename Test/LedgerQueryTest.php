<?php

use Kanboard\Core\Plugin\Loader;
use Kanboard\Plugin\Purser\Model\LedgerQuery;
use KanboardTests\units\Base;

// The panel's aggregates over purser_calls. Unpriced calls are counted, never valued at $0; buckets use the app timezone.
class LedgerQueryTest extends Base
{
    /** 2026-11-10 12:00:00 UTC. */
    private const T = 1_794_225_600;

    protected function setUp(): void
    {
        parent::setUp();
        (new Loader($this->container))->loadSchema('Purser');
    }

    private function ny(string $time): int
    {
        return (new DateTimeImmutable($time, new DateTimeZone('America/New_York')))->getTimestamp();
    }

    private function ledger(): LedgerQuery
    {
        return new LedgerQuery($this->container);
    }

    private function appTimezone(string $tz): void
    {
        $this->container['configModel']->save(['application_timezone' => $tz]);
        $this->container['memoryCache']->flush();
    }

    /** Inserts one call row; the defaults are a priced Anthropic call. @param array<string, mixed> $row */
    private function call(array $row = [], array $context = []): int
    {
        $id = $this->container['db']->table('purser_calls')->persist($row + [
            'created_at' => self::T, 'vendor' => 'anthropic', 'provider' => 'anthropic', 'requested_model' => 'claude-sonnet-5-5',
            'model' => 'claude-sonnet-5-5', 'operation' => 'structured', 'plugin' => 'TimeReport', 'feature' => 'timereport.summary',
            'outcome' => 'ok', 'usage_complete' => 1, 'input' => 1000, 'output' => 100, 'value_micro_usd' => 4500, 'priced' => 'priced',
        ]);
        $this->assertNotFalse($id);
        foreach ($context as $category => $tokens) {
            $this->container['db']->table('purser_context')->insert(['call_id' => $id, 'category' => $category, 'est_tokens' => $tokens]);
        }

        return (int) $id;
    }

    private function unpriced(array $row = []): int
    {
        return $this->call($row + ['vendor' => 'openrouter', 'provider' => 'openai', 'model' => 'mystery', 'value_micro_usd' => null, 'priced' => 'unpriced']);
    }

    private function local(array $row = []): int
    {
        return $this->call($row + ['vendor' => 'ollama-local', 'provider' => 'ollama', 'model' => 'llama3.2', 'value_micro_usd' => 0, 'priced' => 'local']);
    }

    public function testTotalsOfAnEmptyLedgerAreZeroIntegers(): void
    {
        $this->assertSame(['value_micro_usd' => 0, 'calls' => 0, 'tokens' => 0, 'unpriced' => 0, 'local' => 0], $this->ledger()->totals([]));
    }

    public function testUnpricedRowsAreCountedButAddNothingToValue(): void
    {
        $this->call(['value_micro_usd' => 4500]);
        $this->call(['value_micro_usd' => 500, 'input' => 10, 'output' => null]);
        $this->unpriced(['input' => 2000, 'output' => 300]);
        $this->unpriced(['input' => null, 'output' => null, 'usage_complete' => 0, 'outcome' => 'failed']);
        $this->local(['input' => 50, 'output' => 5]);

        $this->assertSame(
            ['value_micro_usd' => 5000, 'calls' => 5, 'tokens' => 1000 + 100 + 10 + 2000 + 300 + 50 + 5, 'unpriced' => 2, 'local' => 1],
            $this->ledger()->totals([]),
        );
    }

    // A local call is valued at $0 on purpose; the count lets the panel say "local" rather than show a bare $0.
    public function testLocalCallsAreCountedInEveryAggregate(): void
    {
        $this->call();
        $this->local(['plugin' => 'AgentChat', 'feature' => 'agentchat.reply']);
        $this->local(['plugin' => 'AgentChat', 'feature' => 'agentchat.reply']);
        $this->unpriced(['plugin' => 'AgentChat', 'feature' => 'agentchat.reply']);

        $this->assertSame(2, $this->ledger()->totals([])['local']);
        $vendors = array_column($this->ledger()->by('vendor', []), 'local', 'key');
        ksort($vendors);
        $this->assertSame(['anthropic' => 0, 'ollama-local' => 2, 'openrouter' => 0], $vendors);
        $plugins = array_column($this->ledger()->by('plugin', []), null, 'key');
        $this->assertSame([2, 1, 3], [$plugins['AgentChat']['local'], $plugins['AgentChat']['unpriced'], $plugins['AgentChat']['calls']]);
        $this->assertSame(0, $plugins['TimeReport']['local']);
    }

    // SUM over BIGINT is DECIMAL on MariaDB and NUMERIC on Postgres; per-row input + output would overflow INT on Postgres.
    public function testSumsBeyond32BitsComeBackAsExactIntegers(): void
    {
        $this->call(['value_micro_usd' => 3_000_000_000, 'input' => 2_000_000_000, 'output' => 2_000_000_000]);
        $this->call(['value_micro_usd' => 3_000_000_001, 'input' => 2_000_000_000, 'output' => 2_000_000_000]);

        $this->assertSame(
            ['value_micro_usd' => 6_000_000_001, 'calls' => 2, 'tokens' => 8_000_000_000, 'unpriced' => 0, 'local' => 0],
            $this->ledger()->totals([]),
        );
    }

    public function testFiltersNarrowEveryAggregate(): void
    {
        $this->call(['created_at' => self::T - 1, 'value_micro_usd' => 1]);
        $this->call(['created_at' => self::T, 'value_micro_usd' => 10]);
        $this->call(['created_at' => self::T + 99, 'value_micro_usd' => 100, 'vendor' => 'openai', 'plugin' => 'Kensho', 'feature' => 'kensho.reflect']);
        $this->call(['created_at' => self::T + 100, 'value_micro_usd' => 1000]);

        $ledger = $this->ledger();
        $this->assertSame(110, $ledger->totals(['from' => self::T, 'to' => self::T + 100])['value_micro_usd'], 'from inclusive, to exclusive');
        $this->assertSame(100, $ledger->totals(['vendor' => 'openai'])['value_micro_usd']);
        $this->assertSame(1011, $ledger->totals(['plugin' => 'TimeReport'])['value_micro_usd']);
        $this->assertSame(100, $ledger->totals(['feature' => 'kensho.reflect'])['value_micro_usd']);
        $this->assertSame(0, $ledger->totals(['vendor' => 'OpenAI'])['calls'], 'vendor compares exactly');
        $this->assertSame(['openai'], array_column($ledger->by('vendor', ['plugin' => 'Kensho']), 'key'));
    }

    public function testUnknownOrMistypedFiltersAreRefused(): void
    {
        foreach ([['since' => 1], ['from' => '2026-11-01'], ['vendor' => 5], ['to' => -1]] as $filter) {
            try {
                $this->ledger()->totals($filter);
                $this->fail('accepted '.json_encode($filter));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // A call at 03:30 UTC is 22:30 or 23:30 the evening before in New York.
    public function testDailyBucketsUseTheAppTimezone(): void
    {
        $this->appTimezone('America/New_York');
        $now = $this->ny('2026-11-20 12:00');
        $utcDay = new DateTimeImmutable('2026-11-17 00:00', new DateTimeZone('UTC'));
        $at = $utcDay->setTime(3, 30)->getTimestamp();
        $this->call(['created_at' => $at, 'value_micro_usd' => 700]);
        $this->call(['created_at' => $at + 60, 'value_micro_usd' => 11, 'vendor' => 'openai']);
        $this->call(['created_at' => $at + 120, 'value_micro_usd' => 5]);
        $this->unpriced(['created_at' => $at]);
        $this->local(['created_at' => $at]);

        $daily = $this->ledger()->daily([], 7, $now);

        $this->assertCount(7, $daily, 'one key per day in the window');
        $this->assertSame(['anthropic' => 705, 'openai' => 11], $daily['2026-11-16']);
        $this->assertSame([], $daily['2026-11-17']);
        $this->assertSame('2026-11-14', array_key_first($daily));
        $this->assertSame('2026-11-20', array_key_last($daily), 'the window ends on the local day of $now');
        $this->assertSame(array_keys($daily), array_values(array_unique(array_keys($daily))));
    }

    // 2026-11-01 is the US fall-back day: that local day is 25 hours long.
    public function testDailyBucketsFollowDaylightSaving(): void
    {
        $this->appTimezone('America/New_York');
        $nov1 = (new DateTimeImmutable('2026-11-01 00:00', new DateTimeZone('America/New_York')));
        $this->call(['created_at' => $nov1->getTimestamp(), 'value_micro_usd' => 1]);
        $this->call(['created_at' => $nov1->modify('+1 day')->getTimestamp() - 1, 'value_micro_usd' => 2]);
        $this->call(['created_at' => $nov1->modify('+1 day')->getTimestamp(), 'value_micro_usd' => 4]);

        $daily = $this->ledger()->daily(['to' => $nov1->modify('+2 days')->getTimestamp()], 3);

        $this->assertSame(['2026-10-31' => [], '2026-11-01' => ['anthropic' => 3], '2026-11-02' => ['anthropic' => 4]], $daily);
    }

    // Chile springs forward at midnight: 2026-09-06 00:00 does not exist in Santiago, that day starts at 01:00.
    // The next day must still start at 00:00, not inherit the 01:00.
    public function testDailyBoundariesAreLocalMidnightsWhenMidnightIsSkipped(): void
    {
        $this->appTimezone('America/Santiago');
        $tz = new DateTimeZone('America/Santiago');
        $this->call(['created_at' => (new DateTimeImmutable('2026-09-06 01:30', $tz))->getTimestamp(), 'value_micro_usd' => 1]);
        $this->call(['created_at' => (new DateTimeImmutable('2026-09-07 00:30', $tz))->getTimestamp(), 'value_micro_usd' => 2]);

        $daily = $this->ledger()->daily([], 2, (new DateTimeImmutable('2026-09-07 12:00', $tz))->getTimestamp());

        $this->assertSame(['2026-09-06' => ['anthropic' => 1], '2026-09-07' => ['anthropic' => 2]], $daily);
    }

    public function testByFeatureSplitsOnePluginsSpend(): void
    {
        $this->call(['feature' => 'timereport.summary', 'value_micro_usd' => 300, 'input' => 10, 'output' => 1]);
        $this->call(['feature' => 'timereport.summary', 'value_micro_usd' => 200, 'input' => 10, 'output' => 1]);
        $this->call(['feature' => 'timereport.row_summary', 'value_micro_usd' => 40, 'input' => 5, 'output' => 1]);
        $this->unpriced(['feature' => 'timereport.row_summary', 'plugin' => 'TimeReport']);
        $this->call(['feature' => null, 'plugin' => 'unattributed', 'value_micro_usd' => 1]);

        $rows = $this->ledger()->by('feature', []);

        $this->assertSame([
            ['key' => 'timereport.summary', 'label' => 'timereport.summary', 'plugin' => 'TimeReport', 'value_micro_usd' => 500, 'calls' => 2, 'tokens' => 22, 'unpriced' => 0, 'local' => 0],
            ['key' => 'timereport.row_summary', 'label' => 'timereport.row_summary', 'plugin' => 'TimeReport', 'value_micro_usd' => 40, 'calls' => 2, 'tokens' => 1106, 'unpriced' => 1, 'local' => 0],
            ['key' => null, 'label' => null, 'plugin' => 'unattributed', 'value_micro_usd' => 1, 'calls' => 1, 'tokens' => 1100, 'unpriced' => 0, 'local' => 0],
        ], $rows);
        $this->assertSame([['TimeReport', 540], ['unattributed', 1]], array_map(
            static fn ($r) => [$r['key'], $r['value_micro_usd']],
            $this->ledger()->by('plugin', []),
        ));
    }

    // Model rows keep the vendor: the same model name at two vendors is two rows. A failed call with no returned
    // model is grouped under the model it asked for.
    public function testByModelGroupsPerVendorAndFallsBackToTheRequestedModel(): void
    {
        $this->call(['model' => 'gpt-4o-2024-08-06', 'requested_model' => 'gpt-4o', 'vendor' => 'openai', 'value_micro_usd' => 5]);
        $this->call(['model' => null, 'requested_model' => 'gpt-4o-2024-08-06', 'vendor' => 'openai', 'value_micro_usd' => 1]);
        $this->call(['model' => 'gpt-4o-2024-08-06', 'vendor' => 'openrouter', 'value_micro_usd' => 2]);

        $this->assertSame(
            [['openai', 'gpt-4o-2024-08-06', 6, 2], ['openrouter', 'gpt-4o-2024-08-06', 2, 1]],
            array_map(static fn ($r) => [$r['vendor'], $r['key'], $r['value_micro_usd'], $r['calls']], $this->ledger()->by('model', [])),
        );
    }

    public function testByProjectLabelsDeletedProjects(): void
    {
        $live = (int) $this->container['projectModel']->create(['name' => 'Website']);
        $gone = (int) $this->container['projectModel']->create(['name' => 'Old']);
        $this->call(['project_id' => $live, 'value_micro_usd' => 30]);
        $this->call(['project_id' => $gone, 'value_micro_usd' => 20]);
        $this->call(['project_id' => null, 'value_micro_usd' => 10]);
        $this->assertTrue($this->container['projectModel']->remove($gone));

        $this->assertSame([
            ['key' => $live, 'label' => 'Website', 'deleted' => false, 'value_micro_usd' => 30, 'calls' => 1, 'tokens' => 1100, 'unpriced' => 0, 'local' => 0],
            ['key' => $gone, 'label' => '#'.$gone, 'deleted' => true, 'value_micro_usd' => 20, 'calls' => 1, 'tokens' => 1100, 'unpriced' => 0, 'local' => 0],
            ['key' => null, 'label' => null, 'deleted' => false, 'value_micro_usd' => 10, 'calls' => 1, 'tokens' => 1100, 'unpriced' => 0, 'local' => 0],
        ], $this->ledger()->by('project', []));
    }

    public function testByUserLabelsWithTheNameOrUsername(): void
    {
        $named = (int) $this->container['userModel']->create(['username' => 'ada', 'name' => 'Ada Lovelace']);
        $bare = (int) $this->container['userModel']->create(['username' => 'bob']);
        $this->call(['user_id' => $named, 'value_micro_usd' => 9]);
        $this->call(['user_id' => $bare, 'value_micro_usd' => 8]);
        $this->call(['user_id' => null, 'value_micro_usd' => 7]);

        $this->assertSame(
            [[$named, 'Ada Lovelace'], [$bare, 'bob'], [null, null]],
            array_map(static fn ($r) => [$r['key'], $r['label']], $this->ledger()->by('user', [])),
        );
    }

    // Ties are broken by key so the order is the same on every database (NULLs sort differently across them).
    public function testByOrdersByValueThenCallsThenKey(): void
    {
        $this->unpriced(['vendor' => 'mistral']);
        $this->call(['vendor' => 'xai', 'value_micro_usd' => 5]);
        $this->call(['vendor' => 'gemini', 'value_micro_usd' => 5]);
        $this->call(['vendor' => 'openai', 'value_micro_usd' => 5]);
        $this->call(['vendor' => 'openai', 'value_micro_usd' => 0]);

        $this->assertSame(['openai', 'gemini', 'xai', 'mistral'], array_column($this->ledger()->by('vendor', []), 'key'));
    }

    // Same groups on every driver: MariaDB's default utf8mb4 collation would merge case variants.
    public function testPluginAndFeatureGroupAndFilterExactly(): void
    {
        $this->call(['plugin' => 'TimeReport', 'feature' => 'timereport.summary', 'value_micro_usd' => 1]);
        $this->call(['plugin' => 'timereport', 'feature' => 'TimeReport.Summary', 'value_micro_usd' => 2]);

        $this->assertSame(['timereport', 'TimeReport'], array_column($this->ledger()->by('plugin', []), 'key'));
        $this->assertSame(['TimeReport.Summary', 'timereport.summary'], array_column($this->ledger()->by('feature', []), 'key'));
        $this->assertSame(1, $this->ledger()->totals(['plugin' => 'TimeReport'])['value_micro_usd']);
        $this->assertSame(2, $this->ledger()->totals(['feature' => 'TimeReport.Summary'])['value_micro_usd']);
    }

    // Ties on value and calls break on the key, whatever order the database grouped them in.
    public function testTiesBreakOnTheKeyBeforeVendorOrPlugin(): void
    {
        $this->call(['vendor' => 'a', 'model' => 'zz', 'value_micro_usd' => 5]);
        $this->call(['vendor' => 'b', 'model' => 'aa', 'value_micro_usd' => 5]);
        $this->call(['plugin' => 'A', 'feature' => 'z.x', 'value_micro_usd' => 20]);
        $this->call(['plugin' => 'B', 'feature' => 'a.x', 'value_micro_usd' => 20]);

        $this->assertSame(['aa', 'zz'], array_slice(array_column($this->ledger()->by('model', []), 'key'), 1));
        $this->assertSame(['a.x', 'z.x'], array_slice(array_column($this->ledger()->by('feature', []), 'key'), 0, 2));
    }

    // Keys are strings: "10" sorts before "9", as strcmp has it, not numerically.
    public function testStringKeysSortAsStrings(): void
    {
        $this->call(['model' => '9', 'value_micro_usd' => 5]);
        $this->call(['model' => '10', 'value_micro_usd' => 5]);

        $this->assertSame(['10', '9'], array_column($this->ledger()->by('model', []), 'key'));
    }

    public function testByRefusesAnUnknownDimension(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->ledger()->by('vendor; DROP TABLE purser_calls', []);
    }

    public function testContextSumsCategoriesForTheFilteredCalls(): void
    {
        $this->call([], ['instructions' => 500, 'history' => 2000]);
        $this->call([], ['instructions' => 500, 'message' => 40]);
        $this->call(['vendor' => 'openai'], ['instructions' => 99999]);
        $this->call();

        $this->assertSame(['history' => 2000, 'instructions' => 1000, 'message' => 40], $this->ledger()->context(['vendor' => 'anthropic']));
        $this->assertSame([], $this->ledger()->context(['vendor' => 'gemini']));
    }
}
