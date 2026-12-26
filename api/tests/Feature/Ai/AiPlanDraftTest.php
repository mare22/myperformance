<?php

use App\Domain\Ai\RunTokens;
use App\Models\AiJob;
use App\Models\AiRunToken;
use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\PlanProposal;
use App\Models\PlanSession;
use App\Models\PlanWeek;
use App\Models\Race;
use App\Models\TrainingPlan;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Ai\AiFixture as F;
use Tests\Feature\Ai\McpFixture;

/*
| A whole training plan the coach drafts (propose_training_plan): stored as a proposal and checked
| as the plan it would become, read back by the coach, sent again as a new version with only the
| weeks that change, and made into a plan by Accept alone.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    F::boot();
    // Wednesday 10 June 2026, morning in Belgrade
    $this->travelTo(CarbonImmutable::parse('2026-06-10 07:00', 'UTC'));
    $this->user = F::user();
    F::enable($this->user);
    $this->race = Race::factory()->for($this->user)->create(['name' => 'Brdska trka', 'slug' => 'brdska-trka', 'local_date' => '2026-07-04']);
    $this->thread = ChatThread::factory()->for($this->user)->create();
    $this->token = McpFixture::token($this->user, AiRunToken::SCOPE_CHAT, null, ['chat_thread_id' => $this->thread->id]);
    $this->job = AiJob::forUser($this->user)->latest('id')->first();
    ChatMessage::factory()->for($this->user)->create(['chat_thread_id' => $this->thread->id, 'ai_job_id' => $this->job->id, 'role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Plan.']]]);
});
afterEach(fn () => F::cleanup());

/** Three weeks from Monday 15 June to the race on Saturday 4 July 2026. */
function draftArgs(array $with = []): array
{
    $s = fn (string $date, string $text, ?string $dose = null, array $more = []) => ['date' => $date, 'sport_type' => 'Run', 'dose' => $dose, 'text' => $text] + $more;

    return $with + [
        'title' => 'Put do brdske trke', 'start_date' => '2026-06-15', 'end_date' => '2026-07-04', 'race_id' => test()->race->id,
        'summary' => 'Tri nedelje do trke.', 'why' => 'Trčiš 40 km nedeljno.', 'gives_up' => 'Brzinu na ravnom.',
        'weeks' => [
            ['date' => '2026-06-15', 'kind' => 'build', 'title' => 'Osnova', 'purpose' => 'Obim raste polako.', 'load_target_min' => 300, 'load_target_max' => 340, 'sessions' => [
                $s('2026-06-21', 'Dugo trčanje. Po brdima, oko 900 m uspona | hodaj uzbrdo.', '18-20km', ['is_key' => true, 'load_planned' => 120, 'start_time' => '07:30']),
                $s('2026-06-16', 'Lagano. Puls do 145.', '8km', ['load_planned' => 45]),
                ['date' => '2026-06-16', 'sport_type' => 'WeightTraining', 'text' => 'Snaga nogu.', 'dose' => '45min'],
            ]],
            ['date' => '2026-06-24', 'kind' => 'taper', 'title' => 'Manje', 'sessions' => [$s('2026-06-25', 'Tempo: 3 × 12 min na pulsu 160-170, između 3 min lagano.', '12km')]],
            ['date' => '2026-06-29', 'kind' => 'race', 'sessions' => [$s('2026-07-04', 'Brdska trka. Prvi sat mirno.', '42km', ['is_key' => true])]],
        ],
    ];
}

function draft(array $with = []): int
{
    $out = McpFixture::read(test()->token, 'propose_training_plan', draftArgs($with));
    test()->flushHeaders();
    test()->actingAs(test()->user);

    return (int) $out['proposal_id'];
}

it('stores a whole plan as a waiting draft and makes nothing before it is accepted', function () {
    $out = McpFixture::read($this->token, 'propose_training_plan', draftArgs());
    expect($out)->toMatchArray(['weeks' => 3, 'sessions' => 5, 'rest_days' => 16])->not->toHaveKey('payload')
        ->and(TrainingPlan::forUser($this->user)->count())->toBe(0);
    $this->flushHeaders();

    $p = $this->actingAs($this->user)->getJson("/api/v1/ai/proposals/{$out['proposal_id']}")->assertOk()->json('proposal');
    expect($p)->toMatchArray(['kind' => 'training_plan', 'status' => 'pending', 'training_plan_id' => null, 'applicable' => true, 'problems' => []])
        ->and($p['payload'])->toMatchArray(['draft_version' => 1, 'why' => 'Trčiš 40 km nedeljno.', 'gives_up' => 'Brzinu na ravnom.'])
        ->and($p['plan_check'])->toMatchArray(['refused' => null, 'overlaps' => []]);
    $draft = $p['payload']['draft'];
    expect($draft['race'])->toMatchArray(['slug' => 'brdska-trka', 'date' => '2026-07-04'])
        ->and(array_column($draft['weeks'], 'index'))->toBe([1, 2, 3])
        ->and($draft['weeks'][2])->toMatchArray(['start_date' => '2026-06-29', 'end_date' => '2026-07-04'])
        // the top of a range; the race itself is not training, and a week that gives no figure is null
        ->and(array_column($draft['weeks'], 'distance_m'))->toEqual([28000, 12000, null])
        ->and(array_column($draft['weeks'], 'duration_s'))->toEqual([2700, null, null])
        ->and(array_column($draft['weeks'][0]['sessions'], 'key'))->toBe(['2026-06-16.1', '2026-06-16.2', '2026-06-21.1'])
        ->and($draft['weeks'][0]['sessions'][2])->toMatchArray(['name' => 'Dugo trčanje.', 'distance_max_m' => 20000]);
});

it('makes the plan when it is accepted, rest days and tags with it, and points the proposal at it', function () {
    $id = draft();
    $this->postJson("/api/v1/ai/proposals/{$id}/accept")->assertOk()
        ->assertJsonPath('proposal.status', 'accepted')->assertJsonPath('applied', ['weeks' => 3, 'sessions' => 5]);

    $plan = TrainingPlan::forUser($this->user)->sole();
    expect($plan->title)->toBe('Put do brdske trke')->and($plan->start_date->format('Y-m-d'))->toBe('2026-06-15')
        ->and(PlanProposal::forUser($this->user)->find($id)->training_plan_id)->toBe($plan->id)
        ->and(PlanWeek::forUser($this->user)->where('week_index', 1)->sole())->purpose->toBe('Obim raste polako.');
    $long = PlanSession::forUser($this->user)->where('local_date', '2026-06-21')->sole();
    expect($long->is_key)->toBeTrue()->and($long->distance_min_m)->toBe(18000.0)->and($long->load_planned)->toBe(120.0)
        ->and(substr((string) $long->start_time, 0, 5))->toBe('07:30')->and($long->prescription_md)->toContain('900 m uspona|hodaj uzbrdo');
    // not costed stays a dash, and a day without a session is a rest day
    expect(PlanSession::forUser($this->user)->where('local_date', '2026-06-25')->sole()->load_planned)->toBeNull()
        ->and(PlanSession::forUser($this->user)->where('local_date', '2026-06-17')->sole()->is_rest)->toBeTrue();
    $this->postJson("/api/v1/ai/proposals/{$id}/accept")->assertStatus(409)->assertJsonPath('code', 'not_pending');
    expect(TrainingPlan::forUser($this->user)->count())->toBe(1);
});

it('takes a new version with only the weeks that change', function () {
    expect(McpFixture::read($this->token, 'plan_draft'))->toMatchArray(['proposal_id' => null, 'draft' => null]);
    $first = draft();

    $read = McpFixture::read($this->token, 'plan_draft');
    expect($read)->toMatchArray(['proposal_id' => $first, 'status' => 'pending', 'first_week_over' => false]);
    // a week goes back in as it was read
    $week = $read['draft']['weeks'][0];
    $week['sessions'][2]['dose'] = '14km';
    $second = (int) McpFixture::read($this->token, 'propose_training_plan', ['base_proposal_id' => $first, 'summary' => 'Kraće dugo.', 'why' => 'Tražio si manje.', 'gives_up' => 'Obim.', 'weeks' => [$week]])['proposal_id'];
    $this->flushHeaders();

    $p = $this->actingAs($this->user)->getJson("/api/v1/ai/proposals/{$second}")->assertOk()->json('proposal.payload');
    expect($p['draft_version'])->toBe(2)
        ->and(array_column($p['draft']['weeks'], 'changed'))->toBe([true, false, false])
        ->and(array_column($p['draft']['weeks'][0]['sessions'], 'dose'))->toBe(['8km', '45min', '14km'])
        ->and($p['draft']['title'])->toBe('Put do brdske trke')->and($p['draft']['race']['slug'])->toBe('brdska-trka')
        ->and(PlanProposal::forUser($this->user)->find($first)->status->value)->toBe('superseded');

    // what a week is called and is for counts as a change too
    $week = McpFixture::read($this->token, 'plan_draft')['draft']['weeks'][1];
    $third = (int) McpFixture::read($this->token, 'propose_training_plan', ['base_proposal_id' => $second, 'summary' => 'x', 'why' => 'x', 'gives_up' => 'x', 'weeks' => [['purpose' => 'Odmori noge.'] + $week]])['proposal_id'];
    expect(array_column(PlanProposal::forUser($this->user)->find($third)->payload['draft']['weeks'], 'changed'))->toBe([false, true, false]);
    $second = $third;
    $this->flushHeaders();
    $this->actingAs($this->user);

    // once accepted it is a plan, changed as plans are
    $this->postJson("/api/v1/ai/proposals/{$second}/accept")->assertOk();
    expect(McpFixture::error($this->token, 'propose_training_plan', ['base_proposal_id' => $second, 'summary' => 'x', 'why' => 'x', 'gives_up' => 'x']))->toContain('already_accepted');
});

it('says which calendar week a plan that starts in the middle of one begins in', function () {
    $id = draft(['start_date' => '2026-06-16']);
    $weeks = $this->getJson("/api/v1/ai/proposals/{$id}")->assertOk()->json('proposal.payload.draft.weeks');
    expect(array_column($weeks, 'start_date'))->toBe(['2026-06-16', '2026-06-22', '2026-06-29'])
        ->and(array_column($weeks, 'first_day'))->toBe(['2026-06-15', '2026-06-22', '2026-06-29']);
});

it('refuses a draft the app could not make into a plan and says what to correct', function (array $with, string $code, string $says) {
    $result = McpFixture::tool($this->token, 'propose_training_plan', draftArgs($with));
    expect($result['isError'])->toBeTrue()->and($result['content'][0]['text'])->toContain($code)->toContain($says)
        ->and(PlanProposal::forUser($this->user)->count())->toBe(0);
})->with([
    'a week missing' => [['end_date' => '2026-07-12'], 'invalid_arguments', '2026-07-06'],
    'in the past' => [['start_date' => '2026-06-08'], 'day_is_over', '2026-06-10'],
    'a week outside' => [['end_date' => '2026-06-28'], 'invalid_arguments', 'outside the plan'],
    'no such race' => [['race_id' => 999999], 'not_found', 'race'],
    'a dose it cannot read' => [['weeks' => [['date' => '2026-06-15', 'sessions' => [['date' => '2026-06-16', 'sport_type' => 'Run', 'dose' => 'about 8', 'text' => 'Lagano.']]]]], 'invalid_arguments', 'dose'],
]);

it('cannot be accepted once its first week is over', function () {
    $id = draft();
    $this->travelTo(CarbonImmutable::parse('2026-06-23 07:00', 'UTC'));
    $this->getJson("/api/v1/ai/proposals/{$id}")->assertJsonPath('proposal.applicable', false)->assertJsonPath('proposal.problems.0.problem', 'day_is_over');
    $this->postJson("/api/v1/ai/proposals/{$id}/accept")->assertStatus(409);
    expect(TrainingPlan::forUser($this->user)->count())->toBe(0);
});

it('keeps a draft to its athlete', function () {
    $id = draft();
    $other = F::user();
    F::enable($other);
    $this->actingAs($other)->getJson("/api/v1/ai/proposals/{$id}")->assertNotFound();
    $this->postJson("/api/v1/ai/proposals/{$id}/accept")->assertNotFound();
    $token = McpFixture::token($other, AiRunToken::SCOPE_CHAT);
    expect(McpFixture::tool($token, 'plan_draft', ['proposal_id' => $id])['content'][0]['text'])->toContain('not_found')
        ->and(McpFixture::tool($token, 'propose_training_plan', ['base_proposal_id' => $id, 'summary' => 'x', 'why' => 'x', 'gives_up' => 'x'])['content'][0]['text'])->toContain('not_found')
        ->and(McpFixture::tool($token, 'propose_training_plan', draftArgs())['content'][0]['text'])->toContain('not_found');
    expect(PlanProposal::forUser($this->user)->find($id)->status->value)->toBe('pending');
});

it('does not touch a change to a plan on file', function () {
    $plan = TrainingPlan::factory()->for($this->user)->create(['start_date' => '2026-06-08', 'end_date' => '2026-06-14', 'status' => 'active']);
    $week = PlanWeek::factory()->for($plan)->create(['user_id' => $this->user->id, 'week_index' => 1, 'start_date' => '2026-06-08', 'end_date' => '2026-06-14']);
    $s = PlanSession::factory()->create(['plan_week_id' => $week->id, 'user_id' => $this->user->id, 'training_plan_id' => $plan->id, 'local_date' => '2026-06-12', 'seq' => 1]);
    $change = (int) McpFixture::read($this->token, 'propose_plan_change', ['summary' => 'x', 'why' => 'x', 'gives_up' => 'x', 'changes' => [['op' => 'remove', 'session_id' => $s->id]]])['proposal_id'];
    $id = draft();
    expect(PlanProposal::forUser($this->user)->find($change)->status->value)->toBe('pending')
        ->and(PlanProposal::forUser($this->user)->find($id)->status->value)->toBe('pending');
});

it('tells the next run how the draft stands', function () {
    $id = draft();
    $this->job->update(['status' => 'succeeded']);
    $this->postJson("/api/v1/ai/threads/{$this->thread->id}/messages", ['text' => 'Manje kilometara.'])->assertStatus(202);
    $prompt = F::starts()[0]['prompt'];
    expect($prompt)->toContain("proposal {$id} (training plan draft, pending): Tri nedelje do trke.");
});

it('gives a draft that is too long as an overview, and its weeks by their dates', function () {
    $id = draft();
    $whole = strlen((string) json_encode(McpFixture::read($this->token, 'plan_draft'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    config(['ai.mcp.max_result_bytes' => $whole - 1]);
    $read = McpFixture::read($this->token, 'plan_draft');
    expect($read['draft'])->not->toHaveKey('weeks')->and($read['weeks_overview'])->toHaveCount(3)
        ->and($read['weeks_overview'][0])->toEqual(['date' => '2026-06-15', 'kind' => 'build', 'title' => 'Osnova', 'sessions' => 3, 'distance_m' => 28000, 'duration_s' => 2700]);
    $part = McpFixture::read($this->token, 'plan_draft', ['proposal_id' => $id, 'from' => '2026-06-24', 'to' => '2026-06-28']);
    expect(array_column($part['draft']['weeks'], 'date'))->toBe(['2026-06-22'])->and($part)->not->toHaveKey('weeks_overview');
});

it('does not store a new version whose first week is over, and takes one that starts later', function () {
    $id = draft();
    $this->travelTo(CarbonImmutable::parse('2026-06-24 07:00', 'UTC'));
    $token = McpFixture::token($this->user, AiRunToken::SCOPE_CHAT, null, ['chat_thread_id' => $this->thread->id]);
    expect(McpFixture::read($token, 'plan_draft')['first_week_over'])->toBeTrue();
    $next = ['base_proposal_id' => $id, 'summary' => 'x', 'why' => 'x', 'gives_up' => 'x'];
    expect(McpFixture::error($token, 'propose_training_plan', $next))->toContain('day_is_over')->toContain('2026-06-24');
    $new = (int) McpFixture::read($token, 'propose_training_plan', $next + ['start_date' => '2026-06-24'])['proposal_id'];
    $this->flushHeaders();
    $this->actingAs($this->user)->getJson("/api/v1/ai/proposals/{$new}")->assertJsonPath('proposal.applicable', true)
        ->assertJsonPath('proposal.payload.draft.weeks.0.start_date', '2026-06-24')->assertJsonCount(2, 'proposal.payload.draft.weeks');
});

it('gives back the draft an answer had replaced when that answer is asked again', function () {
    $first = draft();
    $this->job->update(['status' => 'succeeded']);
    $this->postJson("/api/v1/ai/threads/{$this->thread->id}/messages", ['text' => 'Manje kilometara.'])->assertStatus(202);
    // the run a message started, as the worker would call for it
    $run = function (): array {
        $job = AiJob::forUser($this->user)->latest('id')->first();
        $job->update(['status' => 'running']);

        return [$job, RunTokens::mint($job, AiRunToken::SCOPE_CHAT)];
    };
    [$job, $token] = $run();
    $second = (int) McpFixture::read($token, 'propose_training_plan', ['base_proposal_id' => $first, 'summary' => 'x', 'why' => 'x', 'gives_up' => 'x'])['proposal_id'];
    $this->flushHeaders();
    $job->update(['status' => 'succeeded']);
    ChatMessage::forUser($this->user)->where('ai_job_id', $job->id)->update(['status' => 'complete']);

    $this->actingAs($this->user)->postJson("/api/v1/ai/threads/{$this->thread->id}/regenerate")->assertStatus(202);
    $of = fn (int $id) => PlanProposal::forUser($this->user)->find($id);
    expect($of($second)->status->value)->toBe('superseded')
        ->and($of($first)->status->value)->toBe('pending')->and($of($first)->decided_at)->toBeNull()
        // the new answer starts from the draft the athlete has, not from the one that was withdrawn
        ->and(McpFixture::read($run()[1], 'plan_draft'))->toMatchArray(['proposal_id' => $first, 'status' => 'pending']);
});
