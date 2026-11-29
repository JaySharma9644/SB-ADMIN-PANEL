<?php

namespace App\Support;

use App\Http\Middleware\EnsureTokenAudience;
use App\Models\Admin;
use App\Models\User;

/**
 * Broadcast auth tries each guard on a channel, and a bearer token can resolve on a guard it
 * was not issued for: a customer token as the admin with the same id. The route's audience
 * check covers only its own guard, so each channel asks here which side the token is from.
 */
final class ChannelAudience
{
    public static function isPanel($user): bool
    {
        return $user instanceof Admin && self::tokenFits($user, EnsureTokenAudience::PANEL, User::class);
    }

    public static function isCustomer($user): bool
    {
        return $user instanceof User && self::tokenFits($user, EnsureTokenAudience::CUSTOMER, Admin::class);
    }

    private static function tokenFits($user, string $audience, string $otherSide): bool
    {
        $token = method_exists($user, 'token') ? $user->token() : null;
        if (!$token) {
            return true; // a web session, already this side's own login
        }
        $name = (string) ($token->name ?? '');
        if ($name === $audience) {
            return true;
        }
        if (in_array($name, [EnsureTokenAudience::PANEL, EnsureTokenAudience::CUSTOMER], true)) {
            return false;
        }

        // A token from before audiences existed: fine unless the id is taken on the other side.
        return !$otherSide::whereKey($user->getKey())->exists();
    }
}
