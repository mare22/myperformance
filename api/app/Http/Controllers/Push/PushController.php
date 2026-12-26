<?php

namespace App\Http\Controllers\Push;

use App\Domain\Nutrition\Support\Input;
use App\Domain\Push\Morning;
use App\Domain\Push\PushError;
use App\Domain\Push\Subscriptions;
use App\Domain\Push\Vapid;
use App\Http\Controllers\Controller;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The signed-in user's notification devices and morning notification. Never
 * takes a user id; a device id that is not the caller's is a 404.
 */
class PushController extends Controller
{
    /** GET /api/v1/push */
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->payload($this->user($request)));
    }

    /**
     * POST /api/v1/push/subscriptions {endpoint, keys: {p256dh, auth}, label?}: 201 for a new
     * device, 200 (replayed) when this browser was registered already (the endpoint is the key).
     */
    public function subscribe(Request $request): JsonResponse
    {
        $user = $this->user($request);
        if (! Vapid::configured()) {
            throw new PushError('not_configured', 'Notifications are not configured on this server yet.');
        }
        [$row, $existed] = Subscriptions::register($user, $request->only(['endpoint', 'keys', 'label']));

        return response()->json(['device' => self::device($row), 'replayed' => $existed, ...$this->payload($user)], $existed ? 200 : 201);
    }

    /** POST /api/v1/push/subscriptions/remove {endpoint}: this browser unsubscribed. */
    public function forget(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $data = Input::validate($request->all(), ['endpoint' => ['required', 'string', 'max:2048']]);
        $removed = Subscriptions::forget($user, $data['endpoint']);

        return response()->json(['removed' => $removed, ...$this->payload($user)]);
    }

    /** DELETE /api/v1/push/subscriptions/{subscription}: remove a device from the list. */
    public function destroy(Request $request, PushSubscription $subscription): JsonResponse
    {
        $subscription->delete();

        return response()->json($this->payload($this->user($request)));
    }

    /**
     * PATCH /api/v1/push/morning {enabled?, time?, updated_at?}: field by field; a stale
     * updated_at (the account's, as GET sent it) is 409 {code: stale, current}.
     */
    public function morning(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $data = Input::validate($request->all(), [
            'enabled' => ['sometimes', 'boolean'],
            'time' => ['sometimes', 'string', 'regex:/^([01][0-9]|2[0-3]):[0-5][0-9]$/'],
            'updated_at' => ['sometimes', 'nullable', 'date'],
        ]);
        if (isset($data['updated_at']) && $user->updated_at !== null
            && $user->updated_at->toIso8601String() !== Carbon::parse($data['updated_at'])->toIso8601String()) {
            return response()->json(['code' => 'stale', 'message' => 'The settings changed on another device.', 'current' => $this->payload($user)], 409);
        }
        if (array_key_exists('enabled', $data)) {
            $user->forceFill(['morning_push_enabled' => (bool) $data['enabled']]);
        }
        if (array_key_exists('time', $data)) {
            $user->forceFill(['morning_push_time' => $data['time']]);
        }
        $user->save();

        return response()->json($this->payload($user->refresh()));
    }

    /** POST /api/v1/push/test: one notification to every device of the caller, now. */
    /**
     * GET /api/v1/push/morning/preview: what the morning line would say now (the caller's own
     * To log count and today's session; nothing sent, the day not claimed).
     */
    public function preview(Request $request): JsonResponse
    {
        return response()->json(Morning::preview($this->user($request)));
    }

    public function test(Request $request): JsonResponse
    {
        return response()->json(Morning::test($this->user($request)));
    }

    /** @return array<string, mixed> */
    private function payload(User $user): array
    {
        $configured = Vapid::configured();

        return [
            'supported' => $configured,
            'reason' => $configured ? null : 'not_configured',
            'public_key' => $configured ? Vapid::publicKey() : null,
            'devices' => $user->pushSubscriptions()->orderBy('id')->get()->map(fn (PushSubscription $s) => self::device($s))->all(),
            'morning' => [
                'enabled' => (bool) $user->morning_push_enabled,
                'time' => (string) ($user->morning_push_time ?? '07:30'),
                'timezone' => $user->timezone,
                'last_sent_on' => $user->morning_push_sent_on?->format('Y-m-d'),
                'window_minutes' => (int) config('push.morning_window_minutes'),
            ],
            'updated_at' => $user->updated_at?->toIso8601String(),
            'max_devices' => (int) config('push.max_devices'),
        ];
    }

    /** @return array<string, mixed> never the endpoint or the keys */
    private static function device(PushSubscription $s): array
    {
        return [
            'id' => (int) $s->getKey(),
            'label' => $s->user_agent,
            'endpoint_hash' => Subscriptions::endpointHash((string) $s->endpoint),
            'service' => parse_url((string) $s->endpoint, PHP_URL_HOST),
            'created_at' => $s->created_at?->toIso8601String(),
            'last_success_at' => $s->last_success_at?->toIso8601String(),
            'last_failure_at' => $s->last_failure_at?->toIso8601String(),
            'failure_count' => (int) $s->failure_count,
        ];
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
