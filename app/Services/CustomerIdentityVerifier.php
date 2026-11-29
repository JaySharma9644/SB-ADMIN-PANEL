<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Factory;

/**
 * Proof that a customer owns the phone or email they log in with.
 *
 * Phone OTP and Google/Apple sign-in happen on the device; the server used to trust the
 * number or email the app sent afterwards. The app must send proof the server can
 * check itself:
 *
 * - firebase_id_token: the Firebase ID token of the user who just signed in. Its
 *   phone_number (phone login) or email (Google/Apple) claim must match the request.
 * - otp: for stores on their own SMS gateway, the code the server sent with send_sms.
 */
final class CustomerIdentityVerifier
{
    /**
     * The rows a code for this phone may be in. send_sms stores the number as the app sent it.
     * A bare national number only means this phone in the store's own country: otherwise a
     * code sent to 9000000000 in one country also proved it in every other.
     */
    public static function whereSmsPhone($query, string $fullPhone, string $mobile)
    {
        $digits = fn ($v) => preg_replace('/\D+/', '', (string) $v);
        $query->where('phone', $fullPhone);
        if ($digits($fullPhone) === $digits(Setting::get_value('country_code')) . $digits($mobile)) {
            $query->orWhere('phone', $mobile);
        }

        return $query;
    }

    /** Can this store check a phone number at all? The apps read the same two settings. */
    public static function phoneVerificationAvailable(): bool
    {
        return (string) Setting::get_value('firebase_authentication') === '1'
            || (string) Setting::get_value('custom_sms_gateway_otp_based') === '1';
    }

    /**
     * Can this store send an email? True once a sender is set up; a wrong password shows up
     * as a failed send, which the customer can retry once the store fixes it.
     */
    public static function emailVerificationAvailable(): bool
    {
        if (!filter_var(trim((string) Setting::get_value('smtp_from_mail')), FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $mailer = (string) (Setting::get_value('mailer') ?: 'smtp');

        return $mailer !== 'smtp' || trim((string) Setting::get_value('smtp_host')) !== '';
    }

    /** The request proves it owns this phone: a matching Firebase token or a valid SMS code. */
    /**
     * $freshWithin: for a password reset or a contact change, the Firebase sign-in behind the
     * token must be this recent (seconds). An ID token stays valid for an hour after a sign-in
     * that may be much older.
     */
    public static function phoneProven(?string $idToken, ?string $otp, string $countryCode, string $mobile, ?int $freshWithin = null): bool
    {
        if (trim((string) $idToken) !== '') {
            $claims = self::firebaseClaims((string) $idToken, $freshWithin);
            $digits = fn ($v) => preg_replace('/\D+/', '', (string) $v);
            return $claims !== null
                && $digits($claims['phone_number'] ?? '') !== ''
                && $digits($claims['phone_number'] ?? '') === $digits($countryCode) . $digits($mobile);
        }
        if (trim((string) $otp) !== '') {
            return self::consumeSmsCode($countryCode . $mobile, $mobile, (string) $otp);
        }
        return false;
    }

    /** The request proves it owns this email: a Firebase token whose email claim matches. */
    public static function emailProven(?string $idToken, string $email, ?int $freshWithin = null): bool
    {
        $claims = trim((string) $idToken) !== '' ? self::firebaseClaims((string) $idToken, $freshWithin) : null;
        // A self-registered Firebase email/password account proves nothing about the
        // address: only a verified email from Google or Apple counts.
        $provider = (string) (($claims['firebase'] ?? [])['sign_in_provider'] ?? '');

        return $claims !== null
            && strcasecmp(trim((string) ($claims['email'] ?? '')), trim($email)) === 0
            && trim($email) !== ''
            && ($claims['email_verified'] ?? false) === true
            && in_array($provider, ['google.com', 'apple.com'], true);
    }

    /**
     * verify_user proved a number that has no account yet. It hands back a one-time token for
     * that number, and only the holder of the token can register it. The verified SMS row used
     * to prove the number to anyone for 15 minutes.
     */
    public static function issueRegistrationToken(string $fullPhone): string
    {
        $token = \Illuminate\Support\Str::random(48);
        \Illuminate\Support\Facades\Cache::put('phone-registration:' . hash('sha256', $token), self::digits($fullPhone), now()->addMinutes(15));

        return $token;
    }

    /** Used once: the token is gone after this, whatever the answer. */
    public static function consumeRegistrationToken(?string $token, string $fullPhone): bool
    {
        $token = trim((string) $token);
        if ($token === '') {
            return false;
        }
        $phone = \Illuminate\Support\Facades\Cache::pull('phone-registration:' . hash('sha256', $token));

        return $phone !== null && $phone !== '' && hash_equals((string) $phone, self::digits($fullPhone));
    }

    private static function digits(string $value): string
    {
        return (string) preg_replace('/\D+/', '', $value);
    }

    /** The latest unused, unexpired SMS code for this phone; used once. */
    public static function consumeSmsCode(string $fullPhone, string $mobile, string $otp): bool
    {
        $row = DB::table('sms_verifications')
            ->where(fn ($q) => self::whereSmsPhone($q, $fullPhone, $mobile))
            ->orderByDesc('id')
            ->first();
        if (!$row || $row->status !== 'pending'
            || ($row->expires_at && now()->greaterThan($row->expires_at))
            || !\App\Support\CodeAttempts::matches($fullPhone, trim($otp), (string) $row->otp)) {
            return false;
        }
        DB::table('sms_verifications')->where('id', $row->id)->update(['status' => 'verified', 'updated_at' => now()]);
        return true;
    }

    /** Claims of a valid Firebase ID token for this project, or null. */
    private static function firebaseClaims(string $idToken, ?int $freshWithin = null): ?array
    {
        $file = (string) config('services.firebase_credentials');
        if (!is_file($file)) {
            Log::error('[Identity] config/firebase.json is missing; Firebase ID tokens cannot be verified.');
            return null;
        }
        try {
            $token = (new Factory())->withServiceAccount($file)->createAuth()->verifyIdToken($idToken);
            $claims = $token->claims()->all();
            if ($freshWithin !== null) {
                $authTime = $claims['auth_time'] ?? null;
                $authTime = $authTime instanceof \DateTimeInterface ? $authTime->getTimestamp() : (int) $authTime;
                if ($authTime <= 0 || $authTime < time() - $freshWithin) {
                    Log::info('[Identity] Firebase sign-in too old for this action');

                    return null;
                }
            }

            return $claims;
        } catch (\Throwable $e) {
            Log::info('[Identity] Firebase ID token rejected: ' . $e->getMessage());
            return null;
        }
    }
}
