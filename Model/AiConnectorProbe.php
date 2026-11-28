<?php

namespace Kanboard\Plugin\Purser\Model;

/**
 * Whether an AiConnector that emits usage events (1.7.0 or later) is installed. The registry is named by string, so
 * Purser loads and the panel renders with no AiConnector at all.
 */
final class AiConnectorProbe
{
    public const REGISTRY = 'Kanboard\Plugin\AiConnector\Model\ProviderRegistry';

    public function __construct(private readonly string $registry = self::REGISTRY)
    {
    }

    public function recordsUsage(): bool
    {
        return class_exists($this->registry) && defined($this->registry.'::USAGE_EVENT');
    }
}
