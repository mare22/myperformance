<?php

namespace Database\Factories;

use App\Models\AiJob;
use App\Models\AiRunToken;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AiRunToken> */
class AiRunTokenFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        return [
            'ai_job_id' => $this->parentFor(AiJob::class),
            'user_id' => $this->userOf(AiJob::class, 'ai_job_id'),
            'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
            'scope' => AiRunToken::SCOPE_CHAT,
            'expires_at' => now()->addMinutes(15),
        ];
    }
}
