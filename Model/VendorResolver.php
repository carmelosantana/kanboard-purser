<?php

namespace Kanboard\Plugin\Purser\Model;

/**
 * Maps an AiConnector provider type plus the base URL origin it sent to (the usage payload's base_url, '' for
 * fixed-host types) to a frozen vendor id: who bills the call, not which wire protocol it used.
 */
final class VendorResolver
{
    /** purser_calls.vendor and purser_rates.vendor are VARCHAR(191). */
    private const MAX_LENGTH = 191;

    public function resolve(string $providerType, string $baseUrl): string
    {
        $host = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));

        return match ($providerType) {
            'anthropic', 'gemini', 'mistral' => $providerType,
            'grok' => 'xai',
            // AiConnector's default for the OpenAI types is api.openai.com, and for Ollama localhost.
            'openai', 'openai_responses' => match ($host) {
                '', 'api.openai.com' => 'openai',
                'openrouter.ai' => 'openrouter',
                default => self::custom($host),
            },
            'ollama' => $host === 'ollama.com' ? 'ollama-cloud' : 'ollama-local',
            default => self::custom($host !== '' ? $host : $providerType),
        };
    }

    private static function custom(string $host): string
    {
        return substr('custom:'.$host, 0, self::MAX_LENGTH);
    }
}
