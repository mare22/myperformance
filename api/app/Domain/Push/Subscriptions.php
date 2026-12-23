<?php

declare(strict_types=1);

namespace App\Domain\Push;

use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The devices a user receives notifications on. The endpoint is the identity of a browser's
 * subscription (iOS hands out a new one whenever the subscription is recreated), so subscribing
 * again replaces, never duplicates: two rows for one phone would mean two notifications every
 * morning, which is the fastest way to have them turned off.
 *
 * **An endpoint belongs to whoever subscribed last on it.** Two accounts signed in one after the
 * other on the same browser get the same endpoint; keeping the first account's row would send
 * its notifications (its Za upis count, its session) to a device the second account now uses.
 * So subscribing takes the endpoint over: the same endpoint under any other account is deleted
 * (by endpoint and user_id <> the subscriber; nothing else of theirs is touched or revealed).
 *
 * The endpoint must be https on a known push service (config push.allowed_hosts): the server
 * POSTs to it, so it must never be an internal address.
 */
final class Subscriptions
{
    /**
     * @param  array{endpoint?: mixed, keys?: mixed, label?: mixed}  $input
     * @return array{0: PushSubscription, 1: bool} the row and whether it already existed
     *
     * @throws PushError invalid_subscription, endpoint_not_allowed, too_many_devices
     */
    public static function register(User $user, array $input): array
    {
        $endpoint = is_string($input['endpoint'] ?? null) ? trim($input['endpoint']) : '';
        self::assertAllowed($endpoint);
        $keys = is_array($input['keys'] ?? null) ? $input['keys'] : [];
        try {
            $p256dh = Base64Url::decode((string) ($keys['p256dh'] ?? ''));
            $auth = Base64Url::decode((string) ($keys['auth'] ?? ''));
            EcKeys::publicFromPoint($p256dh);
        } catch (InvalidArgumentException) {
            throw new PushError('invalid_subscription', 'The browser handed over a subscription that cannot be used.', 422);
        }
        if (strlen($auth) !== 16) {
            throw new PushError('invalid_subscription', 'The browser handed over a subscription that cannot be used.', 422);
        }
        $label = is_string($input['label'] ?? null) ? mb_substr(trim(strip_tags($input['label'])), 0, 120) : null;

        return DB::transaction(function () use ($user, $endpoint, $keys, $label): array {
            // an endpoint is one browser: it leaves any other account that had it
            DB::table('push_subscriptions')->where('endpoint', $endpoint)->where('user_id', '<>', $user->getKey())->delete();

            $existing = $user->pushSubscriptions()->where('endpoint', $endpoint)->first();
            if ($existing === null && $user->pushSubscriptions()->count() >= (int) config('push.max_devices')) {
                throw new PushError('too_many_devices', 'This account has the most devices it can have; remove one first.', 422);
            }
            $row = $existing ?? new PushSubscription;
            $row->forceFill(['user_id' => $user->getKey()])->fill([
                'endpoint' => $endpoint,
                'public_key' => (string) $keys['p256dh'],
                'auth_token' => (string) $keys['auth'],
                'content_encoding' => 'aes128gcm',
                'user_agent' => $label,
                'failure_count' => 0,
                'last_failure_at' => null,
                'expires_at' => null,
            ])->save();

            return [$row, $existing !== null];
        });
    }

    /** Forget the subscription with this endpoint (the browser unsubscribed); false if none. */
    public static function forget(User $user, string $endpoint): bool
    {
        return $user->pushSubscriptions()->where('endpoint', trim($endpoint))->delete() > 0;
    }

    /** A short public handle of an endpoint, so a browser can tell which device row is itself. */
    public static function endpointHash(string $endpoint): string
    {
        return substr(hash('sha256', $endpoint), 0, 16);
    }

    /** @throws PushError endpoint_not_allowed */
    public static function assertAllowed(string $endpoint): void
    {
        $parts = parse_url($endpoint);
        $host = is_array($parts) ? mb_strtolower((string) ($parts['host'] ?? '')) : '';
        $ok = is_array($parts) && ($parts['scheme'] ?? null) === 'https' && $host !== ''
            && ! isset($parts['user']) && ! isset($parts['pass']) && strlen($endpoint) <= 2048
            && (! isset($parts['port']) || (int) $parts['port'] === 443);
        if ($ok) {
            $ok = false;
            foreach ((array) config('push.allowed_hosts') as $allowed) {
                $allowed = mb_strtolower((string) $allowed);
                if ($host === $allowed || (str_starts_with($allowed, '*.') && str_ends_with($host, substr($allowed, 1)))) {
                    $ok = true;
                    break;
                }
            }
        }
        if (! $ok) {
            throw new PushError('endpoint_not_allowed', 'This browser\'s push service is not one this server sends to.', 422);
        }
    }
}
