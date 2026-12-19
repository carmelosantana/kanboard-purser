<?php

namespace Kanboard\Plugin\Purser;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Event\GenericEvent;
use Kanboard\Plugin\Purser\Helper\PurserHelper;
use Kanboard\Plugin\Purser\Model\AiConnectorProbe;
use Kanboard\Plugin\Purser\Model\BudgetModel;
use Kanboard\Plugin\Purser\Model\CallModel;
use Kanboard\Plugin\Purser\Model\LedgerQuery;
use Kanboard\Plugin\Purser\Model\McpSpending;
use Kanboard\Plugin\Purser\Model\RateModel;
use Kanboard\Plugin\Purser\Subscriber\UsageSubscriber;

class Plugin extends Base
{
    public function initialize(): void
    {
        $this->container['purserRateModel'] = static fn ($c) => new RateModel($c);
        $this->container['purserCallModel'] = static fn ($c) => new CallModel($c);
        $this->container['purserLedgerQuery'] = static fn ($c) => new LedgerQuery($c);
        $this->container['purserBudgetModel'] = static fn ($c) => new BudgetModel($c);
        $this->container['purserAiConnectorProbe'] = static fn () => new AiConnectorProbe();

        $container = $this->container;
        $this->dispatcher->addListener(UsageSubscriber::EVENT, static function ($event) use ($container): void {
            if ($event instanceof GenericEvent) {
                (new UsageSubscriber($container))->onUsage($event);
            }
        });

        // Controller short names are Purser-specific: the AccessMap keys rules by short name across every plugin.
        $this->applicationAccessMap->add('PurserController', '*', Role::APP_ADMIN);
        $this->applicationAccessMap->add('PurserRateController', '*', Role::APP_ADMIN);
        $this->applicationAccessMap->add('PurserBudgetController', '*', Role::APP_ADMIN);
        $this->route->addRoute('purser', 'PurserController', 'index', 'Purser');
        $this->route->addRoute('purser/rates', 'PurserRateController', 'index', 'Purser');
        $this->route->addRoute('purser/budgets', 'PurserBudgetController', 'index', 'Purser');
        $this->helper->register('purser', PurserHelper::class);
        $this->hook->on('template:header:dropdown', ['template' => 'Purser:header/dropdown']);
        // Harbor's stat tiles, on Purser's pages only.
        $this->hook->on('kit:modules', static fn (string $controller, ?string $plugin): array => strcasecmp((string) $plugin, 'Purser') === 0 ? ['charts'] : []);
    }

    /** CSS and JS load on Purser's own routes only (Harbor D9). */
    public function onStartup(): void
    {
        if (strcasecmp($this->router->getPlugin(), 'Purser') === 0) {
            $this->hook->on('template:layout:css', ['template' => 'plugins/Purser/Assets/css/purser.css']);
            $this->hook->on('template:layout:js', ['template' => 'plugins/Purser/Assets/js/purser.js']);
        }
    }

    /** Local handlers for mcp-tools.json, read by McpServer. */
    public function getMcpHandlers(): array
    {
        $spending = new McpSpending($this->container);

        return [
            'spendingSummary' => $spending->spendingSummary(...),
            'spendingBreakdown' => $spending->spendingBreakdown(...),
            'dailySpending' => $spending->dailySpending(...),
            'setBudget' => $spending->setBudget(...),
        ];
    }

    public function getPluginName(): string
    {
        return 'Purser';
    }

    public function getPluginVersion(): string
    {
        return '1.1.0';
    }

    public function getPluginAuthor(): string
    {
        return 'Carmelo Santana';
    }

    public function getPluginDescription(): string
    {
        return 'An admin ledger of the AI calls Kanboard makes: tokens, versioned rates, cost and soft monthly budgets.';
    }

    public function getPluginHomepage(): string
    {
        return 'https://github.com/carmelosantana/kanboard-purser';
    }

    public function getPluginLicense(): string
    {
        return 'MIT';
    }

    public function getCompatibleVersion(): string
    {
        return '>=1.2.47';
    }
}
