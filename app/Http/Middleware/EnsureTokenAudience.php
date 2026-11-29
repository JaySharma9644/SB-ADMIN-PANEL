<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;

/**
 * A bearer token only works on the side that issued it.
 *
 * Customers (users table) and panel logins (admins table: admins, staff, branch users,
 * riders) share one Passport personal client, and Passport 12 resolves a token by its
 * numeric user id on whichever guard reads it. So customer 1's token was accepted on
 * the admin API as admin 1, the super admin, and the reverse.
 *
 * Tokens are now named by side ('panel' or 'customer') when issued, and checked here.
 * Tokens issued before that are still named 'authToken'. They keep working unless the
 * same id also exists on the other side, the only case where they are ambiguous; those
 * few have to log in again once.
 */
class EnsureTokenAudience
{
    public const PANEL = 'panel';
    public const CUSTOMER = 'customer';

    public function handle(Request $request, Closure $next, string $audience)
    {
        $guard = $audience === self::CUSTOMER ? 'api-customers' : 'api';
        $user = $request->bearerToken() ? $request->user($guard) : null;
        if (!$user || !method_exists($user, 'token')) {
            return $next($request);
        }

        $name = (string) ($user->token()->name ?? '');
        if ($name === $audience) {
            return $next($request);
        }
        if (in_array($name, [self::PANEL, self::CUSTOMER], true)) {
            return $this->refuse(); // a token from the other side
        }

        // Legacy token: refuse only when the id is taken on the other side too.
        $otherSide = $audience === self::CUSTOMER ? Admin::class : User::class;
        if ($otherSide::query()->whereKey($user->getKey())->exists()) {
            return $this->refuse();
        }

        return $next($request);
    }

    private function refuse()
    {
        return response()->json(['status' => 0, 'message' => 'Unauthenticated.', 'data' => []], 401);
    }
}
