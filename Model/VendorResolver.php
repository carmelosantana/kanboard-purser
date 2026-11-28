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
    /** Ollama's default port: an OpenAI-compatible profile pointed at it is a self-hosted Ollama. */
    private const OLLAMA_PORT = 11434;

    public function resolve(string $providerType, string $baseUrl): string
    {
        $parts = parse_url($baseUrl);
        $host = rtrim(strtolower((string) ($parts['host'] ?? '')), '.');
        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        return match ($providerType) {
            'anthropic', 'gemini', 'mistral' => $providerType,
            'grok' => 'xai',
            // AiConnector's default for the OpenAI types is api.openai.com, and for Ollama localhost.
            'openai', 'openai_responses' => match (true) {
                $host === '', $host === 'api.openai.com' => 'openai',
                self::within($host, 'openrouter.ai') => 'openrouter',
                self::within($host, 'ollama.com') => 'ollama-cloud',
                $port === self::OLLAMA_PORT => 'ollama-local',
                default => self::custom($host, $port),
            },
            'ollama' => self::within($host, 'ollama.com') ? 'ollama-cloud' : 'ollama-local',
            default => self::custom($host !== '' ? $host : $providerType, $port),
        };
    }

    /** $host is $domain or one of its subdomains, on a dot boundary. */
    private static function within(string $host, string $domain): bool
    {
        return $host === $domain || str_ends_with($host, '.'.$domain);
    }

    private static function custom(string $host, ?int $port): string
    {
        return substr('custom:'.$host.($port !== null ? ':'.$port : ''), 0, self::MAX_LENGTH);
    }
}
