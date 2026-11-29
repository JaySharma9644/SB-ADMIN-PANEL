<?php

namespace App\Services\AI;

/**
 * The AI services the settings page lists.
 *
 * Gemini has its own API; every other one speaks the OpenAI API, so it only needs a
 * base URL (and Anthropic a couple of headers for its model list). "custom" covers any
 * other OpenAI-compatible service the list does not name.
 *
 * Fields: name, driver (gemini|openai), base_url, base_url_editable, key_required,
 * key_url (where the admin gets a key), headers (extra request headers, with
 * {key} replaced by the API key).
 */
final class AiProviders
{
    public const ALL = [
        'openai' => [
            'name' => 'OpenAI', 'driver' => 'openai', 'base_url' => 'https://api.openai.com/v1',
            'key_url' => 'https://platform.openai.com/api-keys',
        ],
        'anthropic' => [
            'name' => 'Anthropic Claude', 'driver' => 'openai', 'base_url' => 'https://api.anthropic.com/v1',
            'key_url' => 'https://console.anthropic.com/settings/keys',
            // Its OpenAI-compatible chat endpoint takes the Bearer key; its model list wants these.
            'headers' => ['x-api-key' => '{key}', 'anthropic-version' => '2023-06-01'],
        ],
        'gemini' => [
            'name' => 'Google Gemini', 'driver' => 'gemini', 'base_url' => '',
            'key_url' => 'https://aistudio.google.com/apikey',
        ],
        'groq' => [
            'name' => 'Groq', 'driver' => 'openai', 'base_url' => 'https://api.groq.com/openai/v1',
            'key_url' => 'https://console.groq.com/keys',
        ],
        'deepseek' => [
            'name' => 'DeepSeek', 'driver' => 'openai', 'base_url' => 'https://api.deepseek.com/v1',
            'key_url' => 'https://platform.deepseek.com/api_keys',
        ],
        'xai' => [
            'name' => 'xAI Grok', 'driver' => 'openai', 'base_url' => 'https://api.x.ai/v1',
            'key_url' => 'https://console.x.ai',
        ],
        'mistral' => [
            'name' => 'Mistral AI', 'driver' => 'openai', 'base_url' => 'https://api.mistral.ai/v1',
            'key_url' => 'https://console.mistral.ai/api-keys',
        ],
        'openrouter' => [
            'name' => 'OpenRouter', 'driver' => 'openai', 'base_url' => 'https://openrouter.ai/api/v1',
            'key_url' => 'https://openrouter.ai/keys',
        ],
        'together' => [
            'name' => 'Together AI', 'driver' => 'openai', 'base_url' => 'https://api.together.xyz/v1',
            'key_url' => 'https://api.together.ai/settings/api-keys',
        ],
        'custom' => [
            'name' => 'Custom', 'driver' => 'openai', 'base_url' => '',
            'base_url_editable' => true, 'key_required' => false,
        ],
    ];

    public static function exists(string $id): bool
    {
        return isset(self::ALL[$id]);
    }

    /** One provider with every field filled in. */
    public static function get(string $id): array
    {
        $p = self::ALL[$id] ?? self::ALL['gemini'];
        return $p + ['base_url_editable' => false, 'key_required' => true, 'key_url' => '', 'headers' => []];
    }
}
