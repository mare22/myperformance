<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in user's own profile (GET/PATCH /api/v1/user, POST /api/v1/user/onboarding).
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'locale' => $this->locale->value,
            'timezone' => $this->timezone,
            'week_start' => $this->week_start->value,
            'two_factor_enabled' => $this->hasConfirmedTwoFactor(),
            // A temporary password that must be replaced (403 "password_change_required" until then).
            'password_change_required' => $this->hasTemporaryPassword(),
            // False until the first-run setup is finished or skipped: the app then opens on it.
            'onboarded' => $this->isOnboarded(),
        ];
    }
}
