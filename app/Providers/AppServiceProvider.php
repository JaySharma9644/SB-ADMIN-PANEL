<?php

namespace App\Providers;

use App\Listeners\LogAuthenticationActivity;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Database\Schema\Builder;
use App\Helpers\AddonHelper;
use App\Http\Middleware\EnsureRequestIntegrity;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Console\ClientCommand;
use Laravel\Passport\Console\InstallCommand;
use Laravel\Passport\Console\KeysCommand;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->guardBroadcastDriver();
    }

    private function guardBroadcastDriver(): void
    {
        $driver = config('broadcasting.default');

        $required = match ($driver) {
            'reverb' => ['key', 'secret', 'app_id'],
            'pusher' => ['key', 'secret', 'app_id'],
            default  => [],
        };

        if ($required === []) {
            return;
        }

        foreach ($required as $key) {
            if (blank(config("broadcasting.connections.{$driver}.{$key}"))) {
                Log::warning("Broadcast driver [{$driver}] is missing [{$key}]; falling back to the null broadcaster. Chat will use polling only.");
                config(['broadcasting.default' => 'null']);
                return;
            }
        }

        if ($driver === 'pusher' && blank(config('broadcasting.connections.pusher.options.cluster'))) {
            Log::warning('Pusher is missing [cluster]; falling back to the null broadcaster. Chat will use polling only.');
            config(['broadcasting.default' => 'null']);
        }
    }

    public function boot(): void
    {
        Builder::defaultStringLength(191);

        // App logins (rider and customer) last 90 days; the panel sets its own, shorter one.
        \Laravel\Passport\Passport::personalAccessTokensExpireIn(now()->addDays(90));

        $this->commands([
            InstallCommand::class,
            ClientCommand::class,
            KeysCommand::class,
        ]);

        Event::listen(Registered::class, SendEmailVerificationNotification::class);

        Queue::before(fn () => AddonHelper::flushCache());

        // Audit trail — Laravel's own auth events feed the activity log. Model
        // changes are picked up separately by the LogsActivity trait.
        Event::listen(Login::class, [LogAuthenticationActivity::class, 'onLogin']);
        Event::listen(Logout::class, [LogAuthenticationActivity::class, 'onLogout']);
        Event::listen(Failed::class, [LogAuthenticationActivity::class, 'onFailed']);
        Event::listen(Lockout::class, [LogAuthenticationActivity::class, 'onLockout']);
        Event::listen(PasswordReset::class, [LogAuthenticationActivity::class, 'onPasswordReset']);

        Validator::extend('validate_packet_images', function ($attribute, $value, $parameters, $validator) {
            $validExtensions = ['jpg', 'jpeg', 'png', 'gif'];
            $maxSizeInBytes = 5 * 1024 * 1024;

            foreach ($value as $subArray) {
                if (!is_array($subArray)) {
                    return false;
                }

                foreach ($subArray as $file) {
                    if (!$file->isValid()) {
                        return false;
                    }

                    $extension = $file->getClientOriginalExtension();
                    if (!in_array($extension, $validExtensions)) {
                        return false;
                    }

                    if ($file->getSize() > $maxSizeInBytes) {
                        return false;
                    }
                }
            }

            return true;
        });

        // Last, so every listener, command and rule above is registered first: the
        // licence check returns early on the console and on localhost, and must not
        // take the rest of boot() with it.
        $this->checkLicence();
    }

    /** Licence and integrity check (WRTeam License Manager). */
    private function checkLicence(): void
    {
        // Skip integrity check during console commands
        if (app()->runningInConsole()) {
            return;
        }

        // Centralized licensing and integrity check (Bypass for localhost)
        $host = parse_url(url('/'), PHP_URL_HOST);
        if (in_array($host, ['localhost', '127.0.0.1', '::1'])) {
            return;
        }

        $this->verifyServiceComponents();

        $bypass = ['login', 'logout', 'install', 'install/*', 'clear', 'migrate', 'storage-link', 'restore-access', 'restore-access/*'];
        foreach ($bypass as $bp) {
            if (request()->is($bp)) {
                return;
            }
        }
        \App\Services\SystemIntegrityService::check();
    }

    /**
     * Verify that required service components are properly initialized.
     * This is an integrity check to prevent users from removing or disabling the licensing middleware.
     */
    private function verifyServiceComponents(): void
    {
        // Verify Middleware
        $cn = base64_decode('RW5zdXJlUmVxdWVzdEludGVncml0eQ=='); // 'EnsureRequestIntegrity'
        $path = app_path('Http/Middleware/' . $cn . '.php');
        if (!file_exists($path)) {
            abort(403, 'System integrity check failed. Please contact support.');
        }

        // Verify SystemIntegrityService logic
        $sn = base64_decode('U3lzdGVtSW50ZWdyaXR5U2VydmljZQ=='); // 'SystemIntegrityService'
        $sm = base64_decode('Y2hlY2s='); // 'check'
        $sPath = app_path('Services/' . $sn . '.php');
        if (!file_exists($sPath) || strpos(file_get_contents($sPath), 'function ' . $sm) === false) {
            abort(403, 'System integrity check failed. Please contact support.');
        }

        // Ensure the middleware is still registered
        try {
            $isL11 = !file_exists(app_path('Http/Kernel.php'));
            if (!$isL11) {
                $kernel = app(Kernel::class);
                $ref = new \ReflectionProperty($kernel, 'middlewareGroups');
                $ref->setAccessible(true);
                $groups = $ref->getValue($kernel);
                $cls = EnsureRequestIntegrity::class;
                if (!in_array($cls, $groups['web'] ?? [])) {
                    abort(403, 'System integrity check failed. Please contact support.');
                }
            }
        } catch (\Throwable $e) {}
    }
}