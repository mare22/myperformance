<?php

use App\Domain\Push\Base64Url as B64;
use App\Domain\Push\EcKeys;
use App\Domain\Push\Morning;
use App\Jobs\Push\SendMorningPushJob;
use App\Models\Activity;
use App\Models\InboxState;
use App\Models\PlanSession;
use App\Models\PlanWeek;
use App\Models\PushSubscription;
use App\Models\TrainingPlan;
use App\Models\User;
use App\Models\WellnessCheckin;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Support\WebPushReceiver;

/*
| The morning notification: opt-in, at the user's own local minute, once a local day, never late,
| not when today's check-in is already done or closed; one line with the Za upis count and
| today's session; a tap to /checkin or the Za upis sheet.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $vapid = EcKeys::generate();
    openssl_pkey_export($vapid, $pem);
    config(['push.vapid_private_pem' => $pem, 'push.allowed_hosts' => ['web.push.apple.com']]);
    Http::preventStrayRequests();
    Http::fake(['web.push.apple.com/*' => Http::response('', 201)]);
    $this->user = User::factory()->withTwoFactor()->create(['timezone' => 'America/New_York']);
    $this->user->forceFill(['morning_push_enabled' => true, 'morning_push_time' => '07:00'])->save();
    $this->key = EcKeys::generate();
    $this->auth = random_bytes(16);
    PushSubscription::factory()->for($this->user)->create([
        'endpoint' => 'https://web.push.apple.com/phone',
        'public_key' => B64::encode(EcKeys::point($this->key)), 'auth_token' => B64::encode($this->auth),
    ]);
});

/** 07:00 in New York on a fixed day, plus $minutes. */
function morningAt(int $minutes = 0): CarbonImmutable
{
    return CarbonImmutable::parse('2026-11-10 07:00', 'America/New_York')->addMinutes($minutes);
}

function morningSent(): array
{
    $request = Http::recorded()->last()[0];

    return json_decode(WebPushReceiver::decrypt($request->body(), test()->key, test()->auth), true)['notification'];
}

it('is due from the chosen local minute for two hours, in the user\'s own time zone, once a day', function () {
    $user = $this->user->refresh();
    expect(Morning::due($user, morningAt(-1)))->toBeFalse()
        ->and(Morning::due($user, morningAt(0)))->toBeTrue()
        ->and(Morning::due($user, morningAt(119)))->toBeTrue()
        ->and(Morning::due($user, morningAt(120)))->toBeFalse()
        // 07:00 in Belgrade is 01:00 in New York: not the user's morning
        ->and(Morning::due($user, CarbonImmutable::parse('2026-11-10 07:00', 'Europe/Belgrade')))->toBeFalse();

    $user->forceFill(['morning_push_sent_on' => '2026-11-10'])->save();
    expect(Morning::due($user->refresh(), morningAt(5)))->toBeFalse()
        ->and(Morning::due($user, morningAt(5)->addDay()))->toBeTrue();

    $user->forceFill(['morning_push_enabled' => false])->save();
    expect(Morning::due($user->refresh(), morningAt(5)->addDay()))->toBeFalse();
});

it('sends one line with the Za upis count and claims the day, so a second run sends nothing', function () {
    $this->travelTo(morningAt(3));
    Activity::factory()->for($this->user)->create(['sport_type' => 'Run', 'moving_time_s' => 3000, 'commute' => false,
        'start_utc' => now()->subHours(14), 'local_date' => now()->subHours(14)->setTimezone('America/New_York')->toDateString(),
        'perceived_exertion' => null]);

    $result = Morning::send($this->user->refresh());

    expect($result['sent'])->toBe(1)->and($result['inbox'])->toBe('read');
    $n = morningSent();
    expect($n['title'])->toBe('Jutarnji unos')
        ->and($n['body'])->toStartWith('Za upis: 2') // the run's rating and the check-in
        ->and($n['navigate'])->toBe('https://app.example.test/?inbox=open')
        ->and($n['app_badge'])->toBe(2);
    expect($this->user->refresh()->morning_push_sent_on->format('Y-m-d'))->toBe('2026-11-10');

    expect(Morning::send($this->user)['skipped'])->toBe('already_sent');
    expect(Http::recorded())->toHaveCount(1);
});

it('opens the check-in when it is all that waits, in the user\'s language', function () {
    $this->travelTo(morningAt(1));
    $this->user->forceFill(['locale' => 'en'])->save();

    Morning::send($this->user->refresh());

    $n = morningSent();
    expect($n['title'])->toBe('Morning check-in')->and($n['body'])->toBe('To log: 1')
        ->and($n['navigate'])->toBe('https://app.example.test/checkin');
});

it('names today\'s planned session from the plan payload, or a rest day', function () {
    $this->travelTo(morningAt(1));
    $plan = TrainingPlan::factory()->for($this->user)->create(['start_date' => '2026-11-09', 'end_date' => '2026-11-22']);
    $week = PlanWeek::factory()->for($plan)->create(['start_date' => '2026-11-09']);
    PlanSession::factory()->create(['plan_week_id' => $week->id, 'local_date' => '2026-11-10', 'title' => 'Tempo run.', 'dose_text' => '10km']);

    Morning::send($this->user->refresh());
    expect(morningSent()['body'])->toBe('Za upis: 1 · Danas: Tempo run · 10 km'); // as the screens say it

    PlanSession::forUser($this->user)->delete();
    PlanSession::factory()->rest()->create(['plan_week_id' => $week->id, 'local_date' => '2026-11-11']);
    $this->travelTo(morningAt(1)->addDay());
    Morning::send($this->user->refresh());
    expect(morningSent()['body'])->toBe('Za upis: 1 · Danas: odmor');
});

it('says the session line the screens\' way, in the user\'s numbers', function () {
    $line = fn (array $s) => Morning::sessionLine($s + ['title' => null, 'dose_text' => null, 'distance_min_m' => null,
        'distance_max_m' => null, 'duration_min_s' => null, 'duration_max_s' => null, 'is_ceiling' => false]);
    app()->setLocale('sr'); // send() and preview() speak the user's language

    expect($line(['title' => 'Dugo, ravnomerno.', 'dose_text' => '18km']))->toBe('Dugo, ravnomerno · 18 km')
        ->and($line(['title' => 'Lagano', 'distance_min_m' => 8000, 'distance_max_m' => 10500]))->toBe('Lagano · 8–10,5 km')
        ->and($line(['title' => 'Oporavak', 'distance_max_m' => 8000, 'is_ceiling' => true]))->toBe('Oporavak · do 8 km')
        ->and($line(['title' => 'Snaga', 'duration_min_s' => 2700, 'duration_max_s' => 2700]))->toBe('Snaga · 45 min')
        ->and($line(['dose_text' => '12km']))->toBe('12 km')
        ->and($line(['title' => 'Fartlek', 'dose_text' => 'po osećaju']))->toBe('Fartlek · po osećaju')
        ->and($line([]))->toBeNull();
    app()->setLocale('en');
    expect($line(['title' => 'Long', 'distance_min_m' => 21100, 'distance_max_m' => 21100]))->toBe('Long · 21.1 km')
        ->and($line(['title' => 'Easy', 'distance_max_m' => 8000, 'is_ceiling' => true]))->toBe('Easy · up to 8 km');
});

it('leaves the count out when nothing waits', function () {
    app()->setLocale('sr');
    expect(Morning::text($this->user, ['pending' => 0, 'only_checkin' => true, 'session' => 'Tempo · 10 km', 'rest' => false])[1])
        ->toBe('Danas: Tempo · 10 km')
        ->and(Morning::text($this->user, ['pending' => 0, 'only_checkin' => true, 'session' => null, 'rest' => false])[1])
        ->toBe('Kako si spavao? Pet pitanja, deset sekundi.')
        ->and(Morning::text($this->user, ['pending' => 2, 'only_checkin' => false, 'session' => null, 'rest' => true])[1])
        ->toBe('Za upis: 2 · Danas: odmor');
});

it('stays silent when today\'s check-in is already logged or closed', function (string $how) {
    $this->travelTo(morningAt(10));
    if ($how === 'logged') {
        WellnessCheckin::factory()->for($this->user)->create(['local_date' => '2026-11-10', 'sleep_quality' => 4]);
    } else {
        InboxState::factory()->for($this->user)->create(['item_key' => 'checkin/2026-11-10', 'state' => 'skipped', 'closed_at' => now()]);
    }

    $result = Morning::send($this->user->refresh());

    expect($result['sent'])->toBe(0)->and($result['skipped'])->toBe($how === 'logged' ? 'checked_in' : 'checkin_closed')
        ->and(Http::recorded())->toHaveCount(0);
})->with(['logged', 'skipped']);

it('queues only the users who are due, every five minutes', function () {
    $late = User::factory()->withTwoFactor()->create(['timezone' => 'Europe/Belgrade']);
    $late->forceFill(['morning_push_enabled' => true, 'morning_push_time' => '07:00'])->save(); // 13:00 there: past the window
    PushSubscription::factory()->for($late)->create();
    $off = User::factory()->withTwoFactor()->create(['timezone' => 'America/New_York']); // not opted in
    PushSubscription::factory()->for($off)->create();
    $this->travelTo(morningAt(2));
    Bus::fake([SendMorningPushJob::class]);

    $this->artisan('mp:push-morning')->expectsOutputToContain('1 user(s) due')->assertSuccessful();

    Bus::assertDispatchedTimes(SendMorningPushJob::class, 1);
    Bus::assertDispatched(SendMorningPushJob::class, fn ($job) => $job->userId === $this->user->id);
});

it('does nothing without a VAPID key', function () {
    config(['push.vapid_private_pem' => null, 'push.vapid_key_file' => '/nonexistent/vapid.pem']);
    $this->travelTo(morningAt(2));
    Bus::fake([SendMorningPushJob::class]);
    $this->artisan('mp:push-morning')->expectsOutputToContain('not configured')->assertSuccessful();
    Bus::assertNotDispatched(SendMorningPushJob::class);
});
