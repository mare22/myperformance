<?php

namespace Database\Factories;

use App\Models\InboxState;
use App\Models\User;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<InboxState> */
class InboxStateFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'item_key' => InboxState::checkinKey(now()->subDays($this->next())->toDateString()),
            'state' => 'skipped',
            'closed_at' => now(),
        ];
    }
}
