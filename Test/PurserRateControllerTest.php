<?php

namespace Kanboard\Plugin\Purser\Test;

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Purser\Controller\PurserRateController;
use Kanboard\Plugin\Purser\Model\CallModel;
use Kanboard\Plugin\Purser\Model\RateModel;
use KanboardTests\units\Base;

/** Counts the importSeed() calls the page makes, and imports nothing. */
class RecordingRateModel extends RateModel
{
    /** @var list<?string> */
    public array $imports = [];

    public function importSeed(?string $path = null): int
    {
        $this->imports[] = $path;

        return 3;
    }
}

// The Rates page: every version listed, new versions added, none edited; seed import; Reprice unpriced.
class PurserRateControllerTest extends Base
{
    use PurserAdminRequests;

    private const C = 'PurserRateController';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurser();
    }

    /** @return array<string, string> a valid Rates form */
    private function form(array $overrides = []): array
    {
        return $overrides + [
            'vendor' => 'openai', 'model' => 'gpt-4o', 'input' => '2.50', 'cache_read' => '1.25', 'cache_write' => '0',
            'output' => '10.00', 'threshold_tokens' => '', 'input_above' => '', 'output_above' => '',
            'cache_read_above' => '', 'effective_from' => '2026-11-01', 'source_url' => 'https://openai.com/api/pricing/', 'verified_at' => '2026-11-28',
        ];
    }

    private function addRate(array $overrides = []): int
    {
        return (new RateModel($this->container))->add($this->form($overrides + ['threshold_tokens' => null, 'input_above' => null, 'output_above' => null, 'cache_read_above' => null]));
    }

    public function testAnAdminSeesEveryVersion(): void
    {
        $this->addRate();
        $this->addRate(['input' => '3.00', 'effective_from' => '2026-12-01']);
        $this->addRate(['vendor' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'source_url' => 'https://www.anthropic.com/pricing']);

        $this->send(self::C, 'index');
        $this->assertSame(200, $this->status);
        $this->assertSame(3.0, $this->xpath()->evaluate('count(//table[@data-purser-rates]//tr[@data-rate])'));
        $this->assertSame(2.0, $this->xpath()->evaluate('count(//tr[@data-rate][@data-model="gpt-4o"])'));
        $this->assertSame('3.00', $this->text('//tr[@data-rate][@data-effective="2026-12-01"]/td[@data-col="input"]'));
        $this->assertSame(1.0, $this->xpath()->evaluate('count(//form[@data-purser-rate-form]//input[@name="csrf_token"])'));
    }

    /** @return iterable<string, array{string, string, ?array}> */
    public static function actions(): iterable
    {
        yield 'index' => ['index', null];
        yield 'save' => ['save', ['vendor' => 'openai', 'model' => 'gpt-4o', 'input' => '1', 'cache_read' => '1', 'cache_write' => '1', 'output' => '1', 'effective_from' => '2026-11-01', 'source_url' => 'https://openai.com/']];
        yield 'import' => ['import', []];
        yield 'reprice' => ['reprice', []];
    }

    /**
     * @dataProvider actions
     * @param array<string, string>|null $post
     */
    public function testNonAdminsAreForbidden(string $action, ?array $post): void
    {
        foreach ([Role::APP_USER, Role::APP_MANAGER] as $role) {
            $this->loginAsRole($role);
            $this->send(self::C, $action, $post);
            $this->assertSame(403, $this->status, $role);
            $this->assertSame([], $this->rows('purser_rates'), $role);
        }
    }

    public function testSavingAddsANewVersionAndNeverEditsOne(): void
    {
        $this->send(self::C, 'save', $this->form());
        $this->assertSame(302, $this->status);
        $first = $this->rows('purser_rates');
        $this->assertCount(1, $first);
        $this->assertSame('2.50', $first[0]['input']);
        $this->assertNull($first[0]['threshold_tokens'], 'blank optional fields are stored as null');

        $this->send(self::C, 'save', $this->form(['input' => '3.00', 'effective_from' => '2026-12-01']));
        $after = $this->rows('purser_rates');
        $this->assertCount(2, $after);
        $this->assertSame($first[0], $after[0], 'the first version is unchanged');
        $this->assertSame('3.00', $after[1]['input']);

        $methods = array_map('strtolower', get_class_methods(PurserRateController::class));
        foreach (['update', 'edit', 'remove', 'delete'] as $verb) {
            $this->assertEmpty(array_filter($methods, static fn ($m) => str_contains($m, $verb)), "no $verb action");
        }
    }

    public function testLongContextRatesAreSaved(): void
    {
        $this->send(self::C, 'save', $this->form(['threshold_tokens' => '200000', 'input_above' => '5.00', 'output_above' => '20.00']));
        $this->assertSame(302, $this->status);
        $row = $this->rows('purser_rates')[0];
        $this->assertSame([200000, '5.00', '20.00'], [(int) $row['threshold_tokens'], $row['input_above'], $row['output_above']]);
        $this->assertNull($row['cache_read_above'], 'a blank cache read above threshold is stored as null');
    }

    // The optional fourth long-context rate is saved and listed beside the others.
    public function testCacheReadAboveIsSavedAndListed(): void
    {
        $this->send(self::C, 'save', $this->form(['threshold_tokens' => '199999', 'input_above' => '2.50', 'output_above' => '5.00', 'cache_read_above' => '0.40']));
        $this->assertSame(302, $this->status);
        $this->assertSame('0.40', $this->rows('purser_rates')[0]['cache_read_above']);

        $this->send(self::C, 'index');
        $cell = $this->text('//tr[@data-rate]/td[@data-col="long-context"]');
        $this->assertStringContainsString('2.50 in, 5.00 out, 0.40 cache read', $cell);
        $this->assertSame('', $this->text('//input[@name="cache_read_above"]/@value'), 'the form offers the field');
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function invalidRates(): iterable
    {
        // RateModel's column names are shown as the form's labels.
        yield 'not a decimal' => [['input' => '2,50'], 'Input must be a decimal string'];
        yield 'cache read not a decimal' => [['cache_read' => 'x'], 'Cache read must be a decimal string'];
        yield 'above rate not a decimal' => [['threshold_tokens' => '200000', 'input_above' => 'x', 'output_above' => '20'], 'Input above threshold must be a decimal string'];
        yield 'unknown vendor' => [['vendor' => 'acme'], 'Vendor must be a known vendor id'];
        yield 'no model' => [['model' => ''], 'Model must be a non-empty'];
        yield 'no source' => [['source_url' => ''], 'Source URL must be a non-empty'];
        yield 'not a date' => [['effective_from' => '11/01/2026'], 'Effective from must be'];
        yield 'verified not a date' => [['verified_at' => 'today'], 'Verified on must be'];
        yield 'half a long-context rate' => [['threshold_tokens' => '200000'], 'Long-context threshold, Input above threshold and Output above threshold are all set or all null'];
        yield 'cache read above not a decimal' => [['threshold_tokens' => '200000', 'input_above' => '5', 'output_above' => '20', 'cache_read_above' => 'x'], 'Cache read above threshold must be a decimal string'];
        yield 'cache read above without a threshold' => [['cache_read_above' => '0.40'], 'Cache read above threshold must be null unless the long-context threshold and rates are set'];
        yield 'threshold not a number' => [['threshold_tokens' => '2e5', 'input_above' => '5', 'output_above' => '20'], 'Long-context threshold must be a positive integer'];
        yield 'threshold of a billion tokens' => [['threshold_tokens' => '1000000000', 'input_above' => '5', 'output_above' => '20'], 'Long-context threshold must be a positive integer'];
    }

    /**
     * @dataProvider invalidRates
     * @param array<string, string> $overrides
     */
    public function testAnInvalidRateIsShownNotSaved(array $overrides, string $message): void
    {
        $this->send(self::C, 'save', $this->form($overrides));
        $this->assertSame(400, $this->status);
        $this->assertStringContainsString($message, $this->text('//*[@data-purser-error]'));
        $this->assertSame([], $this->rows('purser_rates'));
        $this->assertSame($overrides['model'] ?? 'gpt-4o', $this->text('//input[@name="model"]/@value'), 'the form keeps what was typed');
    }

    public function testADuplicateVersionIsShownNotSaved(): void
    {
        $this->addRate();
        $before = $this->rows('purser_rates');

        $this->send(self::C, 'save', $this->form(['input' => '9.99']));
        $this->assertSame(400, $this->status);
        $this->assertStringContainsString('already exists', $this->text('//*[@data-purser-error]'));
        $this->assertSame($before, $this->rows('purser_rates'));
    }

    /** @return iterable<string, array{string|false}> */
    public static function badTokens(): iterable
    {
        yield 'no token' => [false];
        yield 'wrong token' => ['not-the-token'];
    }

    /**
     * Every POST checks the CSRF token, and a refused POST changes nothing.
     *
     * @dataProvider badTokens
     */
    public function testAPostWithoutAValidTokenChangesNothing(string|false $token): void
    {
        $this->addRate(['model' => 'gpt-5', 'effective_from' => '2026-01-01']);
        $this->insertUnpricedCall();
        $rates = new RecordingRateModel($this->container);
        $this->container['purserRateModel'] = static fn () => $rates;
        $rates_before = $this->rows('purser_rates');
        $calls_before = $this->rows('purser_calls');

        foreach (['save' => $this->form(), 'import' => [], 'reprice' => []] as $action => $post) {
            $this->send(self::C, $action, $post, $token);
            $this->assertSame(403, $this->status, $action);
        }
        $this->assertSame([], $rates->imports);
        $this->assertSame($rates_before, $this->rows('purser_rates'));
        $this->assertSame($calls_before, $this->rows('purser_calls'));
    }

    public function testImportSeedRatesCallsImportSeed(): void
    {
        $rates = new RecordingRateModel($this->container);
        $this->container['purserRateModel'] = static fn () => $rates;

        $this->send(self::C, 'import', []);
        $this->assertSame(302, $this->status);
        $this->assertSame([null], $rates->imports, 'the shipped seed file');
        $this->assertStringContainsString('3', $this->flashed('success'));
    }

    public function testImportingTheShippedSeedWorks(): void
    {
        $this->send(self::C, 'import', []);
        $this->assertSame(302, $this->status);
        $this->assertSame(count(json_decode((string) file_get_contents(RateModel::SEED), true)), count($this->rows('purser_rates')));
    }

    public function testABrokenSeedIsReportedNotThrown(): void
    {
        $this->container['purserRateModel'] = fn () => new class($this->container) extends RateModel {
            public function importSeed(?string $path = null): int
            {
                throw new \InvalidArgumentException('Purser: a seed rate is not an object');
            }
        };

        $this->send(self::C, 'import', []);
        $this->assertSame(302, $this->status);
        $this->assertStringContainsString('a seed rate is not an object', $this->flashed('failure'));
    }

    private function insertUnpricedCall(): int
    {
        $id = $this->container['db']->table(CallModel::TABLE)->persist([
            'created_at' => strtotime('2026-11-10 12:00 UTC'), 'vendor' => 'openai', 'provider' => 'openai', 'requested_model' => 'gpt-5',
            'model' => 'gpt-5', 'operation' => 'chat', 'plugin' => 'AgentChat', 'outcome' => 'ok', 'usage_complete' => 1,
            'input' => 1000, 'output' => 100, 'value_micro_usd' => null, 'priced' => 'unpriced',
        ]);
        $this->assertNotFalse($id);

        return (int) $id;
    }

    public function testRepricePricesTheUnpricedCallsAndSaysHowMany(): void
    {
        $id = $this->insertUnpricedCall();
        $this->addRate(['model' => 'gpt-5', 'input' => '1.00', 'output' => '2.00', 'effective_from' => '2026-01-01']);

        $this->send(self::C, 'reprice', []);
        $this->assertSame(302, $this->status);
        $row = $this->rows('purser_calls')[0];
        $this->assertSame([(string) $id, 'priced', 1200], [(string) $row['id'], $row['priced'], (int) $row['value_micro_usd']]);
        $this->assertStringContainsString('1', $this->flashed('success'));
    }

    public function testAFailedRepriceIsReportedNotThrown(): void
    {
        $this->container['purserCallModel'] = fn () => new class($this->container) extends CallModel {
            public function repriceUnpriced(): int
            {
                throw new \RuntimeException('Purser: an unpriced call was not repriced');
            }
        };

        $this->send(self::C, 'reprice', []);
        $this->assertSame(302, $this->status);
        $this->assertStringContainsString('an unpriced call was not repriced', $this->flashed('failure'));
        $this->assertSame('', $this->flashed('success'));
    }

    public function testThePageCarriesNoInlineScript(): void
    {
        $this->send(self::C, 'index');
        $this->assertSame(0.0, $this->xpath()->evaluate('count(//script[not(@src)])'));
        $this->assertSame(0.0, $this->xpath()->evaluate('count(//*[@*[starts-with(name(), "on")]])'));
        foreach (['import', 'reprice'] as $action) {
            $this->assertSame(1.0, $this->xpath()->evaluate('count(//form[contains(@action, "'.$action.'")][@method="post"]//input[@name="csrf_token"])'), $action);
        }
    }

    public function testStoredStringsAreEscaped(): void
    {
        $xss = '"><img src=x onerror=alert(1)>';
        $this->addRate(['model' => 'm'.$xss, 'source_url' => 'https://openai.com/'.$xss]);

        $this->send(self::C, 'index');
        $this->assertStringNotContainsString('<img src=x', $this->html);
    }
}
