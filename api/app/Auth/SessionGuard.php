<?php

namespace App\Auth;

use Illuminate\Auth\SessionGuard as BaseSessionGuard;
use Illuminate\Support\Facades\Date;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Laravel's session guard with the remember-me cookie named by config/session.php
 * (`remember_cookie` + the guard's name): `__Host-mp_remember_{guard}` when the app is served
 * over https, `mp_remember_{guard}` on plain http.
 *
 * A browser accepts a __Host- cookie only with Secure, Path=/ and no Domain, so no other host
 * under the same registrable domain can set or shadow it. The cookie is therefore always written
 * (and deleted) with Path=/ and no Domain, and Secure exactly when it carries the prefix,
 * whatever else the session config says.
 *
 * Registered as the auth driver "mp-session" (FortifyServiceProvider, config/auth.php).
 */
class SessionGuard extends BaseSessionGuard
{
    /**
     * The session key stays Laravel's own (login_web_<sha1 of Laravel's class>), so sessions and
     * App\Session\TieredCacheSessionHandler see the same key as under Laravel's own guard.
     */
    public function getName()
    {
        return 'login_'.$this->name.'_'.sha1(BaseSessionGuard::class);
    }

    public function getRecallerName()
    {
        return config('session.remember_cookie').$this->name;
    }

    /**
     * @param  string  $value
     */
    protected function createRecaller($value)
    {
        return $this->recallerCookie($value, Date::now()->addMinutes($this->getRememberDuration())->getTimestamp());
    }

    protected function clearUserDataFromStorage()
    {
        $this->session->remove($this->getName());

        $this->getCookieJar()->unqueue($this->getRecallerName());

        if (! is_null($this->recaller())) {
            $this->getCookieJar()->queue($this->recallerCookie(null, Date::now()->subYears(5)->getTimestamp()));
        }
    }

    private function recallerCookie(?string $value, int $expires): Cookie
    {
        return new Cookie(
            $this->getRecallerName(),
            $value,
            $expires,
            '/',
            null,
            (bool) config('session.secure'),
            true,
            false,
            config('session.same_site'),
        );
    }
}
