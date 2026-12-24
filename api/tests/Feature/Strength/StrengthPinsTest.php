<?php

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Strength\StrengthFixture as F;

/*
| PUT /strength/muscles/pins: the muscles a user keeps on the Strength page. At most five of the
| seventeen, each once; the whole choice is replaced and it is theirs alone.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    F::catalogue();
    $this->user = F::user();
    $this->actingAs($this->user);
    $this->pinned = fn ($response) => collect($response->json('muscles'))->where('pinned', true)->pluck('muscle')->all();
    $this->stored = fn (User $user) => DB::table('users')->where('id', $user->id)->value('strength_pins');
});

it('stores the choice and answers the muscles as the page now shows them', function () {
    F::history($this->user);
    expect(($this->stored)($this->user))->toBeNull();

    $r = $this->putJson('/api/v1/strength/muscles/pins', ['muscles' => ['triceps', 'chest', 'neck']])->assertOk();

    expect(array_keys($r->json()))->toBe(['muscles', 'pins_chosen'])
        ->and($r->json('pins_chosen'))->toBeTrue()
        ->and($r->json('muscles'))->toHaveCount(17)
        // in the page's order, whatever order they were chosen in
        ->and(($this->pinned)($r))->toBe(['neck', 'chest', 'triceps'])
        ->and(json_decode(($this->stored)($this->user), true))->toBe(['neck', 'chest', 'triceps'])
        // the rows are the page's own: a pinned muscle never trained is still a dash
        ->and(collect($r->json('muscles'))->firstWhere('muscle', 'neck'))->toMatchArray(['pinned' => true, 'last_date' => null, 'days' => null, 'hard_sets' => null, 'state' => null])
        ->and(collect($r->json('muscles'))->firstWhere('muscle', 'chest'))->toMatchArray(['pinned' => true, 'days' => 1, 'hard_sets' => 3, 'state' => 'fresh']);

    $overview = $this->getJson('/api/v1/strength/overview')->assertOk();
    expect($overview->json('muscles'))->toBe($r->json('muscles'))
        ->and($overview->json('pins_chosen'))->toBeTrue();
});

it('replaces the whole choice, and an empty one is a choice', function () {
    $this->putJson('/api/v1/strength/muscles/pins', ['muscles' => ['chest', 'lats', 'biceps', 'calves', 'glutes']])->assertOk();
    $r = $this->putJson('/api/v1/strength/muscles/pins', ['muscles' => ['lower back']])->assertOk();
    expect(($this->pinned)($r))->toBe(['lower back']);

    $none = $this->putJson('/api/v1/strength/muscles/pins', ['muscles' => []])->assertOk();
    expect(($this->pinned)($none))->toBe([])
        ->and($none->json('pins_chosen'))->toBeTrue()
        ->and(($this->stored)($this->user))->toBe('[]')
        ->and(($this->pinned)($this->getJson('/api/v1/strength/overview')))->toBe([]);
});

it('refuses six muscles, a duplicate, an unknown name and anything that is no list', function () {
    $this->putJson('/api/v1/strength/muscles/pins', ['muscles' => ['chest', 'lats', 'biceps', 'calves', 'glutes']])->assertOk();
    $refused = fn (mixed $muscles) => $this->putJson('/api/v1/strength/muscles/pins', $muscles === 'absent' ? [] : ['muscles' => $muscles])
        ->assertStatus(422)->assertJsonPath('code', 'invalid')->json('errors');

    expect($refused(['chest', 'lats', 'biceps', 'calves', 'glutes', 'neck']))->toBe(['muscles' => ['too_big']])
        ->and($refused(['chest', 'lats', 'chest']))->toBe(['muscles.0' => ['duplicate'], 'muscles.2' => ['duplicate']])
        ->and($refused(['chest', 'legs']))->toBe(['muscles.1' => ['invalid']])
        ->and($refused(['Chest']))->toBe(['muscles.0' => ['invalid']])
        ->and($refused([7]))->toHaveKey('muscles.0')
        ->and($refused('chest'))->toHaveKey('muscles')
        ->and($refused(['a' => 'chest']))->toHaveKey('muscles')
        ->and($refused(null))->toHaveKey('muscles')
        ->and($refused('absent'))->toBe(['muscles' => ['required']])
        // a refused write changes nothing
        ->and(json_decode(($this->stored)($this->user), true))->toBe(['glutes', 'calves', 'lats', 'chest', 'biceps']);
});

it('keeps each user\'s choice their own', function () {
    $other = F::user();
    $this->putJson('/api/v1/strength/muscles/pins', ['muscles' => ['chest']])->assertOk();

    expect(($this->stored)($other))->toBeNull();

    freshGuards();
    $this->actingAs($other);
    $r = $this->getJson('/api/v1/strength/overview')->assertOk();
    expect($r->json('pins_chosen'))->toBeFalse()
        ->and(($this->pinned)($r))->toBe(['quadriceps', 'hamstrings', 'glutes', 'calves', 'adductors']);

    $this->putJson('/api/v1/strength/muscles/pins', ['muscles' => ['neck']])->assertOk();
    expect(json_decode(($this->stored)($this->user), true))->toBe(['chest'])
        ->and(json_decode(($this->stored)($other), true))->toBe(['neck']);
});

it('needs a signed-in user', function () {
    freshGuards();
    $this->putJson('/api/v1/strength/muscles/pins', ['muscles' => ['chest']])->assertUnauthorized();
});
