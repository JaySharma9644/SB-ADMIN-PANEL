<?php

namespace App\Services\AI;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Google Gemini (Generative Language API, v1beta). */
final class GeminiProvider implements AiProvider
{
    private const BASE = 'https://generativelanguage.googleapis.com/v1beta';

    public function __construct(private string $apiKey, private string $model = '') {}

    public function generate(string $prompt, array $opts = []): AiResult
    {
        if ($this->model === '') {
            throw new AiException('ai_model_not_selected');
        }

        $payload = ['contents' => [['parts' => [['text' => $prompt]]]]];
        if (!empty($opts['system'])) {
            $payload['systemInstruction'] = ['parts' => [['text' => $opts['system']]]];
        }
        $config = [];
        if (!empty($opts['json'])) {
            $config['response_mime_type'] = 'application/json';
        }
        if (!empty($opts['max_tokens'])) {
            $config['maxOutputTokens'] = (int) $opts['max_tokens'];
        }
        if (isset($opts['temperature'])) {
            $config['temperature'] = (float) $opts['temperature'];
        }
        if ($config) {
            $payload['generationConfig'] = $config;
        }

        // The model id comes from the provider's own list ("models/gemini-…" or bare).
        $model = str_starts_with($this->model, 'models/') ? substr($this->model, 7) : $this->model;
        $data = $this->request('post', '/models/' . rawurlencode($model) . ':generateContent', $payload, (int) ($opts['timeout'] ?? 60));

        $text = '';
        foreach ($data['candidates'][0]['content']['parts'] ?? [] as $part) {
            // Thinking models can return a "thought" part before the answer.
            if (empty($part['thought'])) {
                $text .= (string) ($part['text'] ?? '');
            }
        }
        if (trim($text) === '') {
            $reason = $data['candidates'][0]['finishReason'] ?? ($data['promptFeedback']['blockReason'] ?? '');
            throw new AiException($reason !== '' ? 'AI returned no text (' . $reason . ')' : 'ai_empty_response');
        }

        return new AiResult(
            $text,
            $model,
            $data['usageMetadata']['promptTokenCount'] ?? null,
            $data['usageMetadata']['candidatesTokenCount'] ?? null,
        );
    }

    public function listModels(): array
    {
        $models = [];
        $pageToken = null;
        do {
            $data = $this->request('get', '/models', array_filter(['pageSize' => 1000, 'pageToken' => $pageToken]), 20);
            foreach ($data['models'] ?? [] as $m) {
                $id = (string) ($m['name'] ?? '');
                $methods = (array) ($m['supportedGenerationMethods'] ?? []);
                if ($id === '' || !in_array('generateContent', $methods, true)) {
                    continue;
                }
                $bare = str_starts_with($id, 'models/') ? substr($id, 7) : $id;
                // Text generation only: no embedding, attributed-QA, image or audio models.
                if (preg_match('/embedding|aqa|imagen|veo|tts|native-audio|image-generation|learnlm/i', $bare)) {
                    continue;
                }
                $models[] = ['id' => $bare, 'name' => (string) ($m['displayName'] ?? $bare) . ' (' . $bare . ')'];
            }
            $pageToken = $data['nextPageToken'] ?? null;
        } while ($pageToken);

        return $models;
    }

    private function request(string $method, string $path, array $body, int $timeout): array
    {
        try {
            $client = Http::timeout($timeout)->acceptJson()->withHeaders(['x-goog-api-key' => $this->apiKey]);
            $response = $method === 'get' ? $client->get(self::BASE . $path, $body) : $client->post(self::BASE . $path, $body);
        } catch (ConnectionException $e) {
            // The transport error names hosts and addresses: logged, not shown.
            \Illuminate\Support\Facades\Log::warning('[AI] provider unreachable: ' . $e->getMessage());
            throw new AiException('ai_provider_unreachable');
        }

        if (!$response->successful()) {
            $message = (string) ($response->json('error.message') ?? '');
            throw new AiException($message !== '' ? 'Gemini: ' . $message : 'Gemini returned HTTP ' . $response->status());
        }

        return (array) $response->json();
    }
}
