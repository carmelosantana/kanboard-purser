<?php

namespace Kanboard\Plugin\Purser\Test;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use Kanboard\Core\Controller\Runner;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\Loader;
use Kanboard\Core\Security\Role;
use Kanboard\Middleware\ApplicationAuthorizationMiddleware;
use Kanboard\Plugin\Purser\Model\AiConnectorProbe;
use Kanboard\Plugin\Purser\Model\LedgerQuery;
use Kanboard\Plugin\Purser\Plugin;
use KanboardTests\units\Base;

/** Records every filter the panel hands the ledger, then answers as the real one does. */
class RecordingLedger extends LedgerQuery
{
    /** @var list<array{0: string, 1: array<string, mixed>, 2?: mixed}> */
    public array $calls = [];

    public function totals(array $filter): array
    {
        $this->calls[] = ['totals', $filter];

        return parent::totals($filter);
    }

    public function daily(array $filter, int $days = 90, ?int $now = null): array
    {
        $this->calls[] = ['daily', $filter, $days];

        return parent::daily($filter, $days, $now);
    }

    public function by(string $dimension, array $filter): array
    {
        $this->calls[] = ['by:'.$dimension, $filter];

        return parent::by($dimension, $filter);
    }

    public function context(array $filter): array
    {
        $this->calls[] = ['context', $filter];

        return parent::context($filter);
    }
}

/** An AiConnector older than 1.7.0: a ProviderRegistry with no USAGE_EVENT. */
class RegistryWithoutUsageEvent
{
}

class RegistryWithUsageEvent
{
    public const USAGE_EVENT = 'aiconnector.usage';
}

// The admin panel: month-to-date cards, a daily chart, tables per dimension, filters and the degrade note.
class PurserControllerTest extends Base
{
    private const TZ = 'America/New_York';

    private Plugin $plugin;
    private int $status;
    private string $html;
    private RecordingLedger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        (new Loader($this->container))->loadSchema('Purser');
        $this->container['configModel']->save(['application_timezone' => self::TZ]);
        $this->container['memoryCache']->flush();

        $this->plugin = new Plugin($this->container);
        $this->plugin->initialize();
        $this->ledger = new RecordingLedger($this->container);
        $this->container['purserLedgerQuery'] = fn () => $this->ledger;
        $this->probe(RegistryWithUsageEvent::class);

        $_SESSION['user'] = $this->container['userModel']->getById(1);
        $response = $this->createMock(Response::class);
        $response->method('html')->willReturnCallback(function ($html, $status = 200): void {
            $this->html = $html;
            $this->status = $status;
        });
        $this->container['response'] = $response;
    }

    private function probe(string $registry): void
    {
        $this->container['purserAiConnectorProbe'] = static fn () => new AiConnectorProbe($registry);
    }

    /** @param array<string, string> $query */
    private function request(array $query = []): void
    {
        $this->html = '';
        $this->status = 0;
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/index.php', 'SCRIPT_NAME' => '/index.php',
        ], $query + ['plugin' => 'Purser', 'controller' => 'PurserController', 'action' => 'index']);
        $this->container['router']->dispatch();

        // The real application ACL and 403 handling, from an authenticated session.
        $plugin = $this->plugin;
        $runner = new class($this->container) extends Runner {
            protected function executeMiddleware(): void
            {
                (new ApplicationAuthorizationMiddleware($this->container))->execute();
            }
        };
        $plugin->onStartup();
        $runner->execute();
    }

    private function xpath(): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML($this->html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }

    private function text(string $query): string
    {
        return trim(preg_replace('/\s+/', ' ', $this->xpath()->evaluate('string('.$query.')')));
    }

    /** @param array<string, mixed> $row */
    private function call(array $row = []): void
    {
        $this->assertNotFalse($this->container['db']->table('purser_calls')->persist($row + [
            'created_at' => time(), 'vendor' => 'anthropic', 'provider' => 'anthropic', 'requested_model' => 'claude-sonnet-5-5',
            'model' => 'claude-sonnet-5-5', 'operation' => 'structured', 'plugin' => 'TimeReport', 'feature' => 'timereport.summary',
            'outcome' => 'ok', 'usage_complete' => 1, 'input' => 1000, 'output' => 100, 'value_micro_usd' => 1_500_000, 'priced' => 'priced',
        ]));
    }

    private function seed(): void
    {
        $this->call();
        $this->call(['feature' => 'timereport.row_summary', 'value_micro_usd' => 250_000, 'input' => 400, 'output' => 40]);
        $this->call(['vendor' => 'openrouter', 'provider' => 'openai', 'model' => 'mystery', 'plugin' => 'Kensho',
            'feature' => 'kensho.reflect', 'value_micro_usd' => null, 'priced' => 'unpriced', 'input' => 10, 'output' => 5]);
        $this->call(['vendor' => 'ollama-local', 'provider' => 'ollama', 'model' => 'llama3.2', 'plugin' => 'AgentChat',
            'feature' => 'agentchat.reply', 'value_micro_usd' => 0, 'priced' => 'local', 'input' => 20, 'output' => 2]);
    }

    private function monthStart(): int
    {
        return (new DateTimeImmutable('now', new DateTimeZone(self::TZ)))->modify('first day of this month')->setTime(0, 0)->getTimestamp();
    }

    private function midnight(string $date): int
    {
        return (new DateTimeImmutable($date.' 00:00', new DateTimeZone(self::TZ)))->getTimestamp();
    }

    public function testAnAdminGetsThePanel(): void
    {
        $this->request();
        $this->assertSame(200, $this->status);
        $this->assertSame('Purser', $this->text('//h2'));
    }

    /** @return iterable<string, array{string}> */
    public static function nonAdminRoles(): iterable
    {
        yield 'user' => [Role::APP_USER];
        yield 'manager' => [Role::APP_MANAGER];
    }

    /** @dataProvider nonAdminRoles */
    public function testANonAdminIsForbidden(string $role): void
    {
        $this->seed();
        $id = $this->container['userModel']->create(['username' => 'someone', 'role' => $role]);
        $_SESSION['user'] = $this->container['userModel']->getById($id);

        $this->request();
        $this->assertSame(403, $this->status);
        $this->assertStringNotContainsString('timereport.summary', $this->html);
    }

    public function testCardsShowMonthToDate(): void
    {
        $this->seed();
        $this->call(['created_at' => $this->monthStart() - 1, 'value_micro_usd' => 9_000_000]);
        $this->assertNotFalse($this->container['db']->table('purser_budgets')->persist(['scope' => 'all', 'monthly_limit_micro_usd' => 2_000_000]));

        $this->request();
        $this->assertSame(200, $this->status);
        $this->assertSame('$1.75', $this->text('//*[@data-card="value"]/strong'));
        $this->assertSame('4', $this->text('//*[@data-card="calls"]/strong'));
        $this->assertSame('1,577', $this->text('//*[@data-card="tokens"]/strong'));
        $this->assertSame('1', $this->text('//*[@data-card="unpriced"]/strong'));
        $this->assertSame('$0.25', $this->text('//*[@data-card="budget-all"]/strong'));
        $this->assertSame('warn80', $this->text('//*[@data-card="budget-all"]/@data-level'));
        $totals = array_values(array_filter($this->ledger->calls, static fn (array $call): bool => $call[0] === 'totals'));
        $this->assertSame($this->monthStart(), $totals[0][1]['from'] ?? null, 'the cards are month to date');
    }

    public function testNoBudgetSaysSo(): void
    {
        $this->request();
        $this->assertStringContainsString('No budget set', $this->text('//*[@data-card="budget"]'));
    }

    public function testTablesCoverEveryDimensionAndPluginsListTheirFeatures(): void
    {
        $this->seed();
        $this->request();

        foreach (['vendor', 'model', 'plugin', 'project', 'user'] as $dimension) {
            $this->assertSame(1.0, $this->xpath()->evaluate('count(//table[@data-dimension="'.$dimension.'"])'), $dimension);
        }
        $plugin = '//table[@data-dimension="plugin"]';
        $this->assertSame('TimeReport', $this->text($plugin.'//tr[@data-plugin="TimeReport"]/th'));
        $this->assertSame(
            ['timereport.summary', 'timereport.row_summary'],
            array_map(static fn ($node) => trim($node->textContent), iterator_to_array($this->xpath()->query($plugin.'//tr[@data-feature-of="TimeReport"]/th'))),
        );
        $this->assertSame('kensho.reflect', $this->text($plugin.'//tr[@data-feature-of="Kensho"]/th'));
        $this->assertSame('$1.75', $this->text('//table[@data-dimension="model"]//tr[@data-key="claude-sonnet-5-5"]/td[@data-col="value"]'));
    }

    public function testUnpricedIsACountAndLocalIsLocal(): void
    {
        $this->seed();
        $this->request();

        $openrouter = $this->text('//table[@data-dimension="vendor"]//tr[@data-key="openrouter"]/td[@data-col="value"]');
        $this->assertSame('1 unpriced', $openrouter);
        $this->assertStringNotContainsString('$0', $openrouter);
        $this->assertSame('local ($0)', $this->text('//table[@data-dimension="vendor"]//tr[@data-key="ollama-local"]/td[@data-col="value"]'));
        $this->assertSame('local ($0)', $this->text('//table[@data-dimension="model"]//tr[@data-key="llama3.2"]/td[@data-col="value"]'));
        $this->assertSame('1 unpriced', $this->text('//table[@data-dimension="plugin"]//tr[@data-plugin="Kensho"]/td[@data-col="value"]'));
    }

    public function testOnlyLocalCallsReadLocalEverywhere(): void
    {
        $project = $this->container['projectModel']->create(['name' => 'Offline']);
        $local = ['vendor' => 'ollama-local', 'provider' => 'ollama', 'model' => 'llama3.2', 'plugin' => 'AgentChat',
            'feature' => 'agentchat.reply', 'value_micro_usd' => 0, 'priced' => 'local', 'project_id' => $project, 'user_id' => 1];
        $this->call($local);
        $this->call($local);
        $this->request();

        $this->assertSame('local ($0)', $this->text('//*[@data-card="value"]/strong'));
        $rows = [
            'vendor' => '//tr[@data-key="ollama-local"]', 'model' => '//tr[@data-key="llama3.2"]',
            'plugin' => '//tr[@data-plugin="AgentChat"]', 'project' => '//tr[@data-key="'.$project.'"]', 'user' => '//tr[@data-key="1"]',
        ];
        foreach ($rows as $dimension => $row) {
            $this->assertSame('local ($0)', $this->text('//table[@data-dimension="'.$dimension.'"]'.$row.'/td[@data-col="value"]'), $dimension);
        }
        $this->assertSame('local ($0)', $this->text('//tr[@data-feature-of="AgentChat"]/td[@data-col="value"]'), 'feature');
    }

    public function testMixedRowsShowMoneyOrLocalBesideTheUnpricedCount(): void
    {
        $this->call(['plugin' => 'AgentChat', 'feature' => 'agentchat.reply', 'vendor' => 'ollama-local', 'value_micro_usd' => 0, 'priced' => 'local']);
        $this->call(['plugin' => 'AgentChat', 'feature' => 'agentchat.reply', 'vendor' => 'openrouter', 'value_micro_usd' => null, 'priced' => 'unpriced']);
        $this->call(['plugin' => 'Kensho', 'feature' => 'kensho.reflect', 'vendor' => 'ollama-local', 'value_micro_usd' => 0, 'priced' => 'local']);
        $this->call(['plugin' => 'Kensho', 'feature' => 'kensho.reflect', 'value_micro_usd' => 20_000]);
        $this->request();

        $this->assertSame('local ($0) 1 unpriced', $this->text('//tr[@data-plugin="AgentChat"]/td[@data-col="value"]'));
        $this->assertSame('$0.02', $this->text('//tr[@data-plugin="Kensho"]/td[@data-col="value"]'));
    }

    public function testFiltersArePassedToTheLedger(): void
    {
        $this->seed();
        $this->request(['from' => '2026-11-01', 'to' => '2026-11-07', 'vendor' => 'anthropic', 'ai_plugin' => 'TimeReport', 'feature' => 'timereport.summary']);
        $this->assertSame(200, $this->status);

        $filter = ['from' => $this->midnight('2026-11-01'), 'to' => $this->midnight('2026-11-08'),
            'vendor' => 'anthropic', 'plugin' => 'TimeReport', 'feature' => 'timereport.summary'];
        $seen = [];
        foreach ($this->ledger->calls as $call) {
            if ($call[1] === $filter) {
                $seen[] = $call[0];
            }
        }
        foreach (['by:vendor', 'by:model', 'by:plugin', 'by:feature', 'by:project', 'by:user', 'context', 'daily'] as $query) {
            $this->assertContains($query, $seen, $query.' gets the filter');
        }
        $this->assertSame(7, $this->daily()[2], 'the chart spans the range');
        $this->assertSame('2026-11-01', $this->text('//input[@name="from"]/@value'));
        $this->assertSame('anthropic', $this->text('//select[@name="vendor"]/option[@selected]/@value'));
        $this->assertSame('TimeReport', $this->text('//select[@name="ai_plugin"]/option[@selected]/@value'));
    }

    /** @return array{0: string, 1: array<string, mixed>, 2: int} */
    private function daily(): array
    {
        foreach ($this->ledger->calls as $call) {
            if ($call[0] === 'daily') {
                return $call;
            }
        }
        $this->fail('daily() was not called');
    }

    /** @return iterable<string, array{array<string, string>, int, array<string, mixed>}> */
    public static function ranges(): iterable
    {
        yield 'no range: 90 days' => [[], 90, []];
        yield 'over a year: capped' => [['from' => '2024-01-01', 'to' => '2026-11-07'], 366, ['from' => '2024-01-01', 'to' => '2026-11-08']];
        yield 'only to: 90 days' => [['to' => '2026-11-07'], 90, ['to' => '2026-11-08']];
        yield 'one day' => [['from' => '2026-11-07', 'to' => '2026-11-07'], 1, ['from' => '2026-11-07', 'to' => '2026-11-08']];
        yield 'not a date: ignored' => [['from' => '11/01/2026', 'to' => '2026-02-30', 'vendor' => ''], 90, []];
        yield 'backwards: swapped' => [['from' => '2026-11-07', 'to' => '2026-11-01'], 7, ['from' => '2026-11-01', 'to' => '2026-11-08']];
    }

    /**
     * @dataProvider ranges
     * @param array<string, string> $query
     * @param array<string, string> $dates
     */
    public function testTheChartWindowFollowsTheRange(array $query, int $days, array $dates): void
    {
        $this->request($query);
        $this->assertSame(200, $this->status);
        [, $filter, $actual] = $this->daily();
        $this->assertSame($days, $actual);
        $this->assertSame(array_map(fn (string $date): int => $this->midnight($date), $dates), $filter);
    }

    public function testABackwardsRangeIsShownSwapped(): void
    {
        $this->request(['from' => '2026-11-07', 'to' => '2026-11-01']);
        $this->assertSame('2026-11-01', $this->text('//input[@name="from"]/@value'));
        $this->assertSame('2026-11-07', $this->text('//input[@name="to"]/@value'));
    }

    public function testTheChartStacksPricedSpendByVendor(): void
    {
        $this->seed();
        $this->call(['vendor' => 'openai', 'provider' => 'openai', 'model' => 'gpt-5', 'value_micro_usd' => 500_000]);
        $this->request();

        $today = (new DateTimeImmutable('now', new DateTimeZone(self::TZ)))->format('Y-m-d');
        $day = '//*[@data-purser-chart]//*[@data-date="'.$today.'"]';
        $this->assertSame('$2.25', $this->text($day.'/@data-total'));
        $this->assertSame(['anthropic', 'openai'], array_map(
            static fn ($node) => $node->value,
            iterator_to_array($this->xpath()->query($day.'//*[@data-vendor]/@data-vendor')),
        ));
        $this->assertSame(90.0, $this->xpath()->evaluate('count(//*[@data-purser-chart]//*[@data-date])'));
    }

    public function testChartDaysAreReachableByKeyboard(): void
    {
        $this->request();
        $this->assertSame(90.0, $this->xpath()->evaluate('count(//*[@data-purser-chart]//*[@data-date][@tabindex="0"][@aria-label])'));

        $js = (string) file_get_contents(__DIR__.'/../Assets/js/purser.js');
        $this->assertMatchesRegularExpression("/addEventListener\\('focusin'/", $js, 'focus updates the readout');
        $this->assertMatchesRegularExpression("/addEventListener\\('focusout'/", $js, 'leaving the chart resets it');
        $this->assertMatchesRegularExpression('/g:focus-visible/', (string) file_get_contents(__DIR__.'/../Assets/css/purser.css'));
    }

    public function testContextBreakdownCoversTheFilteredCalls(): void
    {
        $this->call();
        $id = (int) $this->container['db']->getLastId();
        $this->container['db']->table('purser_context')->insert(['call_id' => $id, 'category' => 'history', 'est_tokens' => 700]);
        $this->container['db']->table('purser_context')->insert(['call_id' => $id, 'category' => 'system', 'est_tokens' => 300]);
        $this->request();

        $this->assertSame('700', $this->text('//table[@data-purser-context]//tr[@data-key="history"]/td[@data-col="tokens"]'));
        $this->assertSame('30%', $this->text('//table[@data-purser-context]//tr[@data-key="system"]/td[@data-col="share"]'));
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function xssQueries(): iterable
    {
        yield 'unfiltered' => [[]];
        yield 'filtered on the payload' => [['vendor' => 'custom:'.self::XSS, 'ai_plugin' => self::XSS, 'feature' => self::XSS]];
    }

    private const XSS = '"><img src=x onerror=alert(1)>';

    /**
     * Every stored string reaches the page escaped. Rows go straight into the tables: CallModel would refuse these
     * plugin and feature ids, but the panel must not trust that it did.
     *
     * @dataProvider xssQueries
     * @param array<string, string> $query
     */
    public function testStoredStringsAreEscaped(array $query): void
    {
        $project = $this->container['projectModel']->create(['name' => self::XSS]);
        $user = $this->container['userModel']->create(['username' => 'xss', 'name' => self::XSS]);
        $this->call(['vendor' => 'custom:'.self::XSS, 'model' => self::XSS, 'requested_model' => self::XSS, 'plugin' => self::XSS,
            'feature' => self::XSS, 'project_id' => $project, 'user_id' => $user]);
        $id = (int) $this->container['db']->getLastId();
        $this->container['db']->table('purser_context')->insert(['call_id' => $id, 'category' => self::XSS, 'est_tokens' => 10]);
        $this->assertNotFalse($this->container['db']->table('purser_budgets')->persist(['scope' => 'custom:'.self::XSS, 'monthly_limit_micro_usd' => 10]));

        $this->request($query);
        $this->assertSame(200, $this->status);
        $this->assertStringNotContainsString('<img', $this->html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $this->html);
        foreach (['vendor', 'model', 'plugin', 'project', 'user'] as $dimension) {
            $this->assertStringContainsString(self::XSS, $this->text('//table[@data-dimension="'.$dimension.'"]//tbody'), $dimension);
        }
        $this->assertStringContainsString(self::XSS, $this->text('//table[@data-purser-context]//tbody'));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function connectors(): iterable
    {
        yield 'no AiConnector' => ['Kanboard\Plugin\Missing\Model\ProviderRegistry', true];
        yield 'AiConnector before 1.7.0' => [RegistryWithoutUsageEvent::class, true];
        yield 'AiConnector 1.7.0' => [RegistryWithUsageEvent::class, false];
    }

    /** @dataProvider connectors */
    public function testTheDegradeNote(string $registry, bool $note): void
    {
        $this->probe($registry);
        $this->request();
        $this->assertSame(200, $this->status);
        $this->assertSame($note, str_contains($this->html, 'AiConnector 1.7.0 or later records AI calls'));
    }

    public function testTheProbeDefaultsToAiConnectorsRegistry(): void
    {
        $this->assertSame('Kanboard\Plugin\AiConnector\Model\ProviderRegistry', AiConnectorProbe::REGISTRY);
        $this->assertFalse((new AiConnectorProbe('Kanboard\Plugin\Missing\Model\ProviderRegistry'))->recordsUsage());
    }

    public function testThePageHasNoInlineScript(): void
    {
        $this->seed();
        $this->request();
        $this->assertSame(200, $this->status);
        $this->assertSame(0, preg_match('/<script(?![^>]*\ssrc=)[^>]*>/i', $this->html), 'every <script> has a src');
        $this->assertSame(0, preg_match('/\son[a-z]+\s*=/i', $this->html), 'no inline event handlers');
        $panel = $this->panelHtml();
        $this->assertNotSame('', $panel);
        $this->assertSame(0, preg_match('/\sstyle\s*=/i', $panel), 'no inline styles in the panel');
    }

    private function panelHtml(): string
    {
        $panel = $this->xpath()->query('//*[@data-purser-panel]')->item(0);

        return $panel === null ? '' : $panel->ownerDocument->saveHTML($panel);
    }

    public function testAssetsKeepTheSuiteRules(): void
    {
        $root = __DIR__.'/..';
        $css = (string) file_get_contents($root.'/Assets/css/purser.css');
        $this->assertNotSame('', $css);
        $this->assertSame(0, preg_match('/#[0-9a-f]{3,8}\b/i', $css), 'no hex colour literals');
        $this->assertSame(0, preg_match('/(^|[\s,{}>+~])body\b/m', $css), 'no body theme selectors');
        $this->assertSame(0, preg_match('/createElement\(\s*[\'"]style|cssText|\.style\b|innerHTML/', (string) file_get_contents($root.'/Assets/js/purser.js')), 'no runtime CSS or HTML');

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/Template', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $template = (string) file_get_contents((string) $file);
            $this->assertSame(0, preg_match('/<script|\son[a-z]+\s*=|\sstyle\s*=/i', $template), (string) $file);
        }
    }

    public function testAssetsLoadOnlyOnPurserRoutes(): void
    {
        $css = 'plugins/Purser/Assets/css/purser.css';
        $js = 'plugins/Purser/Assets/js/purser.js';

        $this->request();
        $this->assertContains(['template' => $css], $this->container['hook']->getListeners('template:layout:css'));
        $this->assertContains(['template' => $js], $this->container['hook']->getListeners('template:layout:js'));
        $this->assertStringContainsString($css, $this->html);
        $this->assertStringContainsString($js, $this->html);
    }

    public function testAssetsStayOffOtherRoutes(): void
    {
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], ['controller' => 'DashboardController', 'action' => 'show']);
        $this->container['router']->dispatch();
        $this->plugin->onStartup();

        $this->assertSame([], $this->container['hook']->getListeners('template:layout:css'));
        $this->assertSame([], $this->container['hook']->getListeners('template:layout:js'));
    }

    public function testKitChartsModuleIsRequestedOnlyForPurser(): void
    {
        $modules = [];
        $this->container['hook']->merge('kit:modules', $modules, ['PurserController', 'Purser']);
        $this->assertSame(['charts'], $modules);
        $modules = [];
        $this->container['hook']->merge('kit:modules', $modules, ['PurserController', 'Other']);
        $this->assertSame([], $modules);
    }

    public function testTheHeaderLinkIsForAdminsOnly(): void
    {
        $render = fn (): string => $this->container['template']->render('Purser:header/dropdown', []);
        $this->assertStringContainsString('Purser', $render());

        $id = $this->container['userModel']->create(['username' => 'someone', 'role' => Role::APP_USER]);
        $_SESSION['user'] = $this->container['userModel']->getById($id);
        $this->container['memoryCache']->flush();
        $this->assertStringNotContainsString('Purser', $render());
        $this->assertContains(['template' => 'Purser:header/dropdown'], $this->container['hook']->getListeners('template:header:dropdown'));
    }
}
