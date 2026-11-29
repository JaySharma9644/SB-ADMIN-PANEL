<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * The installer API only exists until the store is installed. Once storage/installed
 * is written, every /api/install/* call answers 404: re-running the database step on a
 * live store would rewrite .env and replace the super admin.
 */
class EnsureNotInstalled
{
    public function handle(Request $request, Closure $next)
    {
        if (file_exists(storage_path('installed'))) {
            abort(404);
        }

        return $next($request);
    }
}
