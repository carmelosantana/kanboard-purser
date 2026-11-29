<?php

namespace Kanboard\Plugin\Purser\Test;

use Kanboard\Core\Security\Role;
use KanboardTests\units\Base;

// The Budgets page: one soft monthly limit per scope (`all` or a vendor), entered in dollars, stored in micro-USD.
class PurserBudgetControllerTest extends Base
{
    use PurserAdminRequests;

    private const C = 'PurserBudgetController';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurser();
    }

    /** @return array<string, string> */
    private function form(array $overrides = []): array
    {
        return $overrides + ['scope' => 'all', 'limit' => '25', 'warn_pct_1' => '80', 'warn_pct_2' => '95'];
    }

    private function budget(string $scope, int $limit): void
    {
        $this->assertNotFalse($this->container['db']->table('purser_budgets')->persist(['scope' => $scope, 'monthly_limit_micro_usd' => $limit]));
    }

    /** @return array<string, array{limit:int, warn_pct_1:int, warn_pct_2:int}> */
    private function budgets(): array
    {
        $out = [];
        foreach ($this->rows('purser_budgets') as $row) {
            $out[$row['scope']] = ['limit' => (int) $row['monthly_limit_micro_usd'], 'warn_pct_1' => (int) $row['warn_pct_1'], 'warn_pct_2' => (int) $row['warn_pct_2']];
        }

        return $out;
    }

    public function testAnAdminSeesTheBudgets(): void
    {
        $this->budget('all', 25_000_000);
        $this->budget('openai', 12_500_000);

        $this->send(self::C, 'index');
        $this->assertSame(200, $this->status);
        $this->assertSame('$25.00', $this->text('//tr[@data-scope="all"]/td[@data-col="limit"]'));
        $this->assertSame('$12.50', $this->text('//tr[@data-scope="openai"]/td[@data-col="limit"]'));
        $this->assertSame(1.0, $this->xpath()->evaluate('count(//form[@data-purser-budget-form]//input[@name="csrf_token"])'));
        $this->assertSame(0.0, $this->xpath()->evaluate('count(//script[not(@src)])'));
    }

    /** @return iterable<string, array{string, ?array}> */
    public static function actions(): iterable
    {
        yield 'index' => ['index', null];
        yield 'save' => ['save', ['scope' => 'all', 'limit' => '25', 'warn_pct_1' => '80', 'warn_pct_2' => '95']];
        yield 'remove' => ['remove', ['scope' => 'all']];
    }

    /**
     * @dataProvider actions
     * @param array<string, string>|null $post
     */
    public function testNonAdminsAreForbidden(string $action, ?array $post): void
    {
        $this->budget('all', 1_000_000);
        foreach ([Role::APP_USER, Role::APP_MANAGER] as $role) {
            $this->loginAsRole($role);
            $this->send(self::C, $action, $post);
            $this->assertSame(403, $this->status, $role);
            $this->assertSame(['all' => ['limit' => 1_000_000, 'warn_pct_1' => 80, 'warn_pct_2' => 95]], $this->budgets(), $role);
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function amounts(): iterable
    {
        yield 'whole dollars' => ['25', 25_000_000];
        yield 'cents' => ['12.50', 12_500_000];
        yield 'one decimal' => ['0.5', 500_000];
        yield 'one cent' => ['0.01', 10_000];
        yield 'large' => ['999999999.99', 999_999_999_990_000];
    }

    /** @dataProvider amounts */
    public function testTheLimitIsConvertedToMicroUsdExactly(string $dollars, int $micro): void
    {
        $this->send(self::C, 'save', $this->form(['limit' => $dollars]));
        $this->assertSame(302, $this->status);
        $this->assertSame(['all' => ['limit' => $micro, 'warn_pct_1' => 80, 'warn_pct_2' => 95]], $this->budgets());
    }

    public function testVendorBudgetsAndWarningsAreSaved(): void
    {
        $this->send(self::C, 'save', $this->form(['scope' => 'openai', 'limit' => '10', 'warn_pct_1' => '50', 'warn_pct_2' => '100']));
        $this->send(self::C, 'save', $this->form(['scope' => 'custom:llm.example.com:8443', 'limit' => '3']));
        $this->assertSame([
            'openai' => ['limit' => 10_000_000, 'warn_pct_1' => 50, 'warn_pct_2' => 100],
            'custom:llm.example.com:8443' => ['limit' => 3_000_000, 'warn_pct_1' => 80, 'warn_pct_2' => 95],
        ], $this->budgets());
    }

    public function testSavingAScopeAgainReplacesItsBudget(): void
    {
        $this->send(self::C, 'save', $this->form());
        $this->send(self::C, 'save', $this->form(['limit' => '40', 'warn_pct_1' => '70']));
        $this->assertSame(302, $this->status);
        $this->assertSame(['all' => ['limit' => 40_000_000, 'warn_pct_1' => 70, 'warn_pct_2' => 95]], $this->budgets());
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function invalidBudgets(): iterable
    {
        yield 'zero' => [['limit' => '0'], 'limit'];
        yield 'zero cents' => [['limit' => '0.00'], 'limit'];
        yield 'negative' => [['limit' => '-5'], 'limit'];
        yield 'fraction of a cent' => [['limit' => '1.234'], 'limit'];
        yield 'not a number' => [['limit' => 'ten'], 'limit'];
        yield 'exponent' => [['limit' => '1e3'], 'limit'];
        yield 'padded' => [['limit' => ' 5'], 'limit'];
        yield 'blank' => [['limit' => ''], 'limit'];
        yield 'too large' => [['limit' => '1000000000'], 'limit'];
        yield 'unknown vendor' => [['scope' => 'acme'], 'scope'];
        yield 'blank scope' => [['scope' => ''], 'scope'];
        yield 'warnings equal' => [['warn_pct_1' => '90', 'warn_pct_2' => '90'], 'warn_pct_2'];
        yield 'warnings backwards' => [['warn_pct_1' => '95', 'warn_pct_2' => '80'], 'warn_pct_2'];
        yield 'warning zero' => [['warn_pct_1' => '0'], 'warn_pct_1'];
        yield 'warning over 100' => [['warn_pct_2' => '101'], 'warn_pct_2'];
        yield 'warning not a number' => [['warn_pct_1' => '8O'], 'warn_pct_1'];
    }

    /**
     * @dataProvider invalidBudgets
     * @param array<string, string> $overrides
     */
    public function testAnInvalidBudgetIsShownNotSaved(array $overrides, string $field): void
    {
        $this->budget('all', 1_000_000);

        $this->send(self::C, 'save', $this->form($overrides));
        $this->assertSame(400, $this->status);
        $this->assertSame(1.0, $this->xpath()->evaluate('count(//*[@data-purser-error="'.$field.'"])'), $field);
        $this->assertSame(['all' => ['limit' => 1_000_000, 'warn_pct_1' => 80, 'warn_pct_2' => 95]], $this->budgets());
    }

    public function testRemovingABudget(): void
    {
        $this->budget('all', 1_000_000);
        $this->budget('openai', 2_000_000);

        $this->send(self::C, 'remove', ['scope' => 'openai']);
        $this->assertSame(302, $this->status);
        $this->assertSame(['all'], array_keys($this->budgets()));
    }

    /** @return iterable<string, array{string|false}> */
    public static function badTokens(): iterable
    {
        yield 'no token' => [false];
        yield 'wrong token' => ['not-the-token'];
    }

    /** @dataProvider badTokens */
    public function testAPostWithoutAValidTokenChangesNothing(string|false $token): void
    {
        $this->budget('all', 1_000_000);
        foreach (['save' => $this->form(['limit' => '99']), 'remove' => ['scope' => 'all']] as $action => $post) {
            $this->send(self::C, $action, $post, $token);
            $this->assertSame(403, $this->status, $action);
        }
        $this->assertSame(['all' => ['limit' => 1_000_000, 'warn_pct_1' => 80, 'warn_pct_2' => 95]], $this->budgets());
    }
}
