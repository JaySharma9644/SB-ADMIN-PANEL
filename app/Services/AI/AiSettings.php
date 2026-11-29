<?php

namespace App\Services\AI;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * The AI settings and how keys are kept.
 *
 * Every provider keeps its own key, model and base URL (one JSON row,
 * `ai_providers`), so switching the active provider and back loses nothing. One
 * provider is active (`ai_provider`) and AI as a whole can be switched off
 * (`ai_enabled`).
 *
 * Keys are stored encrypted with the app key and never sent back to the panel in
 * full: the panel gets a mask, and saving the mask unchanged keeps the stored key.
 */
final class AiSettings
{
    /** Every settings row the AI settings own (the last three are the pre-catalogue layout). */
    public const KEYS = ['ai_enabled', 'ai_provider', 'ai_providers', 'ai_model', 'ai_base_url', 'ai_api_key'];

    private const MASK_PREFIX = '••••';

    /**
     * Whether the AI buttons should show: AI is not switched off and the active
     * provider is set up. A missing ai_enabled row counts as on, so an install whose
     * old Gemini key predates these settings keeps its buttons.
     */
    public static function enabled(): bool
    {
        if ((string) Setting::get_value('ai_enabled') === '0') {
            return false;
        }
        return self::configured(self::provider());
    }

    /** The active provider id. */
    public static function provider(): string
    {
        $p = (string) Setting::get_value('ai_provider');
        return AiProviders::exists($p) ? $p : 'gemini';
    }

    /** Whether a provider has what a request needs: a key (where required) and a model. */
    public static function configured(string $id): bool
    {
        $meta = AiProviders::get($id);
        $cfg = self::config($id);
        if ($meta['key_required'] && $cfg['api_key'] === '') {
            return false;
        }
        if ($meta['base_url_editable'] && $cfg['base_url'] === '') {
            return false;
        }
        // Gemini installs from before 1.6.0 never chose a model; they ran this one.
        return $cfg['model'] !== '' || $id === 'gemini';
    }

    /**
     * One provider's settings, key decrypted: ['api_key', 'model', 'base_url'].
     * base_url falls back to the catalogue's own.
     */
    public static function config(string $id): array
    {
        $stored = Setting::where('variable', 'ai_providers')->value('value');
        $row = $stored !== null
            ? (self::storedConfigs()[$id] ?? [])
            // Nothing saved under this layout yet: read the old one.
            : self::legacyConfig($id);

        $meta = AiProviders::get($id);
        $base = trim((string) ($row['base_url'] ?? ''));

        return [
            'api_key'  => self::decrypt((string) ($row['api_key'] ?? '')),
            'model'    => trim((string) ($row['model'] ?? '')),
            'base_url' => $meta['base_url_editable'] ? ($base !== '' ? $base : $meta['base_url']) : $meta['base_url'],
        ];
    }

    /**
     * Save one provider. A null or masked key keeps the stored one; an empty string
     * removes it.
     */
    public static function saveConfig(string $id, ?string $apiKey, string $model, ?string $baseUrl): void
    {
        self::moveLegacyIn();
        $all = self::storedConfigs();
        $current = $all[$id] ?? [];

        $key = (string) ($current['api_key'] ?? '');
        if ($apiKey !== null && !self::isMask($apiKey)) {
            $key = trim($apiKey) === '' ? '' : Crypt::encryptString(trim($apiKey));
        }

        $all[$id] = [
            'api_key'  => $key,
            'model'    => trim($model),
            'base_url' => AiProviders::get($id)['base_url_editable'] ? trim((string) $baseUrl) : '',
        ];

        Setting::updateOrCreate(['variable' => 'ai_providers'], ['value' => json_encode($all)]);
    }

    public static function activate(string $id): void
    {
        // The old layout's settings belong to whichever provider was active, so they
        // must be moved before that changes.
        self::moveLegacyIn();
        Setting::updateOrCreate(['variable' => 'ai_provider'], ['value' => $id]);
    }

    public static function setEnabled(bool $on): void
    {
        Setting::updateOrCreate(['variable' => 'ai_enabled'], ['value' => $on ? '1' : '0']);
    }

    // The active provider's values, for the AI manager and the status endpoint.

    public static function model(): string
    {
        return self::config(self::provider())['model'];
    }

    public static function baseUrl(): string
    {
        return self::config(self::provider())['base_url'];
    }

    public static function apiKey(): string
    {
        return self::config(self::provider())['api_key'];
    }

    public static function encrypt(string $plain): string
    {
        return $plain === '' ? '' : Crypt::encryptString($plain);
    }

    /** An undecryptable value (APP_KEY changed) reads as "no key" rather than an error. */
    public static function decrypt(string $stored): string
    {
        if ($stored === '') {
            return '';
        }
        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException $e) {
            return '';
        }
    }

    /** What the panel sees instead of the key. */
    public static function mask(string $plain): string
    {
        return $plain === '' ? '' : self::MASK_PREFIX . mb_substr($plain, -4);
    }

    public static function isMask(?string $value): bool
    {
        return is_string($value) && str_starts_with($value, self::MASK_PREFIX);
    }

    /**
     * The first save under this layout copies the old settings (and the old Gemini key)
     * into `ai_providers`, under the provider they were saved for. After that they are
     * never read again, whichever provider becomes active.
     */
    private static function moveLegacyIn(): void
    {
        if (Setting::where('variable', 'ai_providers')->exists()) {
            return;
        }
        $all = [];
        $legacy = (string) Setting::get_value('ai_provider');
        foreach (array_unique([AiProviders::exists($legacy) ? $legacy : 'gemini', 'gemini']) as $id) {
            $row = self::legacyConfig($id);
            if (!empty($row['api_key']) || !empty($row['model'])) {
                $all[$id] = $row;
            }
        }
        Setting::updateOrCreate(['variable' => 'ai_providers'], ['value' => json_encode($all)]);
    }

    /** @return array<string, array{api_key?:string, model?:string, base_url?:string}> */
    private static function storedConfigs(): array
    {
        $decoded = json_decode((string) Setting::get_value('ai_providers'), true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Settings from before the provider catalogue: one ai_provider/ai_api_key/ai_model/
     * ai_base_url set, and before that a plain Gemini `text_gen_key`. They belong to the
     * provider they were saved for. Key stays in its stored (encrypted) form here.
     */
    private static function legacyConfig(string $id): array
    {
        $legacyProvider = (string) Setting::get_value('ai_provider');
        $legacyKey = trim((string) Setting::get_value('ai_api_key'));

        if ($legacyKey !== '' && $legacyProvider === $id) {
            return [
                'api_key'  => $legacyKey,
                'model'    => (string) Setting::get_value('ai_model'),
                'base_url' => (string) Setting::get_value('ai_base_url'),
            ];
        }
        if ($id === 'gemini' && $legacyKey === '') {
            $plain = trim((string) Setting::get_value('text_gen_key'));
            return ['api_key' => $plain !== '' ? Crypt::encryptString($plain) : '', 'model' => '', 'base_url' => ''];
        }
        return [];
    }
}
