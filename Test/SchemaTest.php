<?php

use Kanboard\Core\Plugin\Loader;
use Kanboard\Core\Plugin\SchemaHandler;
use KanboardTests\units\Base;

// The four spec tables (docs/specs/2026-11-20-purser-design.md) plus purser_calls.feature, on every driver:
// the suite runs this on SQLite, run-realdb-tests.sh on MariaDB and Postgres.
class SchemaTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        (new Loader($this->container))->loadSchema('Purser');
    }

    // Read from the container each time: a PDO kept on the test object holds a Postgres session open, and the next
    // test's setUp cannot drop the database.
    private function pdo(): PDO
    {
        return $this->container['db']->getConnection();
    }

    public function testSchemaIsVersionOne(): void
    {
        $this->assertSame(1, (new SchemaHandler($this->container))->getSchemaVersion('Purser'));
    }

    // Every column set, read back as written. Kills: a missing or extra column, a rate stored as a number
    // ('3.00' would come back '3'), micro-USD in a 32-bit column (5e9 overflows INT on MariaDB and Postgres).
    public function testEveryTableRoundTripsEveryColumn(): void
    {
        $userId = (int) $this->container['userModel']->create(['username' => 'spender']);

        $rate = [
            'vendor' => 'anthropic',
            'model' => 'claude-sonnet-5-5',
            'input' => '3.00',
            'cache_read' => '0.30',
            'cache_write' => '3.75',
            'output' => '15.00',
            'threshold_tokens' => 200000,
            'input_above' => '6.00',
            'output_above' => '22.50',
            'cache_read_above' => '0.60',
            'effective_from' => 1_790_000_000,
            'source_url' => 'https://www.anthropic.com/pricing',
            'verified_at' => 1_800_000_000,
            'created_at' => 1_800_000_001,
        ];
        $rateId = $this->insert('purser_rates', $rate);

        $call = [
            'created_at' => 1_800_000_100,
            'source' => 'kanboard',
            'vendor' => 'anthropic',
            'provider' => 'anthropic',
            'profile_id' => 'claude-work-1',
            'requested_model' => 'claude-sonnet-5-5',
            'model' => 'claude-sonnet-5-5-20261101',
            'operation' => 'structured_stream',
            'plugin' => 'TimeInvoice',
            'feature' => 'timeinvoice.cover_note',
            'user_id' => $userId,
            'project_id' => 7,
            'task_id' => 42,
            'run_id' => 9,
            'request_id' => 'req_011CVabc',
            'response_id' => 'msg_01XYZ',
            'duration_ms' => 1234,
            'outcome' => 'ok',
            'usage_complete' => 1,
            'input' => 10000,
            'cache_read' => 4000,
            'cache_write' => 1000,
            'output' => 2000,
            'reasoning' => 300,
            'rate_id' => $rateId,
            'rate_match' => 'requested',
            'value_micro_usd' => 5_000_000_000,
            'priced' => 'priced',
        ];
        $callId = $this->insert('purser_calls', $call);

        $context = ['call_id' => $callId, 'category' => 'instructions', 'est_tokens' => 512];
        $this->insert('purser_context', $context, false);

        $budget = ['scope' => 'anthropic', 'monthly_limit_micro_usd' => 5_000_000_000, 'warn_pct_1' => 80, 'warn_pct_2' => 95];
        $budgetId = $this->insert('purser_budgets', $budget);

        $this->assertRow('purser_rates', ['id' => $rateId] + $rate);
        $this->assertRow('purser_calls', ['id' => $callId] + $call);
        $this->assertRow('purser_context', $context);
        $this->assertRow('purser_budgets', ['id' => $budgetId] + $budget);
    }

    // The nullable columns of the spec: an unpriced, unattributed, incomplete call, a rate with no threshold.
    public function testNullableColumnsAcceptNull(): void
    {
        $callId = $this->insert('purser_calls', [
            'created_at' => 1_800_000_000, 'vendor' => 'custom:llm.lan', 'provider' => 'openai', 'profile_id' => null,
            'requested_model' => 'm', 'model' => null, 'operation' => 'stream', 'plugin' => 'unattributed', 'feature' => null,
            'user_id' => null, 'project_id' => null, 'task_id' => null, 'run_id' => null, 'request_id' => null,
            'response_id' => null, 'duration_ms' => null, 'outcome' => 'failed', 'usage_complete' => 0, 'input' => null,
            'cache_read' => null, 'cache_write' => null, 'output' => null, 'reasoning' => null, 'rate_id' => null,
            'rate_match' => null, 'value_micro_usd' => null, 'priced' => 'unpriced',
        ]);
        $row = $this->pdo()->query('SELECT source, value_micro_usd, feature FROM purser_calls WHERE id = '.$callId)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('kanboard', $row['source'], 'source defaults to kanboard');
        $this->assertNull($row['value_micro_usd']);
        $this->assertNull($row['feature']);

        $this->insert('purser_rates', [
            'vendor' => 'openai', 'model' => 'gpt-4o', 'input' => '2.50', 'cache_read' => '1.25', 'cache_write' => '0',
            'output' => '10.00', 'threshold_tokens' => null, 'input_above' => null, 'output_above' => null,
            'cache_read_above' => null, 'effective_from' => 1, 'source_url' => 'https://openai.com/api/pricing/', 'verified_at' => null, 'created_at' => 1,
        ]);
        $budgetId = $this->insert('purser_budgets', ['scope' => 'all', 'monthly_limit_micro_usd' => 1]);
        $budget = $this->pdo()->query('SELECT warn_pct_1, warn_pct_2 FROM purser_budgets WHERE id = '.$budgetId)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['80', '95'], [(string) $budget['warn_pct_1'], (string) $budget['warn_pct_2']]);
    }

    // A custom:<host> vendor can be as long as a DNS name (253). Too short a column throws on MariaDB (strict) and
    // Postgres, and the subscriber swallows that, so calls would be lost silently. SQLite ignores the length.
    public function testLongCustomVendorRoundTrips(): void
    {
        $vendor = 'custom:'.str_repeat('a', 191 - strlen('custom:'));
        $this->assertSame(191, strlen($vendor));

        $callId = $this->insert('purser_calls', [
            'created_at' => 1_800_000_000, 'vendor' => $vendor, 'provider' => 'openai', 'requested_model' => 'm',
            'operation' => 'chat', 'plugin' => 'unattributed', 'outcome' => 'ok', 'usage_complete' => 1, 'priced' => 'unpriced',
        ]);
        $rateId = $this->insert('purser_rates', [
            'vendor' => $vendor, 'model' => 'm', 'input' => '1', 'cache_read' => '0', 'cache_write' => '0', 'output' => '1',
            'effective_from' => 1, 'source_url' => 'https://llm.example/pricing', 'created_at' => 1,
        ]);
        $budgetId = $this->insert('purser_budgets', ['scope' => $vendor, 'monthly_limit_micro_usd' => 1]);

        $this->assertSame($vendor, $this->pdo()->query('SELECT vendor FROM purser_calls WHERE id = '.$callId)->fetchColumn());
        $this->assertSame($vendor, $this->pdo()->query('SELECT vendor FROM purser_rates WHERE id = '.$rateId)->fetchColumn());
        $this->assertSame($vendor, $this->pdo()->query('SELECT scope FROM purser_budgets WHERE id = '.$budgetId)->fetchColumn());
    }

    // A rate version is identified by vendor, model and effective_from (importSeed relies on it).
    // Mutation that fails it: dropping the UNIQUE on purser_rates.
    public function testDuplicateRateVersionIsRefused(): void
    {
        $rate = [
            'vendor' => 'openai', 'model' => 'gpt-4o', 'input' => '2.50', 'cache_read' => '1.25', 'cache_write' => '0',
            'output' => '10.00', 'effective_from' => 1_790_000_000, 'source_url' => 'https://openai.com/api/pricing/', 'created_at' => 1,
        ];
        $this->insert('purser_rates', $rate);
        $this->insert('purser_rates', ['effective_from' => 1_790_000_001] + $rate);

        $this->expectException(PDOException::class);
        $this->insert('purser_rates', ['input' => '9.99'] + $rate);
    }

    // One budget per scope. Mutation that fails it: dropping the UNIQUE on purser_budgets.scope.
    public function testDuplicateBudgetScopeIsRefused(): void
    {
        $this->insert('purser_budgets', ['scope' => 'all', 'monthly_limit_micro_usd' => 1]);
        $this->insert('purser_budgets', ['scope' => 'openai', 'monthly_limit_micro_usd' => 1]);

        $this->expectException(PDOException::class);
        $this->insert('purser_budgets', ['scope' => 'all', 'monthly_limit_micro_usd' => 2]);
    }

    // Context rows belong to their call. Mutation that fails it: no ON DELETE CASCADE on purser_context.call_id.
    public function testDeletingACallRemovesItsContext(): void
    {
        $call = [
            'created_at' => 1_800_000_000, 'vendor' => 'openai', 'provider' => 'openai', 'requested_model' => 'gpt-4o',
            'operation' => 'chat', 'plugin' => 'AgentChat', 'outcome' => 'ok', 'usage_complete' => 1, 'priced' => 'unpriced',
        ];
        $gone = $this->insert('purser_calls', $call);
        $kept = $this->insert('purser_calls', $call);
        foreach ([$gone, $kept] as $callId) {
            $this->insert('purser_context', ['call_id' => $callId, 'category' => 'history', 'est_tokens' => 10], false);
            $this->insert('purser_context', ['call_id' => $callId, 'category' => 'message', 'est_tokens' => 5], false);
        }

        $this->pdo()->prepare('DELETE FROM purser_calls WHERE id = ?')->execute([$gone]);

        $left = $this->pdo()->query('SELECT call_id FROM purser_context')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([(string) $kept, (string) $kept], array_map('strval', $left));
    }

    // The ledger outlives the person: deleting a user keeps their calls and clears user_id.
    // Mutation that fails it: ON DELETE CASCADE instead of SET NULL (the row disappears).
    public function testDeletingTheUserSetsUserIdNull(): void
    {
        $userId = (int) $this->container['userModel']->create(['username' => 'leaver']);
        $callId = $this->insert('purser_calls', [
            'created_at' => 1_800_000_000, 'vendor' => 'openai', 'provider' => 'openai', 'requested_model' => 'gpt-4o',
            'operation' => 'chat', 'plugin' => 'AgentChat', 'user_id' => $userId, 'outcome' => 'ok',
            'usage_complete' => 1, 'priced' => 'unpriced',
        ]);

        $this->assertTrue($this->container['userModel']->remove($userId));

        $rows = $this->pdo()->query('SELECT id, user_id FROM purser_calls')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows, 'the call survives its user');
        $this->assertSame((string) $callId, (string) $rows[0]['id']);
        $this->assertNull($rows[0]['user_id']);
    }

    // The ledger's hot paths: date ranges, per-model rate lookups, and Reprice's scan for unpriced rows.
    public function testCallsAreIndexedByTimeVendorModelAndPriced(): void
    {
        $indexes = array_values($this->indexColumns('purser_calls'));
        $this->assertContains(['created_at'], $indexes);
        $this->assertContains(['vendor', 'model'], $indexes);
        $this->assertContains(['priced'], $indexes);
    }

    /** @param array<string, mixed> $row */
    private function insert(string $table, array $row, bool $returnId = true): int
    {
        $columns = implode(', ', array_keys($row));
        $marks = implode(', ', array_fill(0, count($row), '?'));
        $this->pdo()->prepare("INSERT INTO $table ($columns) VALUES ($marks)")->execute(array_values($row));

        return $returnId ? (int) $this->container['db']->getLastId() : 0;
    }

    /** @param array<string, mixed> $expected every column of the table */
    private function assertRow(string $table, array $expected): void
    {
        $rows = $this->pdo()->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows, $table);
        $actual = $rows[0];

        $expectedColumns = array_keys($expected);
        $actualColumns = array_keys($actual);
        sort($expectedColumns);
        sort($actualColumns);
        $this->assertSame($expectedColumns, $actualColumns, "$table columns");

        foreach ($expected as $column => $value) {
            $this->assertNotNull($actual[$column], "$table.$column");
            $this->assertSame((string) $value, (string) $actual[$column], "$table.$column");
        }
    }

    /** @return array<string, list<string>> index name => its columns in order */
    private function indexColumns(string $table): array
    {
        $indexes = [];
        switch (DB_DRIVER) {
            case 'sqlite':
                foreach ($this->pdo()->query("PRAGMA index_list($table)")->fetchAll(PDO::FETCH_ASSOC) as $index) {
                    $info = $this->pdo()->query("PRAGMA index_info({$index['name']})")->fetchAll(PDO::FETCH_ASSOC);
                    usort($info, static fn ($a, $b) => $a['seqno'] <=> $b['seqno']);
                    $indexes[$index['name']] = array_column($info, 'name');
                }
                break;
            case 'mysql':
                foreach ($this->pdo()->query("SHOW INDEX FROM $table")->fetchAll(PDO::FETCH_ASSOC) as $part) {
                    $indexes[$part['Key_name']][(int) $part['Seq_in_index']] = $part['Column_name'];
                }
                foreach ($indexes as $name => $columns) {
                    ksort($columns);
                    $indexes[$name] = array_values($columns);
                }
                break;
            case 'postgres':
                $stmt = $this->pdo()->prepare('SELECT indexname, indexdef FROM pg_indexes WHERE tablename = ?');
                $stmt->execute([$table]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $index) {
                    preg_match('/\(([^)]*)\)\s*$/', $index['indexdef'], $m);
                    $indexes[$index['indexname']] = array_map('trim', explode(',', $m[1]));
                }
                break;
        }

        return $indexes;
    }
}
