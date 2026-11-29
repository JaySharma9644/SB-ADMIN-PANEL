<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Wrong guesses at a one-time code (SMS or email). The guess is counted before it is
 * compared, so guesses sent together cannot all get through on one reading of the count.
 *
 * Five from one address stop that address for 15 minutes. Twenty from anywhere stop every
 * address that has guessed wrong, so a six-digit code cannot be walked through from many
 * addresses, while strangers guessing cannot lock out an owner who types the right
 * code. Fifty from anywhere burn the code itself: no address, a fresh one included,
 * can use it any more, and the owner asks for a new one. The owner is never locked
 * out of the account, only of that one code, and a guesser has to start over against a new
 * code, so the total number of compared guesses per code is bounded.
 *
 * Counted in the database with one atomic statement, so guesses sent together cannot share
 * one reading of the count. The default file cache incremented without a lock.
 * Callers key the count by the record the code belongs to (the account, the order line),
 * never by what was typed: an accented spelling of an address found the same account under
 * MySQL's collation but got a fresh counter.
 */
final class CodeAttempts
{
    private const LIMIT_PER_CLIENT = 5;
    private const LIMIT_PER_TARGET = 20;
    private const LIMIT_PER_CODE = 50;
    private const MINUTES = 15;
    // A burnt code stays burnt for as long as any code lives (order OTPs last until delivery).
    private const CODE_MINUTES = 60 * 24 * 30;

    public static function matches(string $target, string $given, string $expected): bool
    {
        $id = sha1(strtolower(self::foldDigits(trim($target))));
        $clientKey = 'code_attempts:' . $id . ':' . sha1((string) request()->ip());
        // Both account counters are per issued code: when the owner asks for a new code, it
        // starts with a fresh budget, and a burnt one stays burnt.
        $code = hash('sha256', $id . '|' . $expected);
        $targetKey = 'code_attempts:' . $id . ':' . $code;
        $codeKey = 'code_attempts:' . $id . ':code:' . $code;

        // This address first. Once it is over its own limit it is refused without touching the
        // account's count, so one address cannot spend the account's budget.
        $perClient = self::count($clientKey);
        if ($perClient > self::LIMIT_PER_CLIENT) {
            return false;
        }
        // The account's budget, for addresses that already guessed wrong. Twenty wrong guesses
        // from anywhere used to stop the code for everyone, its owner too, so a few addresses
        // could lock the owner out for 15 minutes. An address with no wrong guess on this code
        // still gets its try; one that fails is then held by the account limit as well.
        if ($perClient > 1 && self::peek($targetKey) >= self::LIMIT_PER_TARGET) {
            return false;
        }
        // The code's own budget, for every address. Spread one guess each over many
        // addresses and the code is burnt before the guesses add up; the owner asks for a new one.
        if (self::count($codeKey, self::CODE_MINUTES) > self::LIMIT_PER_CODE) {
            return false;
        }
        self::count($targetKey);

        if ($expected !== '' && $given !== '' && hash_equals($expected, self::foldDigits($given))) {
            self::forget($clientKey);
            self::forget($targetKey);
            self::forget($codeKey);

            return true;
        }

        return false;
    }

    /**
     * Any script's decimal digits as ASCII. A case-insensitive MySQL collation matched a
     * full-width or Arabic-Indic spelling of a phone number to the same row, while the counter
     * key, built from the typed string, was a fresh one.
     */
    public static function foldDigits(string $value): string
    {
        return (string) preg_replace_callback('/\p{Nd}/u', function ($m) {
            if (class_exists(\IntlChar::class)) {
                $digit = \IntlChar::charDigitValue($m[0]);

                return $digit >= 0 ? (string) $digit : $m[0];
            }
            $cp = mb_ord($m[0], 'UTF-8');
            foreach ([0x30, 0x660, 0x6F0, 0x966, 0x9E6, 0xFF10] as $zero) {
                if ($cp >= $zero && $cp <= $zero + 9) {
                    return (string) ($cp - $zero);
                }
            }

            return $m[0];
        }, $value);
    }

    private static function peek(string $key): int
    {
        $key = sha1($key);
        try {
            return (int) DB::table('code_attempts')->where('key', $key)->where('expires_at', '>=', now())->value('count');
        } catch (\Illuminate\Database\QueryException $e) {
            return (int) Cache::get('code_attempts:' . $key, 0);
        }
    }

    private static function count(string $key, int $minutes = self::MINUTES): int
    {
        $key = sha1($key);
        $now = now();
        try {
            DB::statement(
                'INSERT INTO code_attempts (`key`, `count`, `expires_at`) VALUES (?, 1, ?)
                 ON DUPLICATE KEY UPDATE `count` = IF(`expires_at` < ?, 1, `count` + 1),
                 `expires_at` = IF(`expires_at` < ?, VALUES(`expires_at`), `expires_at`)',
                [$key, $now->copy()->addMinutes($minutes), $now, $now]
            );

            return (int) DB::table('code_attempts')->where('key', $key)->value('count');
        } catch (\Illuminate\Database\QueryException $e) {
            // Before the 1.6.0 migration has run.
            Cache::add('code_attempts:' . $key, 0, $now->copy()->addMinutes($minutes));

            return (int) Cache::increment('code_attempts:' . $key);
        }
    }

    private static function forget(string $key): void
    {
        $key = sha1($key);
        try {
            DB::table('code_attempts')->where('key', $key)->delete();
        } catch (\Illuminate\Database\QueryException $e) {
            Cache::forget('code_attempts:' . $key);
        }
    }
}
