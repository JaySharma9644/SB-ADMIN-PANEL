<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Traits\LogsActivity;

class Setting extends Model
{
    use HasFactory, LogsActivity;

    public $timestamps = false;
    protected $fillable = ['variable', 'value'];

    public static $codModeGlobal = "global";
    public static $codModeProduct = "product";


    /**
     * Server-side secrets the panel only ever sees masked.
     * Browser keys (the Maps JavaScript key) are not here: they are public in the page.
     */
    public const SECRET_KEYS = ['smtp_email_password', 'google_place_api_key', 'apiKey', 'text_gen_key', 'ai_api_key',
        'reverb_app_secret', 'pusher_app_secret',
        'twilio_sid', 'twilio_auth_token', 'msg91_auth_key', 'fast2sms_api_key', 'twofactor_api_key'];
    public const MASK_PREFIX = '••••';

    public static function mask(?string $value): string
    {
        $value = (string) $value;
        return $value === '' ? '' : self::MASK_PREFIX . mb_substr($value, -4);
    }

    public static function isMask($value): bool
    {
        return is_string($value) && str_starts_with($value, self::MASK_PREFIX);
    }

    protected static function booted(): void
    {
        // A secret the panel sends back still masked means "unchanged": keep the stored
        // one. Covers every save path that writes through this model.
        static::saving(function (Setting $setting) {
            if (in_array($setting->variable, self::SECRET_KEYS, true) && self::isMask($setting->value)) {
                $original = $setting->getOriginal('value');
                if ($setting->exists) {
                    $setting->value = $original;
                } else {
                    $setting->value = '';
                }
            }
        });
    }

    public static function get_value($name)
    {
        return self::where('variable', $name)->value('value') ?? '';
    }

    public static function update_value($name, $value)
    {
        $settings = self::where('variable', $name);
        if ($settings->count() == 0) throw new \Exception("Empty Setting for " . $name);

        $setting = $settings->first();
        $setting->value = $value;
        $setting->save();
    }
}
