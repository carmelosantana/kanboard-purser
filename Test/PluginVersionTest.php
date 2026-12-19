<?php

use Kanboard\Plugin\Purser\Plugin;
use KanboardTests\units\Base;

// Tag == plugin.json == getPluginVersion() == CHANGELOG: drift across them is the most common release defect.
class PluginVersionTest extends Base
{
    public function testVersionsAgree(): void
    {
        $root = __DIR__.'/..';
        $json = json_decode(file_get_contents($root.'/plugin.json'), true, 512, JSON_THROW_ON_ERROR);
        $plugin = new Plugin($this->container);

        $this->assertSame('1.1.0', $json['version']);
        $this->assertSame($json['version'], $plugin->getPluginVersion());
        $this->assertMatchesRegularExpression('/^## 1\.0\.0 — \d{4}-\d{2}-\d{2}$/m', (string) @file_get_contents($root.'/CHANGELOG.md'));
        $this->assertSame('Purser', $json['name']);
        $this->assertSame($json['name'], $plugin->getPluginName());
        $this->assertSame('>=1.2.47', $json['kanboard_version']);
        $this->assertSame($json['kanboard_version'], $plugin->getCompatibleVersion());
        $this->assertSame('>=8.4', $json['php_version']);
        $this->assertSame('MIT', $json['license']);
        $this->assertSame($json['license'], $plugin->getPluginLicense());
        $this->assertSame('Carmelo Santana', $json['author']);
        $this->assertSame($json['author'], $plugin->getPluginAuthor());
        $this->assertSame($json['description'], $plugin->getPluginDescription());
        $this->assertSame('https://github.com/carmelosantana/kanboard-purser', $json['homepage']);
        $this->assertSame($json['homepage'], $plugin->getPluginHomepage());
    }

    // ModMenu reads only an array of {plugin, min_version, reason} with bare versions; an object map is dropped silently.
    public function testRecommendsAiConnectorHarborAndMcpServer(): void
    {
        $json = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('requires', $json, 'Purser degrades without its dependencies');
        $this->assertSame([
            ['plugin' => 'AiConnector', 'min_version' => '1.7.0', 'reason' => "records Kanboard's own AI calls"],
            ['plugin' => 'Harbor', 'min_version' => '2.0.0', 'reason' => 'tokens and theme for the Purser pages'],
            ['plugin' => 'McpServer', 'min_version' => '0.7.0', 'reason' => 'lets agents read AI spending and set budgets'],
        ], $json['recommends']);
    }

    // Kills: a release that skips the tests, ships docs/, or runs an unpinned shared workflow.
    public function testWorkflowsComeFromThePinnedHarness(): void
    {
        $root = __DIR__.'/..';
        $release = (string) @file_get_contents($root.'/.github/workflows/release.yml');
        $test = (string) @file_get_contents($root.'/.github/workflows/test.yml');
        $this->assertMatchesRegularExpression('#uses: carmelosantana/kanboard-plugin-ci/\.github/workflows/plugin-release\.yml@[0-9a-f]{40}\b#', $release);
        $this->assertMatchesRegularExpression('/^\s*ship-docs:\s*false\s*$/m', $release);
        $this->assertStringContainsString('needs: test', $release);
        $this->assertMatchesRegularExpression('#uses: carmelosantana/kanboard-plugin-ci/\.github/workflows/plugin-test\.yml@[0-9a-f]{40}\b#', $test);
    }
}
