<?php

declare(strict_types=1);

namespace App\Domain\Push;

use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Sends one Declarative Web Push document to a user's devices:
 * encrypted per device (Aes128Gcm), signed with the app's VAPID key, posted to the
 * device's push service.
 *
 * - 201/200/202: delivered to the push service; the row's last_success_at moves, failures reset.
 * - 404/410: the device unsubscribed, was wiped or the app was removed from the home screen; the
 *   row is deleted on the spot (keeping it means failing forever against a dead URL).
 * - anything else: counted on the row (failure_count, last_failure_at) and reported, never thrown.
 *
 * Endpoints are re-checked against push.allowed_hosts before every request.
 */
final class Sender
{
    /**
     * The Declarative Web Push document (the payload *is* the notification): `web_push: 8030`
     * tells the browser to render it itself, with no service worker and no script running.
     *
     * @return array<string, mixed>
     */
    public static function declarative(string $title, string $body, string $navigate, ?int $badge = null, ?string $tag = null): array
    {
        $notification = ['title' => $title, 'body' => $body, 'navigate' => $navigate, 'lang' => app()->getLocale(), 'dir' => 'ltr'];
        if ($badge !== null) {
            $notification['app_badge'] = $badge;
        }
        if ($tag !== null) {
            $notification['tag'] = $tag;
        }

        return ['web_push' => 8030, 'notification' => $notification];
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array{ttl?: int, topic?: string, urgency?: string}  $options
     * @return array{devices: int, sent: int, removed: int, failed: int, results: list<array{id: int, status: int, ok: bool, removed?: bool}>}
     */
    public static function toUser(User $user, array $document, array $options = []): array
    {
        Vapid::configured() || throw new PushError('not_configured', 'Notifications are not configured on this server yet.');
        $results = [];
        foreach ($user->pushSubscriptions()->orderBy('id')->get() as $subscription) {
            $results[] = self::toDevice($subscription, $document, $options);
        }

        return [
            'devices' => count($results),
            'sent' => count(array_filter($results, fn ($r) => $r['ok'])),
            'removed' => count(array_filter($results, fn ($r) => $r['removed'] ?? false)),
            'failed' => count(array_filter($results, fn ($r) => ! $r['ok'] && ! ($r['removed'] ?? false))),
            'results' => $results,
        ];
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array{ttl?: int, topic?: string, urgency?: string}  $options
     * @return array{id: int, status: int, ok: bool, removed?: bool}
     */
    public static function toDevice(PushSubscription $subscription, array $document, array $options = []): array
    {
        $id = (int) $subscription->getKey();
        $payload = (string) json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($payload) > (int) config('push.max_payload_bytes')) {
            throw new InvalidArgumentException('the notification is larger than a push service takes');
        }
        try {
            Subscriptions::assertAllowed((string) $subscription->endpoint);
            $body = Aes128Gcm::encrypt($payload, Base64Url::decode((string) $subscription->public_key), Base64Url::decode((string) $subscription->auth_token));
        } catch (PushError|InvalidArgumentException) {
            // a row that can never be sent to (a host no longer allowed, keys that do not decode)
            $subscription->delete();

            return ['id' => $id, 'status' => 0, 'ok' => false, 'removed' => true];
        }

        $headers = [
            'Content-Encoding' => 'aes128gcm',
            'TTL' => (string) ($options['ttl'] ?? 3600),
            'Urgency' => $options['urgency'] ?? 'normal',
            ...Vapid::headers((string) $subscription->endpoint),
        ];
        if (isset($options['topic'])) {
            $headers['Topic'] = $options['topic']; // a newer message with the topic replaces an undelivered one
        }

        try {
            // never a redirect: the allowlist judged this endpoint only, and a 3xx would carry the
            // body and the VAPID token to wherever it points (an internal address included); a 3xx
            // is a failure that counts, like any other non-2xx
            $response = Http::withHeaders($headers)->timeout((int) config('push.timeout_seconds'))->withoutRedirecting()
                ->withBody($body, 'application/octet-stream')->post((string) $subscription->endpoint);
            $status = $response->status();
        } catch (ConnectionException) {
            $status = 0;
        } catch (Throwable $e) {
            report($e);
            $status = 0;
        }

        if ($status >= 200 && $status < 300) {
            $subscription->forceFill(['last_success_at' => now(), 'failure_count' => 0])->save();

            return ['id' => $id, 'status' => $status, 'ok' => true];
        }
        if ($status === 404 || $status === 410) {
            $subscription->delete();

            return ['id' => $id, 'status' => $status, 'ok' => false, 'removed' => true];
        }
        $subscription->forceFill(['last_failure_at' => now(), 'failure_count' => (int) $subscription->failure_count + 1])->save();
        Log::warning('Web Push not delivered', ['user_id' => $subscription->user_id, 'subscription_id' => $id, 'status' => $status]);

        return ['id' => $id, 'status' => $status, 'ok' => false];
    }
}
