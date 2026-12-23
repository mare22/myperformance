<?php

namespace Tests\Feature\Nutrition;

use App\Domain\Nutrition\Support\Text;
use App\Models\Activity;
use App\Models\AthleteProfile;
use App\Models\Food;
use App\Models\FoodPortion;
use App\Models\Meal;
use App\Models\NutritionGoal;
use App\Models\Recipe;
use App\Models\Scopes\UserScope;
use App\Models\User;

/**
 * Synthetic nutrition data for the nutrition API tests: generic foods with typical per-100 g
 * values, invented recipes and meals - nothing from a real account. "Today" is pinned by the tests
 * (travelTo) to Wednesday 2026-06-17 in Europe/Belgrade; the week runs Monday 15 to Sunday 21.
 */
final class NutritionFixture
{
    public const TODAY = '2026-06-17';

    public const NOW_UTC = '2026-06-17 08:00:00';

    public static function user(array $attributes = []): User
    {
        return User::factory()->withTwoFactor()->create($attributes + ['timezone' => 'Europe/Belgrade', 'week_start' => 'monday']);
    }

    /** A body for Mifflin-St Jeor: 80 kg, 180 cm, 35 years (on 2026-06-17), male. */
    public static function profile(User $user, array $attributes = []): AthleteProfile
    {
        return AthleteProfile::factory()->for($user)->create($attributes + [
            'birthdate' => '1991-01-01', 'birth_year' => null, 'sex' => 'M', 'height_cm' => 180.0, 'weight_kg' => 80.0,
        ]);
    }

    /** A goal row: the user's own base by default, 2.0 g/kg protein and 1.0 g/kg fat. */
    public static function goal(User $user, array $attributes = []): NutritionGoal
    {
        return NutritionGoal::factory()->for($user)->create($attributes + [
            'valid_from' => '2026-01-01', 'base_kcal' => 2400, 'activity_factor' => 1.4, 'adjustment_kcal' => 0,
            'macro_mode' => 'g_per_kg', 'protein_g_per_kg' => 2.0, 'fat_g_per_kg' => 1.0,
            'training_credit' => 'same_day', 'training_credit_pct' => 1.0, 'net_of_resting' => true,
        ]);
    }

    /** A generic food of the user's own (per 100 g). */
    public static function food(User $user, string $name, float $kcal, ?float $protein, ?float $carb, ?float $fat, array $attributes = []): Food
    {
        return Food::factory()->for($user)->create($attributes + [
            'key' => Text::slug($name), 'name' => $name, 'kcal' => $kcal,
            'protein_g' => $protein, 'carb_g' => $carb, 'fat_g' => $fat, 'fiber_g' => null, 'source' => 'web', 'aliases' => [],
        ]);
    }

    public static function portion(Food $food, string $unit, float $grams, string $source = 'athlete'): FoodPortion
    {
        return FoodPortion::factory()->for($food)->create(['unit' => $unit, 'grams' => $grams, 'source' => $source, 'user_id' => $food->user_id]);
    }

    /** A costed meal with one item (a manual food entry). */
    public static function meal(User $user, string $date, ?string $slot, float $kcal, ?float $protein = 10.0, ?float $carb = 20.0, ?float $fat = 5.0, array $attributes = []): Meal
    {
        $meal = Meal::factory()->for($user)->parsed()->create($attributes + [
            'local_date' => $date, 'slot' => $slot, 'time' => '12:00', 'sentence' => 'Synthetic food, 100 g', 'source' => 'manual',
        ]);
        UserScope::actingAs($user, fn () => $meal->items()->create(['position' => 0, 'name' => 'Synthetic food', 'qty' => 100, 'unit' => 'g', 'grams' => 100,
            'kcal' => $kcal, 'protein_g' => $protein, 'carb_g' => $carb, 'fat_g' => $fat, 'basis' => 'pantry', 'confidence' => 'medium']));

        return $meal;
    }

    /** A sentence still waiting to be processed (no items: unknown, not zero). */
    public static function pending(User $user, string $date, ?string $slot, string $sentence = 'two synthetic sandwiches'): Meal
    {
        return Meal::factory()->for($user)->create(['local_date' => $date, 'slot' => $slot, 'time' => '13:00', 'sentence' => $sentence, 'status' => 'pending']);
    }

    /** A run with the watch's calories. */
    public static function run(User $user, string $date, ?float $calories, int $moving = 3600, int $elapsed = 3700): Activity
    {
        return Activity::factory()->for($user)->on($date)->create(['sport_type' => 'Run', 'calories' => $calories,
            'moving_time_s' => $moving, 'elapsed_time_s' => $elapsed, 'deleted_at' => null]);
    }

    /** A costed recipe: 4 servings of 500 g oats-like food + 1000 g milk-like food. */
    public static function recipe(User $user, ?float $cookedG = null, array $attributes = []): Recipe
    {
        $recipe = Recipe::factory()->for($user)->create($attributes + ['name' => 'Synthetic porridge', 'key' => 'synthetic-porridge',
            'servings' => 4.0, 'cooked_g' => $cookedG, 'status' => 'parsed']);
        UserScope::actingAs($user, function () use ($recipe) {
            $recipe->items()->create(['position' => 0, 'line' => '500 g synthetic oats', 'name' => 'Synthetic oats', 'qty' => 500, 'unit' => 'g',
                'grams' => 500, 'kcal' => 1900, 'protein_g' => 65, 'carb_g' => 300, 'fat_g' => 35, 'basis' => 'pantry', 'confidence' => 'high']);
            $recipe->items()->create(['position' => 1, 'line' => '1000 g synthetic milk', 'name' => 'Synthetic milk', 'qty' => 1000, 'unit' => 'g',
                'grams' => 1000, 'kcal' => 640, 'protein_g' => 33, 'carb_g' => 48, 'fat_g' => 36, 'basis' => 'pantry', 'confidence' => 'high']);
        });

        return $recipe;
    }
}
