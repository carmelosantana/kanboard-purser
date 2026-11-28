<?php

namespace Kanboard\Plugin\Purser\Subscriber;

use Kanboard\Core\Base;
use Kanboard\Event\GenericEvent;

/** Listens on aiconnector.usage. Accounting never fails an AI call: any error is logged by class and swallowed. */
class UsageSubscriber extends Base
{
    /** AiConnector's ProviderRegistry::USAGE_EVENT, as a literal so Purser loads without AiConnector. */
    public const EVENT = 'aiconnector.usage';

    public function onUsage(GenericEvent $event): void
    {
        try {
            $this->purserCallModel->record($event->getAll());
        } catch (\Throwable $e) {
            try {
                $this->logger->error('[Purser] usage not recorded: '.get_class($e));
            } catch (\Throwable) {
                // Logging is best-effort too.
            }
        }
    }
}
