<?php

use App\Models\Activity;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\WellnessCheckin;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

/*
| GET /api/v1/push/morning/preview: what the morning notification would say now, for Settings
| -> Notifications. The same facts and words as the real one; nothing is sent, the day is not
| claimed, and only the caller's own To log sheet and plan are read.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->user = User::factory()->withTwoFactor()->create(['timezone' => 'America/New_York']);
    $this->other = User::factory()->withTwoFactor()->create(['timezone' => 'America/New_York']);
    $this->travelTo(CarbonImmutable::parse('2026-11-10 07:05', 'America/New_York'));
});

function previewRun(User $user, int $hoursAgo = 14): void
{
    Activity::factory()->for($user)->create(['sport_type' => 'Run', 'moving_time_s' => 3000, 'commute' => false,
        'start_utc' => now()->subHours($hoursAgo), 'local_date' => now()->subHours($hoursAgo)->setTimezone('America/New_York')->toDateString(),
        'perceived_exertion' => null]);
}

it('says the morning line the caller would get now, without sending or claiming the day', function () {
    previewRun($this->user);
    PushSubscription::factory()->for($this->user)->create(['endpoint' => 'https://web.push.apple.com/phone']);

    $this->actingAs($this->user)->getJson('/api/v1/push/morning/preview')->assertOk()
        ->assertJsonPath('title', 'Jutarnji unos')
        ->assertJsonPath('body', 'Za upis: 2') // the run's rating and the check-in
        ->assertJsonPath('path', '/?inbox=open')
        ->assertJsonPath('badge', 2)
        ->assertJsonPath('silent', null)
        ->assertJsonPath('parts.pending', 2);

    expect($this->user->refresh()->morning_push_sent_on)->toBeNull();
    Http::assertNothingSent();
});

it('reads only the caller\'s own To log sheet: another user\'s open sessions never count', function () {
    previewRun($this->other);
    previewRun($this->other, 20);

    $this->actingAs($this->user)->getJson('/api/v1/push/morning/preview')->assertOk()
        ->assertJsonPath('body', 'Za upis: 1') // only their own check-in
        ->assertJsonPath('path', '/checkin');
    $this->actingAs($this->other)->getJson('/api/v1/push/morning/preview')->assertOk()
        ->assertJsonPath('badge', 3);
});

it('says why it would stay silent today, in the user\'s language', function () {
    $this->user->forceFill(['locale' => 'en'])->save();
    WellnessCheckin::factory()->for($this->user)->create(['local_date' => '2026-11-10', 'sleep_quality' => 4]);

    $this->actingAs($this->user->refresh())->getJson('/api/v1/push/morning/preview')->assertOk()
        ->assertJsonPath('title', 'Morning check-in')
        ->assertJsonPath('silent', 'checked_in');
});

it('is behind sign-in', function () {
    $this->getJson('/api/v1/push/morning/preview')->assertUnauthorized();
});
