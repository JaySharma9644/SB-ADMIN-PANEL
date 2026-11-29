<?php

namespace App\Services\AI;

use App\Support\SafeRemoteImage;
use App\Models\AiUsageLog;
use App\Models\Setting;
use Illuminate\Support\Facades\Log;

/**
 * The one way the app talks to an AI model. Callers ask for text or JSON for a named
 * feature; the provider, model and key come from the AI settings card.
 *
 *     $data = app(AiManager::class)->json($prompt, 'product_description');
 *
 * Throws AiException with a message fit to show the admin.
 */
final class AiManager
{
    /** Build a provider by catalogue id from explicit values (settings page "load models" / "test"). */
    public static function makeProvider(string $provider, string $apiKey, string $model = '', string $baseUrl = ''): AiProvider
    {
        $meta = AiProviders::get($provider);
        if ($meta['driver'] === 'gemini') {
            return new GeminiProvider($apiKey, $model);
        }
        $base = $meta['base_url_editable'] && $baseUrl !== '' ? $baseUrl : $meta['base_url'];
        if ($base === '') {
            throw new AiException('ai_base_url_required');
        }
        $pin = [];
        if ($meta['base_url_editable'] && $baseUrl !== '') {
            if (!self::baseUrlAllowed($base)) {
                throw new AiException('ai_base_url_not_allowed');
            }
            $pin = self::allowsInternalBaseUrl() ? [] : (SafeRemoteImage::pinFor($base) ?? []);
        }
        return new OpenAiProvider($apiKey, $model, $base, $meta['headers'], $pin);
    }

    /**
     * Self-hosted models on the store's own machine (Ollama) need an internal address:
     * the server owner opts in with AI_ALLOW_INTERNAL_BASE_URL=true in .env. The panel
     * cannot switch it on.
     */
    public static function allowsInternalBaseUrl(): bool
    {
        return (bool) config('services.ai.allow_internal_base_url', false);
    }

    public static function baseUrlAllowed(string $url): bool
    {
        if (!in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            return false;
        }
        return self::allowsInternalBaseUrl() || SafeRemoteImage::pinFor($url) !== null;
    }

    /** The active provider from the AI settings. */
    public function provider(): AiProvider
    {
        if ((string) Setting::get_value('ai_enabled') === '0') {
            throw new AiException('ai_is_disabled');
        }
        $id = AiSettings::provider();
        $cfg = AiSettings::config($id);
        // A local Ollama or similar gateway may need no key; the hosted services do.
        if ($cfg['api_key'] === '' && AiProviders::get($id)['key_required']) {
            throw new AiException('ai_api_key_not_configured');
        }
        // Installs from before 1.6.0 never chose a model; they ran this one.
        $model = $cfg['model'] !== '' ? $cfg['model'] : ($id === 'gemini' ? 'gemini-3.6-flash' : '');

        return self::makeProvider($id, $cfg['api_key'], $model, $cfg['base_url']);
    }

    public function text(string $prompt, string $feature, array $opts = []): string
    {
        return $this->run($prompt, $feature, $opts)->text;
    }

    /**
     * A JSON object answer, decoded. Models wrap JSON in ``` fences or add a line of
     * chatter despite being told not to, so both are stripped before decoding.
     */
    public function json(string $prompt, string $feature, array $opts = []): array
    {
        $text = $this->run($prompt, $feature, $opts + ['json' => true])->text;

        $decoded = self::decodeJson($text);
        if ($decoded === null) {
            Log::warning('AI ' . $feature . ' returned unreadable JSON: ' . mb_strimwidth($text, 0, 300, '…'));
            throw new AiException('ai_invalid_json');
        }

        return $decoded;
    }

    public static function decodeJson(string $text): ?array
    {
        $text = trim($text);
        $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $text);
        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        // Chatter around the object: take the outermost {...} or [...].
        if (preg_match('/[\{\[].*[\}\]]/s', $text, $m)) {
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return null;
    }

    private function run(string $prompt, string $feature, array $opts): AiResult
    {
        $started = microtime(true);
        $provider = AiSettings::provider();
        $model = AiSettings::model();

        try {
            $result = $this->provider()->generate($prompt, $opts);
            $this->log($feature, $provider, $result->model, $started, true, null, $result);
            return $result;
        } catch (AiException $e) {
            $this->log($feature, $provider, $model, $started, false, $e->getMessage());
            throw $e;
        } catch (\Throwable $e) {
            $this->log($feature, $provider, $model, $started, false, $e->getMessage());
            Log::error('AI ' . $feature . ' failed: ' . $e->getMessage());
            throw new AiException('ai_generation_failed');
        }
    }

    /** Usage is best effort: a logging failure never fails the generation. */
    private function log(string $feature, string $provider, string $model, float $started, bool $ok, ?string $error, ?AiResult $result = null): void
    {
        try {
            AiUsageLog::create([
                'feature'       => mb_substr($feature, 0, 60),
                'provider'      => $provider,
                'model'         => mb_substr($model, 0, 120),
                'user_id'       => auth('api')->id(),
                'input_tokens'  => $result?->inputTokens,
                'output_tokens' => $result?->outputTokens,
                'duration_ms'   => (int) round((microtime(true) - $started) * 1000),
                'ok'            => $ok,
                'error'         => $error !== null ? mb_substr($error, 0, 500) : null,
            ]);
        } catch (\Throwable $e) {
            // Table missing before the migration runs, or a DB hiccup.
        }
    }
}
