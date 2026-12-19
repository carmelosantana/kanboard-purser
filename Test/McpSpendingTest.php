<?php

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Plugin\Loader;
use Kanboard\Plugin\Purser\Model\LedgerQuery;
use Kanboard\Plugin\Purser\Model\McpSpending;
use Kanboard\Plugin\Purser\Plugin;
use KanboardTests\units\Base;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The MCP handlers: app admins only, the panel's own numbers, and an unpriced call never shown as $0.
 * Now is 2026-11-20 12:00 in New York, the app timezone.
 */
class McpSpendingTest extends Base
{
    private Plugin $plugin;

    protected function setUp(): void
    {
        parent::setUp();
        (new Loader($this->container))->loadSchema('Purser');
        $this->plugin = new Plugin($this->container);
        $this->plugin->initialize();
        $this->container['configModel']->save(['application_url' => 'https://board.example.com/']);
        $this->appTimezone('America/New_York');
        $this->signIn('app-admin');
    }

    private function appTimezone(string $tz): void
    {
        $this->container['configModel']->save(['application_timezone' => $tz]);
        $this->container['memoryCache']->flush();
    }

    private function signIn(?string $role): void
    {
        $_SESSION = $role === null ? [] : ['user' => ['id' => 1, 'username' => 'admin', 'role' => $role]];
    }

    private function at(string $time, string $tz = 'America/New_York'): int
    {
        return (new DateTimeImmutable($time, new DateTimeZone($tz)))->getTimestamp();
    }

    private function mcp(string $now = '2026-11-20 12:00', string $tz = 'America/New_York'): McpSpending
    {
        return new McpSpending($this->container, fn (): int => $this->at($now, $tz));
    }

    private function ledger(): LedgerQuery
    {
        return $this->container['purserLedgerQuery'];
    }

    /** One priced Anthropic call, by default. @param array<string, mixed> $row */
    private function call(array $row = []): void
    {
        $this->assertNotFalse($this->container['db']->table('purser_calls')->persist($row + [
            'created_at' => $this->at('2026-11-10 12:00'), 'vendor' => 'anthropic', 'provider' => 'anthropic', 'requested_model' => 'claude-sonnet-5-5',
            'model' => 'claude-sonnet-5-5', 'operation' => 'structured', 'plugin' => 'TimeReport', 'feature' => 'timereport.summary',
            'outcome' => 'ok', 'usage_complete' => 1, 'input' => 1000, 'output' => 100, 'value_micro_usd' => 4500, 'priced' => 'priced',
        ]));
    }

    private function unpriced(array $row = []): void
    {
        $this->call($row + ['vendor' => 'openrouter', 'provider' => 'openai', 'model' => 'mystery', 'value_micro_usd' => null, 'priced' => 'unpriced']);
    }

    private function local(array $row = []): void
    {
        $this->call($row + ['vendor' => 'ollama-local', 'provider' => 'ollama', 'model' => 'llama3.2', 'value_micro_usd' => 0, 'priced' => 'local']);
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
        $this->fail('expected a refusal');
    }

    private function tables(): array
    {
        $out = [];
        foreach (['purser_calls', 'purser_budgets', 'purser_rates', 'settings'] as $table) {
            $out[$table] = $this->container['db']->table($table)->findAll();
        }

        return $out;
    }

    // ── who may call ─────────────────────────────────────────────────────────

    public static function actions(): array
    {
        return [
            'summary' => ['spendingSummary', []],
            'breakdown' => ['spendingBreakdown', ['by' => 'user']],
            'daily' => ['dailySpending', []],
            'set' => ['setBudget', ['scope' => 'all', 'monthly_limit_usd' => '25']],
        ];
    }

    /**
     * Catches: the admin check missing from any one handler, or replaced by "signed in".
     *
     * @dataProvider actions
     */
    #[DataProvider('actions')]
    public function testEveryoneBelowAppAdminIsRefusedAndNothingChanges(string $handler, array $args): void
    {
        $before = $this->tables();
        foreach (['app-manager', 'app-user', null] as $role) {
            $this->signIn($role);
            try {
                $this->mcp()->$handler($args);
                $this->fail("$handler ran for ".($role ?? 'nobody'));
            } catch (AccessDeniedException) {
            }
        }
        $this->assertSame($before, $this->tables());
        $this->signIn('app-admin');
        $this->assertNotEmpty($this->mcp()->$handler($args));
    }

    // ── breakdown ────────────────────────────────────────────────────────────

    /** Catches: any figure, filter or order that differs from the panel's own query. */
    public function testEveryBreakdownMatchesTheLedger(): void
    {
        $user = (int) $this->container['userModel']->create(['username' => 'ada', 'name' => 'Ada Lovelace']);
        $project = (int) $this->container['projectModel']->create(['name' => 'Website']);
        $this->call(['user_id' => $user, 'project_id' => $project]);
        $this->call(['value_micro_usd' => 7, 'plugin' => 'Kensho', 'feature' => null]);
        $this->call(['created_at' => $this->at('2026-10-31 23:59:59'), 'value_micro_usd' => 1_000_000]);
        $this->unpriced(['user_id' => $user]);
        $this->local();

        $filter = ['from' => $this->at('2026-11-01'), 'to' => $this->at('2026-11-21')];
        foreach (LedgerQuery::DIMENSIONS as $by) {
            foreach ([[], ['vendor' => 'anthropic'], ['plugin' => 'TimeReport', 'feature' => 'timereport.summary']] as $text) {
                $out = $this->mcp()->spendingBreakdown(['by' => $by] + $text);
                $rows = $this->ledger()->by($by, $filter + $text);
                $this->assertSame(
                    array_map(static fn (array $r): array => [$r['key'], $r['label'], $r['vendor'] ?? $r['plugin'] ?? null, $r['calls'], $r['tokens'], $r['unpriced'], $r['local']], $rows),
                    array_map(static fn (array $r): array => [$r['key'], $r['label'], $r['vendor'] ?? $r['plugin'] ?? null, $r['calls'], $r['tokens'], $r['unpriced_calls'], $r['local_calls']], $out['rows']),
                    $by,
                );
                $total = $this->ledger()->totals($filter + $text);
                $this->assertSame([$total['calls'], $total['tokens'], $total['unpriced'], $total['local']], [$out['total']['calls'], $out['total']['tokens'], $out['total']['unpriced_calls'], $out['total']['local_calls']]);
            }
        }
        $out = $this->mcp()->spendingBreakdown(['by' => 'vendor']);
        $this->assertSame(['2026-11-01', '2026-11-20', 'America/New_York', 'vendor', null], [$out['from'], $out['to'], $out['timezone'], $out['by'], $out['next_offset']]);
        $this->assertSame('0.004507', $out['total']['value_usd'], 'October is outside the month to date');
    }

    /** Catches: an unpriced row shown as $0, a partly priced row shown as unknown, or money through a float. */
    public function testMoneyIsExactAndUnpricedIsNull(): void
    {
        $this->unpriced();
        $this->call(['vendor' => 'openai', 'value_micro_usd' => 1]);
        $this->unpriced(['vendor' => 'openai']);
        $this->local();
        $this->call(['value_micro_usd' => 9_007_199_254_740_993]);

        $rows = array_column($this->mcp()->spendingBreakdown(['by' => 'vendor'])['rows'], null, 'key');
        $this->assertSame([null, 1], [$rows['openrouter']['value_usd'], $rows['openrouter']['unpriced_calls']]);
        $this->assertSame(['0.000001', 1], [$rows['openai']['value_usd'], $rows['openai']['unpriced_calls']]);
        $this->assertSame(['0.000000', 1], [$rows['ollama-local']['value_usd'], $rows['ollama-local']['local_calls']]);
        $this->assertSame('9007199254.740993', $rows['anthropic']['value_usd']);
        $this->assertNull($this->mcp()->spendingBreakdown(['by' => 'model', 'vendor' => 'openrouter'])['total']['value_usd']);
    }

    /** Catches: an unknown key refused or ignored; it must give zero, which is $0 because there are no calls. */
    public function testAnUnknownFilterValueGivesZero(): void
    {
        $this->call();
        foreach (['vendor' => 'nobody', 'plugin' => 'Nothing', 'feature' => 'no.thing'] as $key => $value) {
            $out = $this->mcp()->spendingBreakdown(['by' => 'model', $key => $value]);
            $this->assertSame([[], 0, '0.000000'], [$out['rows'], $out['total']['calls'], $out['total']['value_usd']]);
        }
    }

    /** Catches: a deleted project or user dropping out of the total. */
    public function testDeletedProjectsAndUsersKeepTheirSpend(): void
    {
        $user = (int) $this->container['userModel']->create(['username' => 'gone']);
        $project = (int) $this->container['projectModel']->create(['name' => 'Old']);
        $this->call(['user_id' => $user, 'project_id' => $project]);
        $this->assertTrue($this->container['projectModel']->remove($project));
        $this->assertTrue($this->container['userModel']->remove($user));

        $row = $this->mcp()->spendingBreakdown(['by' => 'project'])['rows'][0];
        $this->assertSame([$project, '#'.$project, true, '0.004500'], [$row['key'], $row['label'], $row['deleted'], $row['value_usd']]);
        $row = $this->mcp()->spendingBreakdown(['by' => 'user'])['rows'][0];
        $this->assertSame([null, null, '0.004500'], [$row['key'], $row['label'], $row['value_usd']]);
    }

    /** Catches: totals that cover one page, an off-by-one next_offset, or a missing bound. */
    public function testPagingKeepsTheTotals(): void
    {
        for ($i = 0; $i < 201; $i++) {
            $this->call(['model' => sprintf('m%03d', $i), 'value_micro_usd' => 1]);
        }
        $first = $this->mcp()->spendingBreakdown(['by' => 'model', 'limit' => 200]);
        $this->assertSame([200, 200, 201], [count($first['rows']), $first['next_offset'], $first['total']['calls']]);
        $last = $this->mcp()->spendingBreakdown(['by' => 'model', 'limit' => 200, 'offset' => 200]);
        $this->assertSame([['m200'], null, 201], [array_column($last['rows'], 'key'), $last['next_offset'], $last['total']['calls']]);
        $this->assertNull($this->mcp()->spendingBreakdown(['by' => 'model', 'limit' => 100, 'offset' => 101])['next_offset'], 'a full last page');
        $this->assertSame([50, 50], [count($this->mcp()->spendingBreakdown(['by' => 'model'])['rows']), $this->mcp()->spendingBreakdown(['by' => 'model'])['next_offset']]);
        $past = $this->mcp()->spendingBreakdown(['by' => 'model', 'offset' => 500]);
        $this->assertSame([[], null], [$past['rows'], $past['next_offset']]);

        foreach ([['limit' => 0], ['limit' => 201], ['offset' => -1], ['by' => 'vendor; DROP TABLE purser_calls']] as $args) {
            $this->refusal(fn () => $this->mcp()->spendingBreakdown($args + ['by' => 'model']));
        }
    }

    // ── dates ────────────────────────────────────────────────────────────────

    /** Catches: a bad date dropped or a backwards range swapped, as the panel does, so the answer covers other days. */
    public function testBadDatesAndRangesAreRefused(): void
    {
        foreach ([
            ['from' => '2026-02-31'], ['from' => 'tomorrow'], ['to' => '2026-1-1'], ['from' => ''],
            ['from' => '2026-11-10', 'to' => '2026-11-09'], ['from' => '2026-11-21'],
            ['from' => '2025-11-20', 'to' => '2026-11-21'],
        ] as $args) {
            $this->refusal(fn () => $this->mcp()->spendingBreakdown(['by' => 'model'] + $args));
            $this->refusal(fn () => $this->mcp()->dailySpending($args));
        }
        $year = ['from' => '2025-11-21', 'to' => '2026-11-21'];
        $this->assertSame('2025-11-21', $this->mcp()->spendingBreakdown(['by' => 'model'] + $year)['from'], '366 days');
        $this->assertStringContainsString('92', $this->refusal(fn () => $this->mcp()->dailySpending(['from' => '2026-08-21', 'to' => '2026-11-21'])), '93 days');
        $this->assertSame('2026-08-22', $this->mcp()->dailySpending(['from' => '2026-08-22', 'to' => '2026-11-21'])['from'], '92 days');
    }

    /** Catches: UTC days, or an exclusive last day. */
    public function testDaysAreWholeLocalDays(): void
    {
        $this->call(['created_at' => $this->at('2026-11-17 02:30', 'UTC'), 'value_micro_usd' => 5]);
        $this->call(['created_at' => $this->at('2026-11-16 00:00'), 'value_micro_usd' => 1]);
        $this->call(['created_at' => $this->at('2026-11-17 00:00'), 'value_micro_usd' => 100]);
        $day = ['from' => '2026-11-16', 'to' => '2026-11-16'];
        $this->assertSame('0.000006', $this->mcp()->spendingBreakdown(['by' => 'model'] + $day)['total']['value_usd']);
        $this->assertSame([['date' => '2026-11-16', 'vendor' => 'anthropic', 'value_usd' => '0.000006']], $this->mcp()->dailySpending($day)['rows']);
    }

    /** Catches: a day span counted in hours, which loses a day when a clock change shortens or skips one. */
    public function testClockChangesKeepEveryDayWhole(): void
    {
        // The US fall-back day has 25 hours.
        $this->call(['created_at' => $this->at('2026-11-01 00:00'), 'value_micro_usd' => 1]);
        $this->call(['created_at' => $this->at('2026-11-02 00:00') - 1, 'value_micro_usd' => 2]);
        $this->assertSame('0.000003', $this->mcp()->dailySpending(['from' => '2026-11-01', 'to' => '2026-11-01'])['rows'][0]['value_usd']);

        // In Santiago 2026-09-06 starts at 01:00.
        $this->appTimezone('America/Santiago');
        $this->call(['created_at' => $this->at('2026-09-06 01:30', 'America/Santiago'), 'value_micro_usd' => 4]);
        $this->call(['created_at' => $this->at('2026-09-07 00:30', 'America/Santiago'), 'value_micro_usd' => 8]);
        $out = $this->mcp()->dailySpending(['from' => '2026-09-06', 'to' => '2026-09-07']);
        $this->assertSame([['2026-09-06', '0.000004'], ['2026-09-07', '0.000008']], array_map(static fn ($r) => [$r['date'], $r['value_usd']], $out['rows']));
        $this->assertSame('0.000012', $out['total']['value_usd']);
    }

    // ── daily ────────────────────────────────────────────────────────────────

    /** Catches: unpriced or local calls shown as a $0 day, empty days listed, or days that do not add up to the total. */
    public function testDailyListsPricedSpendAndAddsUpToTheTotal(): void
    {
        $this->call(['created_at' => $this->at('2026-11-03 09:00'), 'value_micro_usd' => 700_000]);
        $this->call(['created_at' => $this->at('2026-11-03 10:00'), 'value_micro_usd' => 50_000, 'vendor' => 'openai']);
        $this->call(['created_at' => $this->at('2026-11-20 10:00'), 'value_micro_usd' => 3]);
        $this->unpriced(['created_at' => $this->at('2026-11-05 10:00')]);
        $this->local(['created_at' => $this->at('2026-11-06 10:00')]);

        $out = $this->mcp()->dailySpending([]);
        $this->assertSame([
            ['date' => '2026-11-03', 'vendor' => 'anthropic', 'value_usd' => '0.700000'],
            ['date' => '2026-11-03', 'vendor' => 'openai', 'value_usd' => '0.050000'],
            ['date' => '2026-11-20', 'vendor' => 'anthropic', 'value_usd' => '0.000003'],
        ], $out['rows']);
        $this->assertSame(['0.750003', 5, 1, 1], [$out['total']['value_usd'], $out['total']['calls'], $out['total']['unpriced_calls'], $out['total']['local_calls']]);
        $this->assertSame(['2026-11-01', '2026-11-20', false], [$out['from'], $out['to'], $out['truncated']]);
        $this->assertSame(['openai'], array_column($this->mcp()->dailySpending(['vendor' => 'openai'])['rows'], 'vendor'));
    }

    // ── summary ──────────────────────────────────────────────────────────────

    /** Catches: a summary that differs from the panel's cards, or last month's calls leaking in. */
    public function testSummaryMatchesThePanelsCards(): void
    {
        $this->call(['created_at' => $this->at('2026-10-31 23:59:59'), 'value_micro_usd' => 999]);
        $this->call(['created_at' => $this->at('2026-11-01 00:00'), 'value_micro_usd' => 4_000_000]);
        $this->unpriced();
        $this->local();
        $this->mcp()->setBudget(['scope' => 'all', 'monthly_limit_usd' => '10']);
        $now = $this->at('2026-11-20 12:00');
        $card = $this->ledger()->totals(['from' => $this->at('2026-11-01'), 'to' => $now + 1]);
        $status = $this->container['purserBudgetModel']->status($now)[0];

        $out = $this->mcp()->spendingSummary([]);

        $this->assertSame(['2026-11-01', '2026-11-20', 'America/New_York'], [$out['from'], $out['to'], $out['timezone']]);
        $this->assertSame(['value_usd' => '4.000000', 'calls' => $card['calls'], 'tokens' => $card['tokens'], 'unpriced_calls' => 1, 'local_calls' => 1], $out['total']);
        $this->assertSame([4_000_000, 6_000_000], [$status['spent'], $status['remaining']]);
        $this->assertSame([[
            'scope' => 'all', 'limit_usd' => '10.000000', 'spent_usd' => '4.000000', 'remaining_usd' => '6.000000', 'unpriced_calls' => 1,
            'first_warning_percent' => 80, 'second_warning_percent' => 95, 'level' => 'ok',
        ]], $out['budgets']);
        $this->assertSame(1, $out['budgets_total']);
        $this->assertIsBool($out['recording']);
        $this->assertStringStartsWith('https://board.example.com/', $out['rates_url']);
        $this->assertStringContainsString('PurserRateController', $out['rates_url']);
        $this->assertStringNotContainsString('&amp;', $out['rates_url']);
    }

    /** Catches: the stored names warn80 and warn95 leaking out, and over-limit hidden behind the second warning. */
    public function testBudgetLevelsFollowTheBudgetsOwnPercentages(): void
    {
        $this->mcp()->setBudget(['scope' => 'all', 'monthly_limit_usd' => '1', 'first_warning_percent' => 50, 'second_warning_percent' => 60]);
        foreach ([[499_999, 'ok'], [1, 'first_warning'], [100_000, 'second_warning'], [400_000, 'second_warning'], [1, 'over_limit']] as [$add, $level]) {
            $this->call(['value_micro_usd' => $add]);
            $this->assertSame($level, $this->mcp()->spendingSummary([])['budgets'][0]['level']);
        }
        $this->assertSame('-0.000001', $this->mcp()->spendingSummary([])['budgets'][0]['remaining_usd']);
    }

    /** Catches: calls that failed without token counts reported as a missing rate, and an unbounded list. */
    public function testUnpricedModelsSayWhetherARateExists(): void
    {
        $this->container['purserRateModel']->add(['vendor' => 'openai', 'model' => 'gpt-x', 'input' => '1', 'cache_read' => '1', 'cache_write' => '1', 'output' => '1',
            'threshold_tokens' => null, 'input_above' => null, 'output_above' => null, 'cache_read_above' => null,
            'effective_from' => $this->at('2026-01-01'), 'source_url' => 'https://example.com/prices', 'verified_at' => null]);
        $this->unpriced(['vendor' => 'openai', 'model' => 'gpt-x', 'input' => null, 'output' => null]);
        $this->unpriced();
        $this->unpriced();
        $this->call();

        $this->assertSame([
            ['vendor' => 'openrouter', 'model' => 'mystery', 'unpriced_calls' => 2, 'has_rate' => false],
            ['vendor' => 'openai', 'model' => 'gpt-x', 'unpriced_calls' => 1, 'has_rate' => true],
        ], $this->mcp()->spendingSummary([])['unpriced_models']);

        for ($i = 0; $i < 10; $i++) {
            $this->unpriced(['model' => "m$i"]);
        }
        $out = $this->mcp()->spendingSummary([]);
        $this->assertSame([10, 12, 'mystery'], [count($out['unpriced_models']), $out['unpriced_models_total'], $out['unpriced_models'][0]['model']]);
    }

    /** Catches: a read that records, prices or caches anything. */
    public function testReadingWritesNothing(): void
    {
        $this->call();
        $this->unpriced();
        $this->mcp()->setBudget(['scope' => 'all', 'monthly_limit_usd' => '10']);
        $before = $this->tables();
        $this->mcp()->spendingSummary([]);
        $this->mcp()->spendingBreakdown(['by' => 'user']);
        $this->mcp()->dailySpending([]);
        $this->assertSame($before, $this->tables());
    }

    // ── set ──────────────────────────────────────────────────────────────────

    /** Catches: the previous budget read after the save, percentages reset when left out, or another scope touched. */
    public function testSetReplacesOneScopeAndKeepsItsPercentages(): void
    {
        $this->mcp()->setBudget(['scope' => 'anthropic', 'monthly_limit_usd' => '7.50']);
        $out = $this->mcp()->setBudget(['scope' => 'all', 'monthly_limit_usd' => '25', 'first_warning_percent' => 40, 'second_warning_percent' => 70]);
        $first = ['scope' => 'all', 'limit_usd' => '25.000000', 'first_warning_percent' => 40, 'second_warning_percent' => 70];
        $this->assertSame(['budget' => $first, 'previous' => null], $out);

        $out = $this->mcp()->setBudget(['scope' => 'all', 'monthly_limit_usd' => '12.50']);
        $this->assertSame(['budget' => array_replace($first, ['limit_usd' => '12.500000']), 'previous' => $first], $out);
        $out = $this->mcp()->setBudget(['scope' => 'all', 'monthly_limit_usd' => '12.50', 'second_warning_percent' => 90]);
        $this->assertSame([40, 90], [$out['budget']['first_warning_percent'], $out['budget']['second_warning_percent']]);

        $this->assertSame([
            ['scope' => 'all', 'limit' => 12_500_000, 'warn_pct_1' => 40, 'warn_pct_2' => 90],
            ['scope' => 'anthropic', 'limit' => 7_500_000, 'warn_pct_1' => 80, 'warn_pct_2' => 95],
        ], $this->container['purserBudgetModel']->all());
    }

    /** Catches: skipping BudgetModel's own validation, or hiding its message. */
    public function testSetRefusesWhatTheBudgetsPageRefuses(): void
    {
        $before = $this->tables();
        foreach (['0', '12.505', '-5', 'abc', '1e3', ''] as $amount) {
            $this->assertStringContainsString('positive amount', $this->refusal(fn () => $this->mcp()->setBudget(['scope' => 'all', 'monthly_limit_usd' => $amount])));
        }
        $this->assertStringContainsString('vendor id', $this->refusal(fn () => $this->mcp()->setBudget(['scope' => 'nobody', 'monthly_limit_usd' => '5'])));
        foreach ([['first_warning_percent' => 95], ['first_warning_percent' => 96], ['second_warning_percent' => 80]] as $percent) {
            $this->assertStringContainsString('higher than the first', $this->refusal(fn () => $this->mcp()->setBudget(['scope' => 'all', 'monthly_limit_usd' => '5'] + $percent)));
        }
        foreach ([0, 101, -1] as $percent) {
            $this->refusal(fn () => $this->mcp()->setBudget(['scope' => 'all', 'monthly_limit_usd' => '5', 'second_warning_percent' => $percent]));
        }
        $this->assertSame($before, $this->tables());
    }
}
