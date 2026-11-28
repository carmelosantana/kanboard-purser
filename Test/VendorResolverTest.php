<?php

use Kanboard\Plugin\Purser\Model\VendorResolver;
use PHPUnit\Framework\TestCase;

// AiConnector's seven provider types plus the payload's base_url origin ('' for fixed-host types) => a frozen vendor id.
class VendorResolverTest extends TestCase
{
    /** @return array<string, array{string, string, string}> */
    public static function table(): array
    {
        return [
            'anthropic' => ['anthropic', '', 'anthropic'],
            'gemini' => ['gemini', '', 'gemini'],
            'mistral' => ['mistral', '', 'mistral'],
            'grok is xai' => ['grok', '', 'xai'],
            'openai at api.openai.com' => ['openai', 'https://api.openai.com', 'openai'],
            'openai_responses at api.openai.com' => ['openai_responses', 'https://api.openai.com', 'openai'],
            'openai at openrouter.ai' => ['openai', 'https://openrouter.ai', 'openrouter'],
            'openai_responses at openrouter.ai' => ['openai_responses', 'https://openrouter.ai', 'openrouter'],
            'openai at a LAN server' => ['openai', 'http://192.168.1.20:8080', 'custom:192.168.1.20'],
            'openai at another host' => ['openai', 'https://llm.example.com', 'custom:llm.example.com'],
            'host is lowercased' => ['openai', 'https://API.OpenAI.com', 'openai'],
            'no prefix match on hosts' => ['openai', 'https://api.openai.com.evil.example', 'custom:api.openai.com.evil.example'],
            'openai with no origin is the default host' => ['openai', '', 'openai'],
            'ollama at ollama.com' => ['ollama', 'https://ollama.com', 'ollama-cloud'],
            'ollama on the LAN' => ['ollama', 'http://192.168.1.5:11434', 'ollama-local'],
            'ollama on localhost' => ['ollama', 'http://localhost:11434', 'ollama-local'],
            'ollama with no origin is local' => ['ollama', '', 'ollama-local'],
        ];
    }

    /** @dataProvider table */
    public function testResolvesTheVendor(string $providerType, string $baseUrl, string $vendor): void
    {
        $this->assertSame($vendor, (new VendorResolver())->resolve($providerType, $baseUrl));
    }

    // purser_calls.vendor is VARCHAR(191); a DNS name can be 253 characters.
    public function testCustomVendorFitsTheColumn(): void
    {
        $host = str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 61);
        $this->assertSame(253, strlen($host));
        $vendor = (new VendorResolver())->resolve('openai', 'https://'.$host);
        $this->assertSame(191, strlen($vendor));
        $this->assertStringStartsWith('custom:aaaa', $vendor);
    }
}
