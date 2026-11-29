<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use App\Models\Role;
use Closure;
use Illuminate\Http\Request;

/**
 * Super admin only. For maintenance tools on the web session (log viewer, storage
 * link, migrations): every panel login, riders and branch users included, gets a web
 * session, so plain `auth` is not enough.
 */
class EnsureSuperAdmin
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (!$user instanceof Admin || (int) $user->role_id !== (int) Role::$roleSuperAdmin) {
            abort(403);
        }
        // Token logouts, deactivation and password changes leave this session behind.
        $hash = $request->hasSession() ? $request->session()->get('panel_password_hash') : null;
        if ((int) ($user->status ?? 1) !== 1 || ($hash !== null && !hash_equals((string) $hash, hash('sha256', (string) $user->password)))) {
            \Illuminate\Support\Facades\Auth::guard('web')->logout();
            abort(403);
        }

        return $next($request);
    }
}
