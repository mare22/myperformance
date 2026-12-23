<?php

namespace App\Session;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Session\CacheBasedSessionHandler;

/**
 * Sessions in a cache store (Redis), with a time to live that follows who holds the session:
 *
 *  - nobody signed in (an anonymous visitor, the CSRF cookie, a login waiting for its 2FA code):
 *    `session.anonymous_lifetime` (15 min). Anyone on the internet can create these, so they must
 *    not pile up for months;
 *  - signed in without "remember me": `session.signed_in_lifetime` (12 h of inactivity);
 *  - signed in with "remember me": `session.lifetime` (90 days). Even then the remember-me cookie
 *    restores a session that is gone (expired or evicted).
 *
 * Every request writes the session again, so each TTL counts from the last request. The handler
 * reads the payload it is given (the Store's serialized attributes) to decide; a payload it cannot
 * read is treated as anonymous, which fails short rather than long.
 */
class TieredCacheSessionHandler extends CacheBasedSessionHandler
{
    /** The session key Illuminate\Auth\SessionGuard uses: login_{guard}_{sha1 of the class}. */
    private const SIGNED_IN_KEY = '/^login_[A-Za-z0-9_-]+_[0-9a-f]{40}$/';

    public function __construct(
        Repository $cache,
        int $rememberedMinutes,
        private readonly int $signedInMinutes,
        private readonly int $anonymousMinutes,
        private readonly ?Encrypter $encrypter = null,
    ) {
        parent::__construct($cache, $rememberedMinutes);
    }

    public function write($sessionId, $data): bool
    {
        return $this->cache->put($sessionId, $data, $this->minutesFor($data) * 60);
    }

    /** How long a session with this payload lives, in minutes. */
    public function minutesFor(string $data): int
    {
        $attributes = $this->decode($data);

        if (! $this->signedIn($attributes)) {
            return $this->anonymousMinutes;
        }

        // SessionCookieFollowsRemember::SESSION_KEY ("auth.remember"), stored nested by the Store.
        $remembered = ($attributes['auth']['remember'] ?? false) === true;

        return $remembered ? (int) $this->minutes : $this->signedInMinutes;
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     */
    private function signedIn(array $attributes): bool
    {
        foreach ($attributes as $key => $value) {
            if (is_string($key) && $value !== null && preg_match(self::SIGNED_IN_KEY, $key) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The Store's attributes: PHP-serialized (or JSON with session.serialization=json), encrypted
     * first when session.encrypt is on. Objects are never instantiated here.
     *
     * @return array<array-key, mixed>
     */
    private function decode(string $data): array
    {
        if ($this->encrypter !== null) {
            try {
                $data = $this->encrypter->decrypt($data, false);
            } catch (DecryptException) {
                return [];
            }
        }

        $decoded = str_starts_with($data, '{')
            ? json_decode($data, true)
            : @unserialize($data, ['allowed_classes' => false]);

        return is_array($decoded) ? $decoded : [];
    }
}
