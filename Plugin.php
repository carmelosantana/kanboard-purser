<?php

namespace Kanboard\Plugin\Purser;

use Kanboard\Core\Plugin\Base;
use Kanboard\Event\GenericEvent;
use Kanboard\Plugin\Purser\Model\CallModel;
use Kanboard\Plugin\Purser\Model\RateModel;
use Kanboard\Plugin\Purser\Subscriber\UsageSubscriber;

class Plugin extends Base
{
    public function initialize(): void
    {
        $this->container['purserRateModel'] = static fn ($c) => new RateModel($c);
        $this->container['purserCallModel'] = static fn ($c) => new CallModel($c);

        $container = $this->container;
        $this->dispatcher->addListener(UsageSubscriber::EVENT, static function ($event) use ($container): void {
            if ($event instanceof GenericEvent) {
                (new UsageSubscriber($container))->onUsage($event);
            }
        });
    }

    public function getPluginName(): string
    {
        return 'Purser';
    }

    public function getPluginVersion(): string
    {
        return '1.0.0';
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
