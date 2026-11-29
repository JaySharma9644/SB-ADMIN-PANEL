<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use App\Models\DeliveryBoy;
use App\Models\Role;
use Closure;
use Illuminate\Http\Request;

/**
 * Status was checked at login only, so a deactivated staff member or a blocked,
 * rejected or removed rider kept working with the token they already had.
 * Checked on every request now; the token is revoked and the app is
 * told to log out, the same way EnsureCustomerActive does for customers.
 */
class EnsurePanelUserActive
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user('api');
        if (!$user instanceof Admin) {
            return $next($request);
        }

        // A user object built in memory may not carry status; the stored value decides.
        $status = $user->status ?? Admin::whereKey($user->getKey())->value('status');
        $blocked = (int) $status !== 1;
        if (!$blocked && (int) $user->role_id === (int) Role::$roleDeliveryBoy) {
            $status = (int) optional($user->deliveryBoy)->status;
            $blocked = in_array($status, [DeliveryBoy::$statusRejected, DeliveryBoy::$statusBlocked, DeliveryBoy::$statusRemoved], true);
        }

        if ($blocked) {
            if (method_exists($user, 'token') && $user->token()) {
                $user->token()->revoke();
            }
            return response()->json([
                'status'      => 0,
                'status_code' => 401,
                'logout'      => true,
                'message'     => __('account_deactivated'),
            ], 401);
        }

        return $next($request);
    }
}
