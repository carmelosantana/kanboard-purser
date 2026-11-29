<?php

use Kanboard\Core\Plugin\Loader;
use Kanboard\Plugin\Purser\Model\CallModel;
use Kanboard\Plugin\Purser\Model\RateModel;
use KanboardTests\units\Base;

/** Lowers the batch size, exposes the memoised rate lookup and records what it is asked. */
class ProbedCallModel extends CallModel
{
    public int $batchSize = 2;
    /** @var list<array{string, string, string}> */
    public array $lookups = [];
    /** @var (Closure(): void)|null run before the first lookup */
    public ?Closure $beforeFirstLookup = null;

    public function lookup(string $vendor, string $returned, string $requested, int $at): ?array
    {
        return $this->rateAt($vendor, $returned, $requested, $at);
    }

    protected function rateAt(string $vendor, string $returned, string $requested, int $at): ?array
    {
        if ($this->beforeFirstLookup !== null) {
            ($this->beforeFirstLookup)();
            $this->beforeFirstLookup = null;
        }
        $this->lookups[] = [$vendor, $returned, $requested];

        return parent::rateAt($vendor, $returned, $requested, $at);
    }
}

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

    // The memoised versions carry cache_read_above, so a long-context call is repriced as record() would price it.
    public function testALongContextCallIsRepricedWithCacheReadAbove(): void
    {
        $rate = $this->rate(['threshold_tokens' => 1000, 'input_above' => '2.00', 'output_above' => '4.00', 'cache_read_above' => '1.00']);
        $id = $this->call(['input' => 3000, 'cache_read' => 2000, 'output' => 100]);

        $this->assertSame(1, $this->calls()->repriceUnpriced());
        // 1000 plain × 2.00 + 2000 cached × 1.00 + 100 × 4.00
        $this->assertSame(['priced' => 'priced', 'value' => 2000 + 2000 + 400, 'rate_id' => $rate, 'rate_match' => 'returned'], $this->price($id));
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

    // A fresh install has every call unpriced: the backlog is paged, never loaded whole. Mutation that fails it:
    // stopping after the first batch.
    public function testEveryBatchIsRepriced(): void
    {
        $this->rate();
        $this->rate(['model' => 'gpt-5']);
        $ids = [];
        foreach (range(1, 7) as $i) {
            // Rows that stay unpriced sit inside the batches too: paging moves past them.
            $ids[] = $this->call($i % 3 === 0 ? ['model' => 'mystery', 'requested_model' => 'mystery'] : ['model' => $i % 2 ? 'gpt-4o' : 'gpt-5']);
        }

        $model = new ProbedCallModel($this->container);
        $this->assertSame(5, $model->repriceUnpriced());
        $states = array_map(fn (int $id): string => $this->price($id)['priced'], $ids);
        $this->assertSame(['priced', 'priced', 'unpriced', 'priced', 'priced', 'unpriced', 'priced'], $states);
    }

    // Priced and local rows are never even read. Mutation that fails it: dropping priced = 'unpriced' from the read.
    public function testOnlyUnpricedRowsAreRead(): void
    {
        $this->rate();
        $this->call(['vendor' => 'anthropic', 'model' => 'priced-model', 'requested_model' => 'priced-model', 'priced' => 'priced', 'value_micro_usd' => 5]);
        $this->call(['vendor' => 'ollama-local', 'model' => 'llama3.2', 'requested_model' => 'llama3.2', 'priced' => 'local', 'value_micro_usd' => 0]);
        $this->call();

        $model = new ProbedCallModel($this->container);
        $this->assertSame(1, $model->repriceUnpriced());
        $this->assertSame([['openai', 'gpt-4o', 'gpt-4o']], $model->lookups);
    }

    // A row priced by someone else between the read and the write keeps their price. Mutation that fails it:
    // dropping priced = 'unpriced' from the UPDATE.
    public function testTheWriteRechecksThatTheRowIsStillUnpriced(): void
    {
        $this->rate();
        $raced = $this->call();
        $other = $this->call();
        $model = new ProbedCallModel($this->container);
        $model->beforeFirstLookup = function () use ($raced): void {
            $this->container['db']->table('purser_calls')->eq('id', $raced)->update(['priced' => 'priced', 'value_micro_usd' => 777]);
        };

        $this->assertSame(1, $model->repriceUnpriced(), 'only the row it priced is counted');
        $this->assertSame(['priced' => 'priced', 'value' => 777, 'rate_id' => null, 'rate_match' => null], $this->price($raced));
        $this->assertSame(1200, $this->price($other)['value']);
    }

    // The memoised lookup answers exactly as RateModel::find() does: version in force, returned then requested.
    // Mutation that fails it: taking the oldest version, or ignoring effective_from.
    public function testTheMemoisedLookupMatchesFind(): void
    {
        $this->rate();
        $this->rate(['input' => '10.00', 'effective_from' => self::T2]);
        $this->rate(['model' => 'gpt-4o-2024-08-06', 'input' => '3.00', 'effective_from' => self::T2 + 100]);
        $this->rate(['vendor' => 'openrouter', 'input' => '4.00']);
        $model = new ProbedCallModel($this->container);
        $rates = new RateModel($this->container);

        $times = [self::T1 - 1, self::T1, self::T1 + 1, self::T2 - 1, self::T2, self::T2 + 100, self::T2 + 1000];
        $pairs = [['gpt-4o', 'gpt-4o'], ['gpt-4o-2024-08-06', 'gpt-4o'], ['', 'gpt-4o'], ['mystery', 'gpt-4o'], ['gpt-4o', 'mystery'], ['mystery', 'mystery'], ['', '']];
        $checked = 0;
        foreach (['openai', 'openrouter', 'anthropic'] as $vendor) {
            foreach ($pairs as [$returned, $requested]) {
                foreach ($times as $at) {
                    $this->assertSame($rates->find($vendor, $returned, $requested, $at), $model->lookup($vendor, $returned, $requested, $at), "$vendor $returned/$requested @$at");
                    $checked++;
                }
            }
        }
        $this->assertSame(147, $checked);
        $this->assertNotNull($model->lookup('openai', 'gpt-4o-2024-08-06', 'gpt-4o', self::T2 + 1000));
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
