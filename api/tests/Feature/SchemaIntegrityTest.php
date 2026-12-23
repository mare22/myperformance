<?php

use App\Models\Activity;
use App\Models\ActivityTrack;
use App\Models\AiSetting;
use App\Models\Enums\MealSlot;
use App\Models\HrZone;
use App\Models\Lap;
use App\Models\Meal;
use App\Models\MealItem;
use App\Models\MealPlanEntry;
use App\Models\PlanSession;
use App\Models\PushSubscription;
use App\Models\Recipe;
use App\Models\SessionRpe;
use App\Models\SourceConnection;
use App\Models\StrengthSession;
use App\Models\StrengthSet;
use App\Models\User;
use App\Models\WellnessCheckin;
use Database\Factories\HrZoneFactory;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/*
| What the database itself guarantees, whatever the code above it does: a row never points at
| another user's row, missing is stored as null (never 0), one-per-day/one-per-activity rules,
| secrets encrypted at rest, and deleting a user deletes everything they own.
|
| A refused write runs inside DB::transaction (a savepoint), so the test's transaction survives.
*/

uses(RefreshDatabase::class);

function schemaRefused(Closure $write): void
{
    expect(fn () => DB::transaction($write))->toThrow(QueryException::class);
}

it('refuses a child row that points at another user\'s parent', function () {
    $activity = Activity::factory()->create();
    $stranger = User::factory()->create();

    schemaRefused(fn () => Lap::factory()->for($activity)->state(['user_id' => $stranger->id])->create());
    schemaRefused(fn () => SessionRpe::factory()->for($activity)->state(['user_id' => $stranger->id])->create());

    $recipe = Recipe::factory()->create();
    schemaRefused(fn () => Meal::factory()->for($stranger)->create(['recipe_id' => $recipe->id]));

    $entry = MealPlanEntry::factory()->create();
    schemaRefused(fn () => Meal::factory()->for($stranger)->create(['meal_plan_entry_id' => $entry->id]));

    expect(Lap::acrossUsers()->count())->toBe(0);
});

it('lets a child follow its parent by default and through for()', function () {
    $activity = Activity::factory()->create();
    $lap = Lap::factory()->for($activity)->create();
    $set = StrengthSet::factory()->create();
    $planned = PlanSession::factory()->create();

    expect($lap->user_id)->toBe($activity->user_id)
        ->and(StrengthSession::forUser($set->user_id)->whereKey($set->strength_session_id)->exists())->toBeTrue()
        ->and(PlanSession::forUser($planned->user_id)->whereKey($planned->id)->exists())->toBeTrue();

    $user = User::factory()->create();
    $item = MealItem::factory()->for($user)->create();
    expect(Meal::forUser($user)->whereKey($item->meal_id)->exists())->toBeTrue();
});

it('clears an optional link, not the row, when the linked row goes', function () {
    $recipe = Recipe::factory()->create();
    $meal = Meal::factory()->for($recipe->user)->create(['recipe_id' => $recipe->id]);

    $recipe->delete();

    expect(Meal::forUser($meal->user_id)->find($meal->id))->not->toBeNull()
        ->and(Meal::forUser($meal->user_id)->find($meal->id)->recipe_id)->toBeNull();
});

it('stores missing as null and refuses Strava\'s 0.0 distance', function () {
    $gym = Activity::factory()->gym()->create()->fresh();

    expect($gym->distance_m)->toBeNull()
        ->and($gym->elevation_gain_m)->toBeNull()
        ->and($gym->avg_speed_mps)->toBeNull();

    schemaRefused(fn () => Activity::factory()->create(['distance_m' => 0.0]));

    $sparse = WellnessCheckin::factory()->sparse()->create()->fresh();
    expect($sparse->fatigue)->toBeNull()
        ->and($sparse->weight_kg)->toBeNull()
        ->and($sparse->composite())->toBeNull();
});

it('keeps a bodyweight set at null kg and refuses 0 kg', function () {
    $set = StrengthSet::factory()->bodyweight()->create()->fresh();

    expect($set->weight_kg)->toBeNull();
    schemaRefused(fn () => StrengthSet::factory()->create(['weight_kg' => 0.0]));
});

it('refuses values outside the fixed scales', function () {
    schemaRefused(fn () => SessionRpe::factory()->create(['rpe' => 11]));
    schemaRefused(fn () => WellnessCheckin::factory()->create(['mood' => 0]));
    schemaRefused(fn () => WellnessCheckin::factory()->create(['soreness' => 6]));

    // Enum columns: the cast refuses in PHP, and the database refuses a raw write too.
    expect(fn () => new Meal(['slot' => 'brunch']))->toThrow(ValueError::class);
    $user = User::factory()->create();
    $meal = ['user_id' => $user->id, 'local_date' => '2026-03-01', 'sentence' => 'synthetic', 'created_at' => now(), 'updated_at' => now()];
    schemaRefused(fn () => DB::table('meals')->insert([...$meal, 'slot' => 'brunch']));
    schemaRefused(fn () => DB::table('meals')->insert([...$meal, 'status' => 'done']));
    $planned = PlanSession::factory()->create();
    schemaRefused(fn () => DB::table('plan_sessions')->where('id', $planned->id)->update(['skip_reason' => 'tired']));

    expect(WellnessCheckin::acrossUsers()->count())->toBe(0);
});

it('keeps one check-in per user per day, one RPE and one gym session per activity', function () {
    $checkin = WellnessCheckin::factory()->create();
    WellnessCheckin::factory()->create(['local_date' => $checkin->local_date->toDateString()]);

    expect(fn () => DB::transaction(fn () => WellnessCheckin::factory()->for($checkin->user)
        ->create(['local_date' => $checkin->local_date->toDateString()])))
        ->toThrow(UniqueConstraintViolationException::class);

    $rpe = SessionRpe::factory()->create();
    expect(fn () => DB::transaction(fn () => SessionRpe::factory()->create(['activity_id' => $rpe->activity_id, 'user_id' => $rpe->user_id])))
        ->toThrow(UniqueConstraintViolationException::class);

    $gym = Activity::factory()->gym()->create();
    StrengthSession::factory()->for($gym->user)->create(['activity_id' => $gym->id]);
    expect(fn () => DB::transaction(fn () => StrengthSession::factory()->for($gym->user)->create(['activity_id' => $gym->id])))
        ->toThrow(UniqueConstraintViolationException::class);

    $run = Activity::factory()->create();
    expect(fn () => DB::transaction(fn () => Activity::factory()->for($run->user)->create(['strava_id' => $run->strava_id])))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('encrypts secrets at rest and never serializes them', function () {
    $strava = SourceConnection::factory()->create(['access_token' => 'synthetic-access', 'credential' => 'synthetic-refresh']);
    $ai = AiSetting::factory()->withApiKey()->create();
    $push = PushSubscription::factory()->create(['auth_token' => 'synthetic-auth']);

    $raw = DB::table('source_connections')->where('id', $strava->id)->first();
    expect($raw->access_token)->not->toContain('synthetic-access')
        ->and(Crypt::decryptString($raw->access_token))->toBe('synthetic-access')
        ->and($strava->fresh()->credential)->toBe('synthetic-refresh')
        ->and($strava->toArray())->not->toHaveKeys(['access_token', 'credential']);

    $rawSecret = DB::table('ai_settings')->where('id', $ai->id)->value('secret');
    expect($rawSecret)->not->toBe($ai->secret)
        ->and($ai->fresh()->secret)->toStartWith('synthetic-key-')
        ->and($ai->toArray())->not->toHaveKey('secret')
        ->and($ai->fresh()->isEnabled())->toBeTrue();

    expect(DB::table('push_subscriptions')->where('id', $push->id)->value('auth_token'))->not->toBe('synthetic-auth')
        ->and($push->toArray())->not->toHaveKeys(['public_key', 'auth_token']);
});

it('serializes local dates as plain dates and local times without a zone', function () {
    $activity = Activity::factory()->on('2026-03-29')->create()->fresh();

    expect($activity->toArray()['local_date'])->toBe('2026-03-29')
        ->and($activity->toArray()['start_local'])->toBe('2026-03-29T07:30:00')
        ->and($activity->start_utc->utc()->format('H:i'))->toBe('05:30');
});

it('keeps the route off the default serialization', function () {
    $track = ActivityTrack::factory()->create();

    expect($track->toArray())->not->toHaveKeys(['track', 'bounds'])->toHaveKey('shape');
});

it('picks the zone set in force on a date', function () {
    $user = User::factory()->create();
    foreach (['2026-01-01' => 0, '2026-06-01' => 5] as $from => $offset) {
        foreach (range(0, 4) as $i) {
            HrZone::factory()->for($user)->create(['valid_from' => $from, ...HrZoneFactory::ladder($offset + $i)]);
        }
    }

    $this->actingAs($user);
    expect(HrZone::query()->validOn('2026-03-01')->pluck('valid_from')->map->toDateString()->unique()->all())->toBe(['2026-01-01'])
        ->and(HrZone::query()->validOn('2026-07-01')->count())->toBe(5)
        ->and(HrZone::query()->validOn('2025-12-31')->count())->toBe(0);
});

it('builds plan entry keys as date:slot:n', function () {
    expect(MealPlanEntry::keyFor('2026-10-12', MealSlot::Rucak, 2))->toBe('2026-10-12:rucak:2');
});

it('deletes everything a user owns with the user, and nothing of anyone else', function () {
    $keep = User::factory()->create();
    $keptSet = StrengthSet::factory()->for($keep)->create();

    $gone = Activity::factory()->create();
    Lap::factory()->for($gone)->count(2)->create();
    SessionRpe::factory()->for($gone)->create();
    MealItem::factory()->for(Meal::factory()->for($gone->user))->create();
    StrengthSet::factory()->for($gone->user)->create();

    $gone->user->delete();

    $tables = DB::table('information_schema.columns')
        ->where('table_schema', 'public')->where('column_name', 'user_id')
        ->where('table_name', '<>', 'sessions')
        ->pluck('table_name');

    foreach ($tables as $table) {
        expect(DB::table($table)->where('user_id', $gone->user_id)->count())->toBe(0, $table);
    }
    expect(StrengthSet::acrossUsers()->whereKey($keptSet->id)->exists())->toBeTrue();
});
