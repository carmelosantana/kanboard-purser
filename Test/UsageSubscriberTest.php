<?php

use Kanboard\Core\Plugin\Loader;
use Kanboard\Event\GenericEvent;
use Kanboard\Plugin\Purser\Model\CallModel;
use Kanboard\Plugin\Purser\Plugin;
use KanboardTests\units\Base;

// AiConnector 1.7.0 dispatches aiconnector.usage once per physical provider request; Purser stores one numeric row.
class UsageSubscriberTest extends Base
{
    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        (new Loader($this->container))->loadSchema('Purser');
        $logged = &$this->logged;
        $this->container['logger'] = new class($logged) extends \Psr\Log\AbstractLogger {
            public function __construct(private array &$logged) {}

            public function log($level, $message, array $context = []): void
            {
                if ($level !== 'debug') {
                    $this->logged[] = $level.': '.$message;
                }
            }
        };
        (new Plugin($this->container))->initialize();
    }

    private function pdo(): PDO
    {
        return $this->container['db']->getConnection();
    }

    /** The frozen payload keys (plan, Task 7), every one set. @param array<string, mixed> $overrides */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'profile_id' => 'claude-work-1',
            'provider_type' => 'anthropic',
            'base_url' => '',
            'requested_model' => 'claude-sonnet-5-5',
            'model' => 'claude-sonnet-5-5-20261101',
            'operation' => 'structured',
            'feature' => 'timeinvoice.cover_note',
            'request_id' => 'req_011CV',
            'response_id' => 'msg_01X',
            'duration_ms' => 1234,
            'failed' => false,
            'input' => 10000,
            'cache_read' => 4000,
            'cache_write' => 1000,
            'output' => 2000,
            'reasoning' => 300,
            'usage_complete' => true,
            'plugin' => 'TimeInvoice',
            'user_id' => null,
            'project_id' => 7,
            'task_id' => 42,
            'run_id' => 9,
            'context' => [],
        ];
    }

    private function dispatch(array $payload): void
    {
        $this->container['dispatcher']->dispatch(new GenericEvent($payload), 'aiconnector.usage');
    }

    private function addSonnetRate(): int
    {
        return $this->container['purserRateModel']->add([
            'vendor' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'input' => '3.00', 'cache_read' => '0.30',
            'cache_write' => '3.75', 'output' => '15.00', 'effective_from' => 1, 'source_url' => 'https://www.anthropic.com/pricing',
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function calls(): array
    {
        return $this->pdo()->query('SELECT * FROM purser_calls ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testTheRowStoresEveryNumericFieldAndItsAttribution(): void
    {
        $userId = (int) $this->container['userModel']->create(['username' => 'spender']);
        $rateId = $this->addSonnetRate();
        $before = time();

        $this->dispatch($this->payload(['user_id' => $userId]));

        $rows = $this->calls();
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertGreaterThanOrEqual($before, (int) $row['created_at']);
        $this->assertLessThanOrEqual(time(), (int) $row['created_at']);
        $expected = [
            'source' => 'kanboard', 'vendor' => 'anthropic', 'provider' => 'anthropic', 'profile_id' => 'claude-work-1',
            'requested_model' => 'claude-sonnet-5-5', 'model' => 'claude-sonnet-5-5-20261101', 'operation' => 'structured',
            'plugin' => 'TimeInvoice', 'feature' => 'timeinvoice.cover_note', 'user_id' => $userId, 'project_id' => 7,
            'task_id' => 42, 'run_id' => 9, 'request_id' => 'req_011CV', 'response_id' => 'msg_01X', 'duration_ms' => 1234,
            'outcome' => 'ok', 'usage_complete' => 1, 'input' => 10000, 'cache_read' => 4000, 'cache_write' => 1000,
            'output' => 2000, 'reasoning' => 300, 'rate_id' => $rateId, 'rate_match' => 'requested',
            'value_micro_usd' => 49950, 'priced' => 'priced',
        ];
        foreach ($expected as $column => $value) {
            $this->assertSame((string) $value, (string) $row[$column], $column);
        }
        $this->assertSame([], $this->logged);
    }

    // OpenAI-compatible profile at OpenRouter: the vendor comes from the base URL, not the provider type.
    public function testVendorIsResolvedFromTheBaseUrl(): void
    {
        $this->dispatch($this->payload(['provider_type' => 'openai', 'base_url' => 'https://openrouter.ai', 'model' => 'x', 'requested_model' => 'x']));
        $this->dispatch($this->payload(['provider_type' => 'ollama', 'base_url' => 'http://192.168.1.5:11434', 'model' => 'llama3.2', 'requested_model' => 'llama3.2']));

        $rows = $this->calls();
        $this->assertSame(['openrouter', 'ollama-local'], array_column($rows, 'vendor'));
        $this->assertSame(['openai', 'ollama'], array_column($rows, 'provider'));
        $this->assertSame(['unpriced', 'local'], array_column($rows, 'priced'));
        $this->assertNull($rows[0]['value_micro_usd'], 'unknown rate is unpriced, never free');
        $this->assertSame('0', (string) $rows[1]['value_micro_usd']);
        $this->assertNull($rows[0]['rate_id']);
        $this->assertNull($rows[0]['rate_match']);
    }

    public function testContextRowsAreWritten(): void
    {
        $this->dispatch($this->payload(['context' => ['instructions' => 512, 'tools' => 300, 'history' => 2048]]));

        $callId = (int) $this->calls()[0]['id'];
        $rows = $this->pdo()->query('SELECT call_id, category, est_tokens FROM purser_context ORDER BY category')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame(
            [['history', '2048'], ['instructions', '512'], ['tools', '300']],
            array_map(static fn ($r) => [$r['category'], (string) $r['est_tokens']], $rows),
        );
        $this->assertSame([(string) $callId], array_values(array_unique(array_map('strval', array_column($rows, 'call_id')))));
    }

    // Malformed context entries are dropped, the call is still recorded.
    public function testMalformedContextIsSkipped(): void
    {
        $this->dispatch($this->payload(['context' => ['message' => 40, 'Bad Key' => 5, 'negative' => -1, 'text' => 'SECRET', 0 => 7]]));

        $this->assertCount(1, $this->calls());
        $this->assertSame(['message'], $this->pdo()->query('SELECT category FROM purser_context')->fetchAll(PDO::FETCH_COLUMN));
    }

    // A stream stopped halfway reports once with failed=true and whatever usage arrived.
    public function testIncompleteUsageIsStoredNotDropped(): void
    {
        $this->addSonnetRate();
        $this->dispatch($this->payload([
            'failed' => true, 'usage_complete' => false, 'input' => null, 'cache_read' => null, 'cache_write' => null,
            'output' => null, 'reasoning' => null, 'response_id' => null, 'model' => null, 'operation' => 'stream',
        ]));

        $rows = $this->calls();
        $this->assertCount(1, $rows);
        $this->assertSame('failed', $rows[0]['outcome']);
        $this->assertSame('0', (string) $rows[0]['usage_complete']);
        foreach (['input', 'cache_read', 'cache_write', 'output', 'reasoning', 'model', 'response_id', 'value_micro_usd'] as $column) {
            $this->assertNull($rows[0][$column], $column);
        }
        $this->assertSame('unpriced', $rows[0]['priced']);
    }

    public function testStructuredStreamIsAnOrdinaryOperation(): void
    {
        $this->addSonnetRate();
        $this->dispatch($this->payload(['operation' => 'structured']));
        $this->dispatch($this->payload(['operation' => 'structured_stream']));

        $rows = $this->calls();
        $this->assertSame(['structured', 'structured_stream'], array_column($rows, 'operation'));
        $this->assertSame($rows[0]['value_micro_usd'], $rows[1]['value_micro_usd']);
        $this->assertSame(['priced', 'priced'], array_column($rows, 'priced'));
    }

    // Accounting never fails an AI call: the subscriber logs the exception class and returns.
    public function testSubscriberSwallowsInsertFailure(): void
    {
        $this->pdo()->exec('DROP TABLE purser_context');
        $this->pdo()->exec('DROP TABLE purser_calls');

        $this->dispatch($this->payload(['context' => ['message' => 1]]));

        $this->assertCount(1, $this->logged);
        $this->assertMatchesRegularExpression('/^error: \[Purser\] usage not recorded: [A-Za-z\\\\]+$/', $this->logged[0]);
        $this->assertStringNotContainsString('purser_calls', $this->logged[0], 'only the class: no SQL, no values');
    }

    // Another plugin dispatching a plain event under the same name never breaks the caller.
    public function testAnEventWithoutAPayloadIsIgnored(): void
    {
        $this->container['dispatcher']->dispatch(new \Symfony\Contracts\EventDispatcher\Event(), 'aiconnector.usage');

        $this->assertSame([], $this->calls());
    }

    // A context insert that fails takes the call row with it: never a call without its context, never half a record.
    public function testCallAndContextAreOneTransaction(): void
    {
        $this->pdo()->exec('DROP TABLE purser_context');

        $this->dispatch($this->payload(['context' => ['message' => 1]]));

        $this->assertCount(1, $this->logged);
        $this->assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM purser_calls')->fetchColumn());
    }

    public function testNoContentColumns(): void
    {
        $this->dispatch($this->payload());
        $columns = array_keys($this->calls()[0]);
        foreach (['prompt', 'content', 'text', 'messages'] as $forbidden) {
            $this->assertEmpty(array_filter($columns, static fn ($c) => str_contains($c, $forbidden)), $forbidden);
        }
        foreach ($this->calls()[0] as $column => $value) {
            $this->assertStringNotContainsString('SECRET', (string) $value, $column);
        }
    }

    // Strict MariaDB and Postgres refuse an over-long string, and the subscriber would swallow that: the call lost.
    public function testOverLongStringsAreTruncatedToTheirColumns(): void
    {
        $long = str_repeat('é', 300);
        $id = $this->container['purserCallModel']->record($this->payload([
            'model' => $long, 'requested_model' => $long, 'request_id' => $long, 'response_id' => $long,
            'profile_id' => $long, 'operation' => $long, 'provider_type' => $long, 'plugin' => $long, 'feature' => $long,
        ]));

        $row = $this->pdo()->query('SELECT * FROM purser_calls WHERE id = '.$id)->fetch(PDO::FETCH_ASSOC);
        $widths = ['model' => 191, 'requested_model' => 191, 'request_id' => 255, 'response_id' => 255,
            'profile_id' => 64, 'operation' => 32, 'provider' => 32];
        foreach ($widths as $column => $width) {
            $this->assertSame(str_repeat('é', $width), $row[$column], $column);
        }
        $this->assertSame(['unattributed', null], [$row['plugin'], $row['feature']], 'not AiConnector ids');
    }

    // plugin and feature are stored only in AiConnector's own shapes, so no stored value has a space: MariaDB's
    // utf8mb4_bin ignores trailing spaces when it compares and groups.
    public function testPluginAndFeatureOutsideAiConnectorsPatternsAreNotStored(): void
    {
        $cases = [
            [['plugin' => 'TimeReport ', 'feature' => 'timereport.summary '], ['unattributed', null]],
            [['plugin' => 'Time Report', 'feature' => 'Timereport.summary'], ['unattributed', null]],
            [['plugin' => str_repeat('a', 65), 'feature' => str_repeat('a', 65)], ['unattributed', null]],
            [['plugin' => "TimeReport\n", 'feature' => "timereport.summary\n"], ['unattributed', null]],
            [['plugin' => 'Time_Report9', 'feature' => '9time-report.summary_x'], ['Time_Report9', '9time-report.summary_x']],
            [['plugin' => str_repeat('a', 64), 'feature' => str_repeat('a', 64)], [str_repeat('a', 64), str_repeat('a', 64)]],
        ];
        foreach ($cases as [$attribution, $expected]) {
            $id = $this->container['purserCallModel']->record($this->payload($attribution));
            $row = $this->pdo()->query('SELECT plugin, feature FROM purser_calls WHERE id = '.$id)->fetch(PDO::FETCH_ASSOC);
            $this->assertSame($expected, [$row['plugin'], $row['feature']], json_encode($attribution));
        }
    }

    // record() commits and rolls back on its own connection, and any SQL error rolls the whole connection back:
    // inside a caller's transaction it would commit or erase the caller's work. It refuses before any query.
    // Mutation that fails it: removing the inTransaction() guard.
    public function testRecordRefusesToRunInsideACallersTransaction(): void
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO users (username) VALUES ('caller')");

        $this->dispatch($this->payload());

        $this->assertTrue($pdo->inTransaction(), 'the caller still owns its transaction');
        $pdo->commit();
        $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM users WHERE username = 'caller'")->fetchColumn());
        $this->assertSame([], $this->calls());
        $this->assertSame(['error: [Purser] usage not recorded: LogicException'], $this->logged);
    }

    // The integer columns are 32-bit INT: a larger figure is stored as NULL ("not reported"), never an insert error.
    public function testIntegersAboveInt32AreStoredAsNull(): void
    {
        $max = 2147483647;
        $userId = (int) $this->container['userModel']->create(['username' => 'spender']);
        $fields = ['input', 'cache_read', 'cache_write', 'output', 'reasoning', 'duration_ms', 'project_id', 'task_id', 'run_id'];

        $this->dispatch($this->payload(array_fill_keys($fields, $max) + ['user_id' => $userId, 'context' => ['message' => $max]]));
        $this->dispatch($this->payload(array_fill_keys($fields, $max + 1) + ['user_id' => $max + 1, 'context' => ['message' => $max + 1, 'tools' => 3]]));

        [$fits, $over] = $this->calls();
        foreach ($fields as $field) {
            $this->assertSame((string) $max, (string) $fits[$field], $field);
            $this->assertNull($over[$field], $field);
        }
        $this->assertNull($over['user_id']);
        $context = $this->pdo()->query('SELECT call_id, category, est_tokens FROM purser_context ORDER BY call_id, category')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame(
            [[(string) $fits['id'], 'message', (string) $max], [(string) $over['id'], 'tools', '3']],
            array_map(static fn ($r) => [(string) $r['call_id'], $r['category'], (string) $r['est_tokens']], $context),
            'an over-large estimate is dropped (est_tokens is NOT NULL)',
        );
    }

    // As AiConnector caps it: the first 16 well-formed categories.
    public function testContextIsCappedAtSixteenEntries(): void
    {
        $context = [];
        foreach (range(1, 20) as $i) {
            $context['cat_'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)] = $i;
        }
        $this->dispatch($this->payload(['context' => $context]));

        $categories = $this->pdo()->query('SELECT category FROM purser_context ORDER BY category')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(array_slice(array_keys($context), 0, 16), $categories);
    }

    // A rate version that starts after the call never prices it.
    public function testAFutureRateLeavesTheCallUnpriced(): void
    {
        $this->container['purserRateModel']->add([
            'vendor' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'input' => '3.00', 'cache_read' => '0.30',
            'cache_write' => '3.75', 'output' => '15.00', 'effective_from' => time() + 3600, 'source_url' => 'https://www.anthropic.com/pricing',
        ]);

        $this->dispatch($this->payload());

        $row = $this->calls()[0];
        $this->assertSame('unpriced', $row['priced']);
        $this->assertNull($row['value_micro_usd']);
        $this->assertNull($row['rate_id']);
    }

    // A user removed since the call started is stored as NULL, not a foreign-key failure that loses the call.
    public function testUnknownUserIsStoredAsNull(): void
    {
        $this->dispatch($this->payload(['user_id' => 999999]));

        $this->assertCount(1, $this->calls());
        $this->assertNull($this->calls()[0]['user_id']);
    }

    public function testRecordReturnsTheCallId(): void
    {
        $id = $this->container['purserCallModel']->record($this->payload());
        $this->assertInstanceOf(CallModel::class, $this->container['purserCallModel']);
        $this->assertSame((string) $id, (string) $this->calls()[0]['id']);
    }

    // Degrade: Purser loads with AiConnector absent. It listens on the event name as a string and never
    // references an AiConnector class; only the probe names one, as a string.
    public function testPurserNeedsNoAiConnectorClass(): void
    {
        $this->assertTrue($this->container['dispatcher']->hasListeners('aiconnector.usage'));

        $root = realpath(__DIR__.'/..');
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = $file->getPathname();
            if ($file->getExtension() !== 'php' || str_starts_with($path, $root.'/Test/')) {
                continue;
            }
            $code = file_get_contents($path);
            if (str_ends_with($path, '/Model/AiConnectorProbe.php')) {
                // The probe names the registry in a string for class_exists(); its code still references nothing.
                $code = implode('', array_map(static fn ($t) => is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING ? "''" : (is_array($t) ? $t[1] : $t), token_get_all($code)));
            }
            $this->assertStringNotContainsString('Plugin\\AiConnector', $code, $path);
        }
    }
}
