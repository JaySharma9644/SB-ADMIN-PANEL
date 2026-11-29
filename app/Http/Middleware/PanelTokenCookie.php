<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The web panel's login lives in an httpOnly cookie, out of reach of any script on the
 * page; it used to sit in localStorage. This turns that cookie
 * into the usual Bearer header, so every guard and check behind it works unchanged.
 * Apps send their own Authorization header and never pass through here.
 *
 * A cookie goes along on its own, so a request that changes something is believed only
 * if it comes from this site: SameSite=Strict, plus the Origin or Referer check below.
 */
class PanelTokenCookie
{
    public const COOKIE = 'panel_token';
    public const WEB_HEADER = 'X-Panel-Web';

    public function handle(Request $request, Closure $next)
    {
        $token = (string) $request->cookies->get(self::COOKIE, '');

        if ($token !== '' && !$request->headers->has('Authorization')
            && $request->is('api/*', 'delivery_boy/*')
            && !$this->isPageLoad($request)
            && ($request->isMethodSafe() || $this->fromThisSite($request))) {
            $request->headers->set('Authorization', 'Bearer ' . $token);
        }

        return $next($request);
    }

    /**
     * A browser opening or reloading a page, not the panel calling the API. /delivery_boy/*
     * serves both, and only an unauthenticated page load gets the panel's HTML, so this
     * must not look logged in: F5 on a rider page would show raw JSON.
     */
    private function isPageLoad(Request $request): bool
    {
        $mode = (string) $request->headers->get('Sec-Fetch-Mode');
        if ($mode !== '') {
            return $mode === 'navigate';
        }

        return !$request->ajax() && !$request->expectsJson() && $request->acceptsHtml();
    }

    private function fromThisSite(Request $request): bool
    {
        $source = (string) ($request->headers->get('Origin') ?: $request->headers->get('Referer'));
        if ($source === '') {
            return false;
        }
        $host = parse_url($source, PHP_URL_HOST);
        $port = parse_url($source, PHP_URL_PORT);

        return $host && strcasecmp($host . ($port ? ':' . $port : ''), $request->getHttpHost()) === 0;
    }

    public static function make(string $token, ?\DateTimeInterface $expires): Cookie
    {
        return Cookie::create(self::COOKIE, $token, $expires ?? 0, '/', null, self::secure(), true, false, Cookie::SAMESITE_STRICT);
    }

    public static function forget(): Cookie
    {
        return Cookie::create(self::COOKIE, '', 1, '/', null, self::secure(), true, false, Cookie::SAMESITE_STRICT);
    }

    private static function secure(): bool
    {
        return request()->isSecure() || str_starts_with(strtolower((string) config('app.url')), 'https://');
    }
}
