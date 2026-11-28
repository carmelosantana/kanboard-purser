<?php

use Kanboard\Core\Plugin\Loader;
use Kanboard\Plugin\Purser\Model\CallModel;
use Kanboard\Plugin\Purser\Model\RateModel;
use KanboardTests\units\Base;

// "Reprice unpriced" prices the calls that had no rate when they were made, each at its own created_at. Priced and
// local rows never change.
class RepriceTest extends Base
{
    private const T1 = 1_790_000_000;
    private const T2 = 1_795_000_000;

    protected function setUp(): void
    {
        parent::setUp();
        (new Loader($this->container))->loadSchema('Purser');
    }

    private function pdo(): PDO
    {
        return $this->container['db']->getConnection();
    }

    private function calls(): CallModel
    {
        return new CallModel($this->container);
    }

    /** @param array<string, mixed> $overrides */
    private function rate(array $overrides = []): int
    {
        return (new RateModel($this->container))->add($overrides + [
            'vendor' => 'openai', 'model' => 'gpt-4o', 'input' => '1.00', 'cache_read' => '0.50', 'cache_write' => '0',
            'output' => '2.00', 'effective_from' => self::T1, 'source_url' => 'https://openai.com/api/pricing/',
        ]);
    }

    /** @param array<string, mixed> $row */
    private function call(array $row = []): int
    {
        $id = $this->container['db']->table('purser_calls')->persist($row + [
            'created_at' => self::T1 + 10, 'vendor' => 'openai', 'provider' => 'openai', 'requested_model' => 'gpt-4o',
            'model' => 'gpt-4o', 'operation' => 'chat', 'plugin' => 'AgentChat', 'outcome' => 'ok', 'usage_complete' => 1,
            'input' => 1000, 'output' => 100, 'value_micro_usd' => null, 'priced' => 'unpriced',
        ]);
        $this->assertNotFalse($id);

        return (int) $id;
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        $statement = $this->pdo()->prepare('SELECT * FROM purser_calls WHERE id = ?');
        $statement->execute([$id]);

        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    /** @return array{priced: string, value: ?int, rate_id: ?int, rate_match: ?string} */
    private function price(int $id): array
    {
        $row = $this->row($id);

        return [
            'priced' => $row['priced'],
            'value' => $row['value_micro_usd'] === null ? null : (int) $row['value_micro_usd'],
            'rate_id' => $row['rate_id'] === null ? null : (int) $row['rate_id'],
            'rate_match' => $row['rate_match'],
        ];
    }

    public function testEachUnpricedRowIsPricedAtItsOwnCreatedAt(): void
    {
        $old = $this->rate();
        $new = $this->rate(['input' => '10.00', 'output' => '20.00', 'effective_from' => self::T2]);
        $early = $this->call();
        $late = $this->call(['created_at' => self::T2 + 10]);

        $this->assertSame(2, $this->calls()->repriceUnpriced());

        // 1000 × 1.00 + 100 × 2.00 = 1200 micro-USD; at the later rate ten times that.
        $this->assertSame(['priced' => 'priced', 'value' => 1200, 'rate_id' => $old, 'rate_match' => 'returned'], $this->price($early));
        $this->assertSame(['priced' => 'priced', 'value' => 12000, 'rate_id' => $new, 'rate_match' => 'returned'], $this->price($late));
    }

    public function testADatedModelFallsBackToTheRequestedRate(): void
    {
        $rate = $this->rate();
        $id = $this->call(['model' => 'gpt-4o-2024-08-06']);

        $this->assertSame(1, $this->calls()->repriceUnpriced());
        $this->assertSame(['priced' => 'priced', 'value' => 1200, 'rate_id' => $rate, 'rate_match' => 'requested'], $this->price($id));
    }

    public function testRowsThatStillHaveNoRateStayUnpriced(): void
    {
        $this->rate();
        $before = [
            $this->call(['created_at' => self::T1 - 10]),       // before the rate took effect
            $this->call(['model' => 'mystery', 'requested_model' => 'mystery']),
            $this->call(['vendor' => 'openrouter']),            // the rate is openai's
            $this->call(['output' => null]),                    // usage not reported
        ];
        $snapshots = array_map(fn (int $id): array => $this->row($id), $before);

        $this->assertSame(0, $this->calls()->repriceUnpriced());
        $this->assertSame($snapshots, array_map(fn (int $id): array => $this->row($id), $before));
    }

    // Priced rows keep the version they were priced with, even when a rate now in force would price them differently.
    // Mutation that fails it: dropping priced = 'unpriced' from the WHERE clause.
    public function testPricedAndLocalRowsAreByteIdentical(): void
    {
        $old = $this->rate();
        $this->rate(['input' => '10.00', 'output' => '20.00', 'effective_from' => self::T2]);
        $priced = $this->call(['created_at' => self::T2 + 10, 'priced' => 'priced', 'value_micro_usd' => 1200, 'rate_id' => $old, 'rate_match' => 'returned']);
        $local = $this->call(['vendor' => 'ollama-local', 'provider' => 'ollama', 'model' => 'llama3.2', 'priced' => 'local', 'value_micro_usd' => 0]);
        $unpriced = $this->call();
        $before = [$this->row($priced), $this->row($local)];

        $this->assertSame(1, $this->calls()->repriceUnpriced());
        $this->assertSame($before, [$this->row($priced), $this->row($local)]);
        $this->assertSame('priced', $this->price($unpriced)['priced']);
    }

    public function testNothingToRepriceReturnsZero(): void
    {
        $this->assertSame(0, $this->calls()->repriceUnpriced());
    }

    // Commit and rollback act on the whole connection, as in record(). Mutation that fails it: removing the guard.
    public function testRefusesToRunInsideACallersTransaction(): void
    {
        $this->rate();
        $id = $this->call();
        $before = $this->row($id);
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO users (username) VALUES ('caller')");

        try {
            $this->calls()->repriceUnpriced();
            $this->fail('repriceUnpriced() ran inside a transaction');
        } catch (LogicException) {
        }

        $this->assertTrue($pdo->inTransaction(), 'the caller still owns its transaction');
        $pdo->commit();
        $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM users WHERE username = 'caller'")->fetchColumn());
        $this->assertSame($before, $this->row($id));
    }
}
