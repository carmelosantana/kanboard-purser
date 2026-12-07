<?php

use Kanboard\Core\Plugin\Loader;
use Kanboard\Plugin\Purser\Model\BudgetModel;
use KanboardTests\units\Base;

// Soft monthly budgets: one global ('all') plus optional per-vendor limits, month-to-date in the app timezone.
class BudgetModelTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        (new Loader($this->container))->loadSchema('Purser');
        $this->appTimezone('America/New_York');
    }

    private function appTimezone(string $tz): void
    {
        $this->container['configModel']->save(['application_timezone' => $tz]);
        $this->container['memoryCache']->flush();
    }

    private function ny(string $time): int
    {
        return (new DateTimeImmutable($time, new DateTimeZone('America/New_York')))->getTimestamp();
    }

    private function budget(string $scope, int $limit): void
    {
        $this->assertNotFalse($this->container['db']->table('purser_budgets')->persist(['scope' => $scope, 'monthly_limit_micro_usd' => $limit]));
    }

    private function spend(int $value, array $row = []): void
    {
        $this->assertNotFalse($this->container['db']->table('purser_calls')->persist($row + [
            'created_at' => $this->ny('2026-11-10 12:00'), 'vendor' => 'anthropic', 'provider' => 'anthropic',
            'requested_model' => 'claude-sonnet-5-5', 'operation' => 'chat', 'plugin' => 'AgentChat', 'outcome' => 'ok',
            'usage_complete' => 1, 'value_micro_usd' => $value, 'priced' => 'priced',
        ]));
    }

    /** @return array<string, array<string, mixed>> status rows keyed by scope */
    private function budgetStatus(?int $now = null): array
    {
        $rows = (new BudgetModel($this->container))->status($now ?? $this->ny('2026-11-20 12:00'));

        return array_column($rows, null, 'scope');
    }

    public function testNoBudgetsIsAnEmptyList(): void
    {
        $this->assertSame([], (new BudgetModel($this->container))->status(time()));
    }

    public function testLevelsTurnAtEightyAndNinetyFivePercent(): void
    {
        $this->budget('all', 1_000_000);
        $steps = [[799_999, 'ok'], [1, 'warn80'], [149_999, 'warn80'], [1, 'warn95'], [100_000, 'warn95']];
        $spent = 0;
        foreach ($steps as [$add, $level]) {
            $this->spend($add);
            $spent += $add;
            $this->assertSame(
                ['scope' => 'all', 'limit' => 1_000_000, 'spent' => $spent, 'remaining' => 1_000_000 - $spent, 'level' => $level, 'unpriced' => 0],
                $this->budgetStatus()['all'],
                "at $spent",
            );
        }
        $this->assertSame(-50_000, $this->budgetStatus()['all']['remaining'], 'over the limit stays a soft warning');
    }

    public function testTheBudgetsOwnWarningPercentagesApply(): void
    {
        $this->assertNotFalse($this->container['db']->table('purser_budgets')->persist(['scope' => 'all', 'monthly_limit_micro_usd' => 100, 'warn_pct_1' => 50, 'warn_pct_2' => 60]));
        $this->spend(50);
        $this->assertSame('warn80', $this->budgetStatus()['all']['level']);
        $this->spend(10);
        $this->assertSame('warn95', $this->budgetStatus()['all']['level']);
    }

    public function testAVendorBudgetCountsOnlyThatVendor(): void
    {
        $this->budget('all', 1_000);
        $this->budget('openai', 1_000);
        $this->budget('custom:llm.lan:8000', 1_000);
        $this->spend(100, ['vendor' => 'openai']);
        $this->spend(20, ['vendor' => 'anthropic']);
        $this->spend(3, ['vendor' => 'custom:llm.lan:8000']);
        $this->spend(4000, ['vendor' => 'OpenAI']);
        $this->spend(5000, ['vendor' => 'openai2']);

        $status = $this->budgetStatus();
        $this->assertSame(['all', 'custom:llm.lan:8000', 'openai'], array_keys($status), 'all first, then vendors in order');
        $this->assertSame(100, $status['openai']['spent'], 'exact match: not OpenAI, not openai2');
        $this->assertSame(3, $status['custom:llm.lan:8000']['spent']);
        $this->assertSame(9123, $status['all']['spent']);
    }

    public function testUnpricedCallsAreNotSpendButAreReported(): void
    {
        $this->budget('all', 1_000);
        $this->budget('openrouter', 1_000);
        $this->spend(10);
        $this->spend(0, ['vendor' => 'openrouter', 'value_micro_usd' => null, 'priced' => 'unpriced']);
        $this->spend(0, ['vendor' => 'ollama-local', 'priced' => 'local']);

        $status = $this->budgetStatus();
        $this->assertSame([10, 1], [$status['all']['spent'], $status['all']['unpriced']]);
        $this->assertSame([0, 1, 'ok'], [$status['openrouter']['spent'], $status['openrouter']['unpriced'], $status['openrouter']['level']]);
    }

    // 2026-11-01 00:30 New York is 04:30 UTC; 2026-11-01 03:30 UTC is still October 31 in New York.
    public function testMonthToDateRunsInTheAppTimezone(): void
    {
        $this->budget('all', 1_000_000);
        $this->spend(1, ['created_at' => $this->ny('2026-10-31 23:30')]);
        $this->spend(2, ['created_at' => (new DateTimeImmutable('2026-11-01 03:30', new DateTimeZone('UTC')))->getTimestamp()]);
        $this->spend(4, ['created_at' => $this->ny('2026-11-01 00:30')]);
        $this->spend(8, ['created_at' => $this->ny('2026-11-20 12:00')]);
        $this->spend(16, ['created_at' => $this->ny('2026-11-20 12:00') + 1]);
        $this->spend(32, ['created_at' => $this->ny('2026-12-01 00:00')]);

        $this->assertSame(12, $this->budgetStatus($this->ny('2026-11-20 12:00'))['all']['spent']);
    }
}
