<?php

namespace Database\Factories;

use App\Models\AiSetting;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** AI off by default; withApiKey() stores a synthetic key (never a real one). @extends Factory<AiSetting> */
class AiSettingFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'provider' => 'disabled',
            'model' => AiSetting::DEFAULT_MODEL,
            'effort' => AiSetting::DEFAULT_EFFORT,
        ];
    }

    public function withApiKey(): static
    {
        return $this->state(function () {
            $key = 'synthetic-key-'.Str::random(24);

            return [
                'provider' => 'api_key',
                'secret' => $key, // AiSetting sets secret_hint from it
                'secret_updated_at' => now(),
                'monthly_budget_usd' => '20.00',
            ];
        });
    }
}
