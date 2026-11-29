<?php

namespace App\Services\AI;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * OpenAI, and any service that speaks its API (OpenRouter, DeepSeek, Groq, Together,
 * a local Ollama…): the "custom" provider is this class with the admin's base URL.
 * Chat Completions is used rather than the newer Responses API because it is the one
 * every compatible service implements.
 */
final class OpenAiProvider implements AiProvider
{
    public const OPENAI_BASE = 'https://api.openai.com/v1';

    private string $base;

    /** @param array<string,string> $headers extra headers; "{key}" becomes the API key */
    public function __construct(private string $apiKey, private string $model = '', string $baseUrl = self::OPENAI_BASE, private array $headers = [], private array $curlOptions = [])
    {
        $this->base = self::normalizeBase($baseUrl);
    }

    /** "https://host" or "https://host/v1/" both become "https://host/v1". */
    public static function normalizeBase(string $url): string
    {
        $url = rtrim(trim($url), '/');
        if ($url === '') {
            return self::OPENAI_BASE;
        }
        return preg_match('#/v\d+[a-z]*$#i', $url) ? $url : $url . '/v1';
    }

    public function generate(string $prompt, array $opts = []): AiResult
    {
        if ($this->model === '') {
            throw new AiException('ai_model_not_selected');
        }

        $messages = [];
        if (!empty($opts['system'])) {
            $messages[] = ['role' => 'system', 'content' => $opts['system']];
        }
        $messages[] = ['role' => 'user', 'content' => $prompt];

        $payload = ['model' => $this->model, 'messages' => $messages];
        if (!empty($opts['max_tokens'])) {
            $payload['max_completion_tokens'] = (int) $opts['max_tokens'];
        }
        if (isset($opts['temperature'])) {
            $payload['temperature'] = (float) $opts['temperature'];
        }
        if (!empty($opts['json'])) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $timeout = (int) ($opts['timeout'] ?? 60);
        try {
            $data = $this->request('post', '/chat/completions', $payload, $timeout);
        } catch (AiException $e) {
            // Some compatible services (and some OpenAI models) reject response_format,
            // max_completion_tokens or a custom temperature. Retry once with only the
            // basics; the prompt already asks for JSON.
            $stripped = array_diff_key($payload, ['response_format' => 1, 'max_completion_tokens' => 1, 'temperature' => 1]);
            if ($stripped === $payload || !preg_match('/response_format|json|max_tokens|max_completion_tokens|completion tokens|temperature|unsupported|not support/i', $e->getMessage())) {
                throw $e;
            }
            $data = $this->request('post', '/chat/completions', $stripped, $timeout);
        }

        $text = (string) ($data['choices'][0]['message']['content'] ?? '');
        if (trim($text) === '') {
            $reason = (string) ($data['choices'][0]['finish_reason'] ?? '');
            throw new AiException($reason !== '' ? 'AI returned no text (' . $reason . ')' : 'ai_empty_response');
        }

        return new AiResult(
            $text,
            (string) ($data['model'] ?? $this->model),
            $data['usage']['prompt_tokens'] ?? null,
            $data['usage']['completion_tokens'] ?? null,
        );
    }

    public function listModels(): array
    {
        $data = $this->request('get', '/models', [], 20);

        $models = [];
        foreach ($data['data'] ?? [] as $m) {
            $id = (string) ($m['id'] ?? '');
            // Chat models only. OpenAI lists everything (audio, images, embeddings…)
            // with no capability field, so filter by name.
            if ($id === '' || preg_match('/embed|whisper|tts|dall-e|gpt-image|moderation|realtime|audio|transcribe|search|computer-use|babbage|davinci|sora|codex-mini/i', $id)) {
                continue;
            }
            $models[] = ['id' => $id, 'name' => (string) ($m['name'] ?? $id)];
        }
        usort($models, fn ($a, $b) => strcmp($a['id'], $b['id']));

        return $models;
    }

    private function request(string $method, string $path, array $body, int $timeout): array
    {
        try {
            // No redirects: one would carry the API key to wherever it points.
            $client = Http::timeout($timeout)->acceptJson()->withoutRedirecting();
            if ($this->curlOptions) {
                $client = $client->withOptions(['curl' => $this->curlOptions]);
            }
            if ($this->apiKey !== '') {
                $client = $client->withToken($this->apiKey);
            }
            if ($this->headers) {
                $client = $client->withHeaders(array_map(fn ($v) => str_replace('{key}', $this->apiKey, $v), $this->headers));
            }
            $response = $method === 'get' ? $client->get($this->base . $path, $body) : $client->post($this->base . $path, $body);
        } catch (ConnectionException $e) {
            // The transport error names hosts and addresses: logged, not shown.
            \Illuminate\Support\Facades\Log::warning('[AI] provider unreachable: ' . $e->getMessage());
            throw new AiException('ai_provider_unreachable');
        }

        if (!$response->successful()) {
            $message = (string) ($response->json('error.message') ?? $response->json('message') ?? '');
            throw new AiException($message !== '' ? 'AI provider: ' . $message : 'AI provider returned HTTP ' . $response->status());
        }

        $data = $response->json();
        if (!is_array($data)) {
            throw new AiException('AI provider did not return JSON. Check the base URL.');
        }

        return $data;
    }
}
