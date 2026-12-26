<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Jobs\DeriveDailyLoadJob;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The signed-in user's own profile. There is no id in the path: a user can only ever read and
 * change themselves here.
 */
class UserController extends Controller
{
    /** GET /api/v1/user - also with a temporary password still to replace (the SPA needs to know). */
    public function show(Request $request): UserResource
    {
        return new UserResource($this->user($request));
    }

    /**
     * PATCH /api/v1/user - name, locale, timezone, week_start.
     *
     * A new time zone applies from now on. "Today", the week in progress and the hour of the
     * morning message are read from it on every request, and the load curve, which is stored up
     * to the user's today, is rebuilt here. The days already written do not move, and should
     * not: they are calendar days as they were lived (an activity keeps the wall clock of where
     * it happened, a meal or a check-in the day it was logged on), not instants to convert.
     */
    public function update(UpdateProfileRequest $request): UserResource
    {
        $user = $this->user($request);
        $user->fill($request->validated())->save();

        if ($user->wasChanged('timezone')) {
            // The save stands without it: mp:daily-loads rebuilds the curve at the next local
            // midnight. A statement, not an arrow function: the job is sent when the pending
            // dispatch goes out of scope, and that has to happen in here to be caught.
            rescue(function () use ($user): void {
                DeriveDailyLoadJob::dispatch((int) $user->getKey());
            });
        }

        return new UserResource($user);
    }

    /**
     * POST /api/v1/user/onboarding - the first-run setup is over (finished or skipped). The first
     * call stamps the moment; any later one changes nothing. Nothing is gated on it: the stamp
     * only tells the app to open on Today from now on. An account that is through it already is
     * answered without a write, so this also works while the column's migration has yet to run.
     */
    public function completeOnboarding(Request $request): UserResource
    {
        $user = $this->user($request);

        if (! $user->isOnboarded()) {
            // only where it is still null, so two calls at once cannot move the moment
            User::query()->whereKey($user->getKey())->whereNull('onboarded_at')->update(['onboarded_at' => now()]);
            $user->refresh();
        }

        return new UserResource($user);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
