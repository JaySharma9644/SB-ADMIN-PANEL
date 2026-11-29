<?php

use App\Helpers\CommonHelper;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function () {
            Route::prefix('customer')
                ->middleware(['api', 'resolve.language'])
                ->group(base_path('routes/customer.php'));

            Route::prefix('delivery_boy')
                ->middleware(['api', 'resolve.language'])
                ->group(base_path('routes/delivery_boy.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        // A store answers only on its own domains: APP_URL with its subdomains, plus
        // any listed in TRUSTED_HOSTS (comma separated). Not until installed: APP_URL is
        // written by the installer, which has to be reachable on the real domain first.
        $middleware->trustHosts(at: function () {
            if (!file_exists(storage_path('installed'))) {
                return [];
            }
            // Plain domains, matched whole: unquoted, shop.example.com also matched
            // shop.example.com.evil.net.
            $hosts = array_values(array_map(
                fn ($host) => '^' . preg_quote($host) . '$',
                array_filter(array_map('trim', explode(',', (string) config('app.trusted_hosts', ''))))
            ));
            $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);
            if ($appHost) {
                $hosts[] = '^(.+\.)?' . preg_quote($appHost) . '$';
            }
            return $hosts;
        }, subdomains: false);

        // The panel's login cookie is read before anything else, and is not encrypted: it is
        // already a signed token, and it must be readable before the session middleware runs.
        $middleware->encryptCookies(except: [\App\Http\Middleware\PanelTokenCookie::COOKIE]);
        $middleware->prepend(\App\Http\Middleware\PanelTokenCookie::class);

        $middleware->web(append: [
            \App\Http\Middleware\EnsureRequestIntegrity::class,
        ]);
        // First thing on every request: if the app is missing its .env or its
        // compiled assets, show the setup screen instead of trying to run.
        $middleware->prepend([
            \App\Http\Middleware\EnsureSetupRequirements::class,
        ]);

        $middleware->append([
            \App\Http\Middleware\TrustProxies::class,
        ]);

        $middleware->appendToGroup('web', [
            \App\Http\Middleware\SetLang::class,
        ]);

        // Payment-gateway webhooks / callbacks / redirects are server-to-server POSTs
        // (no session token) — exempt them from CSRF (Laravel 12 canonical config).
        $middleware->validateCsrfTokens(except: [
            'webhook/paypal',
            'paypal/return',
            'paypal/cancel',
            'webhook/stripe',
            'midtrans/callback',
            'cashfree/callback',
            'cashfree/redirect',
            'paytabs/callback',
            'paytabs/redirect',
            'phonepe/callback',
            'razorpay/webhook',
            'paystack/webhook',
            /* Every plugin webhook, once, so no plugin has to edit core to be
               reachable. A gateway or a carrier posting here has no session and no
               token to send, so CSRF would reject every callback — which fails
               silently from our side: the payment succeeds at the gateway and never
               settles here. Authenticity is established by the plugin instead, by
               signature where the provider offers one and by re-asking the provider
               where it does not. */
            'plugin/*',
        ]);

        $middleware->appendToGroup('api', [
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \App\Http\Middleware\ResolveLanguage::class,
            \App\Http\Middleware\DemoMode::class,
        ]);

        $middleware->alias([
            'auth' => \App\Http\Middleware\Authenticate::class,
            'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
            'auth.customer' => \App\Http\Middleware\CustomerUserProvider::class,
            'token.audience' => \App\Http\Middleware\EnsureTokenAudience::class,
            'panel.permission' => \App\Http\Middleware\EnsurePanelPermission::class,
            'panel.active' => \App\Http\Middleware\EnsurePanelUserActive::class,
            'panel.rider' => \App\Http\Middleware\EnsureRider::class,
            'customer.active' => \App\Http\Middleware\EnsureCustomerActive::class,
            'lang' => \App\Http\Middleware\SetLang::class,
            'resolve.language' => \App\Http\Middleware\ResolveLanguage::class,
            'branch.scope' => \App\Http\Middleware\EnsureBranchScope::class,
            // Answers 304 on the few large, rarely-changing customer GETs that carry it.
            'conditional' => \App\Http\Middleware\ConditionalResponse::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(function (Request $request, \Throwable $e) {
            if ($request->is('api/*') || $request->is('customer/*') || $request->is('delivery_boy/*')) {
                return $request->expectsJson() || $request->hasHeader('Authorization');
            }

            return $request->expectsJson();
        });

        // A second callback for a payment that is already recorded hits the unique
        // txn_key before any money moves. Answer 200 so the gateway stops retrying.
        $exceptions->render(function (\Illuminate\Database\UniqueConstraintViolationException $e, Request $request) {
            if (!str_contains($e->getMessage(), 'txn_key')) {
                return null;
            }
            Log::info('duplicate payment callback ignored', ['path' => $request->path()]);
            return CommonHelper::responseSuccess('payment_already_processed');
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('delivery_boy/*') && !$request->expectsJson() && !$request->hasHeader('Authorization')) {
                return response(view('welcome'), 200);
            }
        });

        $exceptions->render(function (HttpException $e, Request $request) {
            if ($request->is('delivery_boy/*') && !$request->expectsJson() && !$request->hasHeader('Authorization')) {
                return response(view('welcome'), 200);
            }
        });
    })
    ->booted(function () {
        // very first SPA page load. Skip entirely when there's no .env yet — the
        // EnsureSetupRequirements middleware handles that case with a setup screen.
        if (file_exists(base_path('.env')) && empty(config('app.key'))) {
        
            $key = 'base64:' . base64_encode(random_bytes(32));
            $envWritten = false;
            try {
                (new \Brotzka\DotenvEditor\DotenvEditor())->changeEnv(['APP_KEY' => $key]);
                $envWritten = true;
            } catch (\Throwable $e) {
                Log::error('[AppKey] .env write failed: ' . $e->getMessage());
            }

            @unlink(base_path('bootstrap/cache/config.php'));
            putenv('APP_KEY=' . $key);
            $_ENV['APP_KEY'] = $key;
            config(['app.key' => $key]);
        }

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // AI calls cost the store money per request, so they get their own, tighter limit.
        RateLimiter::for('ai', function (Request $request) {
            return Limit::perMinute(20)->by('ai:' . ($request->user()?->id ?: $request->ip()));
        });

        /* Anonymous auth, OTP and paid lookups. Each counts per
           IP and, where the request names one, per target (email or phone), so neither a
           single address nor a single victim can be hammered. The answer stays in the
           apps' usual JSON shape. */
        $tooMany = fn () => fn (Request $request, array $headers) => response()->json(
            ['status' => 0, 'message' => __('too_many_attempts_try_again_later'), 'data' => []], 429, $headers
        );
        /* One limit per account the request names, so a made-up email next to a real phone
           number cannot buy a fresh allowance, and two people in one country never share one.
           A request naming nothing is left to its per-IP limit. */
        $targets = function (Request $request): array {
            $digits = fn ($v) => preg_replace('/\D+/', '', (string) $v);
            // The controller reads 0091 and +91 as one code, so these count as one too.
            $cc = ltrim($digits($request->input('country_code')), '0');
            $id = trim((string) $request->input('id'));
            $out = [];
            if ($id !== '') {
                $out[] = str_contains($id, '@') ? \Illuminate\Support\Str::ascii(mb_strtolower($id)) : $cc . $digits($id);
            }
            if (trim((string) $request->input('mobile')) !== '') {
                $out[] = $cc . $digits($request->input('mobile'));
            }
            if (trim((string) $request->input('phone')) !== '') {
                $out[] = $digits($request->input('phone'));
            }
            if (trim((string) $request->input('email')) !== '') {
                // Folded to ASCII: an accented spelling reaches the same account.
                $out[] = \Illuminate\Support\Str::ascii(mb_strtolower(trim((string) $request->input('email'))));
            }
            if (trim((string) $request->input('token')) !== '') {
                $out[] = (string) $request->input('token');
            }
            return array_values(array_unique(array_map('sha1', array_filter($out, fn ($v) => $v !== ''))));
        };
        $limits = function (Request $request, string $name, int $perIp, int $perTarget) use ($tooMany, $targets): array {
            $list = [Limit::perMinute($perIp)->by($name . '-ip:' . $request->ip())->response($tooMany())];
            foreach ($targets($request) as $target) {
                $list[] = Limit::perMinutes(10, $perTarget)->by($name . '-target:' . $target)->response($tooMany());
            }
            return $list;
        };

        // Logins, registers and password resets.
        RateLimiter::for('auth-attempts', fn (Request $request) => $limits($request, 'auth', 20, 10));

        // Routes that check a one-time code. The code's own counter (CodeAttempts) holds the
        // account-wide budget; a per-address limit here let strangers spend it from a few
        // addresses and lock the owner out, so this one counts per address and sender.
        RateLimiter::for('code-check', function (Request $request) use ($tooMany, $targets) {
            $list = [Limit::perMinute(20)->by('code-ip:' . $request->ip())->response($tooMany())];
            foreach ($targets($request) as $target) {
                $list[] = Limit::perMinutes(10, 10)->by('code-target:' . $target . ':' . sha1((string) $request->ip()))->response($tooMany());
            }

            return $list;
        });

        // Anything that sends an SMS or an email: each one costs money or reputation.
        RateLimiter::for('otp-send', fn (Request $request) => $limits($request, 'otp', 5, 5));

        // Gateways and carriers retry, so this is generous; it only stops a flood from one address.
        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(300)->by('webhook:' . $request->ip()));

        // Each of these calls a gateway, and a failed one writes a row.
        // Guesses at a logged-in user's current password: five in ten minutes.
        RateLimiter::for('password-check', function (Request $request) use ($tooMany) {
            $who = $request->user()?->getMorphClass() . ':' . ($request->user()?->id ?: $request->ip());

            return [
                Limit::perMinutes(10, 5)->by('password-check:' . $who)->response($tooMany()),
                Limit::perMinute(20)->by('password-check-ip:' . $request->ip())->response($tooMany()),
            ];
        });

        // Verification mail to an address the customer types: ten a day per account.
        RateLimiter::for('email-change', function (Request $request) use ($tooMany) {
            return Limit::perDay(10)->by('email-change:' . ($request->user()?->id ?: $request->ip()))->response($tooMany());
        });

        RateLimiter::for('payments', function (Request $request) use ($tooMany) {
            return Limit::perMinute(30)->by('payments:' . ($request->user()?->id ?: $request->ip()))->response($tooMany());
        });

        // Map and serviceability lookups: the Google key behind them is paid per call.
        RateLimiter::for('lookups', function (Request $request) use ($tooMany) {
            return Limit::perMinute(60)->by('lookup:' . ($request->user()?->id ?: $request->ip()))->response($tooMany());
        });
    })
    ->create();
