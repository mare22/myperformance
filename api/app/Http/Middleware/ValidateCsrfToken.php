<?php

namespace App\Http\Middleware;

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken as BaseValidateCsrfToken;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Laravel's CSRF check, with the token cookie named by config/session.php (`xsrf_cookie`):
 * __Host-XSRF-TOKEN when the app is served over https, XSRF-TOKEN on plain http.
 *
 * Under a domain shared with other hosts, any of them can set a Domain=<parent> cookie that
 * shadows a plain XSRF-TOKEN (and so break every write with 419). Browsers refuse a __Host-
 * cookie that has a Domain attribute, lacks Secure or has a Path other than "/", so no other host
 * can set or shadow that one. The cookie is written with Path=/ and no Domain either way, and
 * Secure exactly when it carries the prefix.
 *
 * The SPA reads the cookie (web/src/api/http.ts) and sends it back as X-XSRF-TOKEN, which is
 * checked as Laravel checks it. Replaces Laravel's middleware in the web group and in Sanctum's
 * stateful API middleware (bootstrap/app.php, config/sanctum.php).
 */
class ValidateCsrfToken extends BaseValidateCsrfToken
{
    public static function cookieName(): string
    {
        return (string) config('session.xsrf_cookie');
    }

    /**
     * @param  Request  $request
     * @param  array<string, mixed>  $config
     */
    protected function newCookie($request, $config): Cookie
    {
        return new Cookie(
            self::cookieName(),
            $request->session()->token(),
            $this->availableAt(60 * $config['lifetime']),
            '/',
            null,
            (bool) ($config['secure'] ?? false),
            false,
            false,
            $config['same_site'] ?? null,
            $config['partitioned'] ?? false
        );
    }

    public static function serialized()
    {
        return EncryptCookies::serialized(self::cookieName());
    }
}
