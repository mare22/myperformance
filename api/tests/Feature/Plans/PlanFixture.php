<?php

namespace Tests\Feature\Plans;

use App\Models\PlanSession;
use App\Models\PlanWeek;
use App\Models\Race;
use App\Models\SyncRun;
use App\Models\TrainingPlan;
use App\Models\User;
use Tests\Feature\Training\TrainingFixture as F;

/**
 * A synthetic training block for the plan tests: nothing here comes from a real account. Today is
 * Wednesday 2026-06-17 (TrainingFixture), weeks start on Monday. Week 1 (2026-06-08..14) is over,
 * week 2 (2026-06-15..21) is the current one, week 3 (2026-06-22..28) is a deload ahead and the
 * goal race (an A half marathon) is on Sunday 2026-06-28.
 */
final class PlanFixture
{
    /**
     * @return array{plan: TrainingPlan, weeks: array<int, PlanWeek>, race: Race, s: array<string, PlanSession>}
     */
    public static function block(User $user, array $plan = []): array
    {
        // a sync just now and curves through today: nothing reads as stale
        SyncRun::factory()->for($user)->create(['started_at' => now()->subMinutes(5), 'finished_at' => now()->subMinutes(4)]);
        F::dailyLoads($user, '2026-05-01', F::TODAY, 50.0);

        $race = Race::factory()->for($user)->create(['local_date' => '2026-06-28', 'priority' => 'A', 'name' => 'Synthetic Half']);
        $p = TrainingPlan::factory()->for($user)->create($plan + [
            'title' => 'Synthetic block', 'start_date' => '2026-06-08', 'end_date' => '2026-06-28',
            'status' => 'active', 'race_id' => $race->id, 'source_md' => null,
            'sections' => [['title' => 'Cilj', 'level' => 2, 'md' => 'Synthetic goal.']],
        ]);
        $w = [];
        foreach ([[1, '2026-06-08', 'build', 'Gradi obim.'], [2, '2026-06-15', 'peak', 'Najteža nedelja.'], [3, '2026-06-22', 'taper', 'Manje obima, trka u nedelju.']] as [$i, $start, $kind, $purpose]) {
            $w[$i] = PlanWeek::factory()->for($p)->create(['week_index' => $i, 'start_date' => $start,
                'end_date' => date('Y-m-d', strtotime($start.' +6 days')), 'kind' => $kind, 'purpose' => $purpose,
                'load_target_min' => 200.0, 'load_target_max' => 260.0, 'notes_md' => "Synthetic notes for week {$i}."]);
        }
        $mk = fn (int $week, string $date, array $attrs = [], string $state = '') => ($state === '' ? PlanSession::factory() : PlanSession::factory()->{$state}())
            ->for($w[$week], 'week')->create($attrs + ['local_date' => $date, 'seq' => 1]);

        $s = [
            // week 1, over
            'mon' => $mk(1, '2026-06-08', ['title' => 'Easy 10']),                                         // done, ratio 1.01 on
            'tue' => $mk(1, '2026-06-09', ['title' => 'Tempo', 'is_key' => true, 'dose_text' => '8km',
                'distance_min_m' => 8000.0, 'distance_max_m' => 8000.0]),                                     // missed (key: no flex)
            'wed' => $mk(1, '2026-06-10', [], 'rest'),                                                         // honoured
            'thu' => $mk(1, '2026-06-11', ['title' => 'Easy 12', 'dose_text' => '12km', 'distance_min_m' => 12000.0,
                'distance_max_m' => 12000.0]),                                                                // moved (+1, run on Friday)
            'sat' => $mk(1, '2026-06-13', ['title' => 'Up to 8'], 'ceiling'),                                 // within the ceiling
            'sun' => $mk(1, '2026-06-14', ['title' => 'Long', 'skip_reason' => 'illness']),                   // skipped
            // week 2, current
            'mon2' => $mk(2, '2026-06-15', ['title' => 'Easy, not costed'], 'dash'),                          // done, a dash load
            'tue2' => $mk(2, '2026-06-16', ['title' => 'Easy 8', 'dose_text' => '6-8km', 'distance_min_m' => 6000.0,
                'distance_max_m' => 8000.0]),                                                                 // open (flex window)
            'wed2' => $mk(2, '2026-06-17', ['title' => 'Today 6']),                                            // today, pending
            'thu2' => $mk(2, '2026-06-18', ['sport_type' => 'WeightTraining', 'title' => 'Snaga', 'dose_text' => null,
                'distance_min_m' => null, 'distance_max_m' => null], 'dash'),                                 // ahead, no distance by nature
            'sat2' => $mk(2, '2026-06-20', ['title' => 'Long 16', 'is_key' => true, 'dose_text' => '16km',
                'distance_min_m' => 16000.0, 'distance_max_m' => 16000.0, 'load_planned' => 110.0]),         // ahead, key
            // week 3, ahead
            'tue3' => $mk(3, '2026-06-23', ['title' => 'Easy 8']),
            'race' => $mk(3, '2026-06-28', ['title' => 'Race', 'is_key' => true, 'dose_text' => '21.1km',
                'distance_min_m' => 21100.0, 'distance_max_m' => 21100.0, 'load_planned' => 150.0]),
        ];

        // what happened
        F::run($user, '2026-06-08', ['distance_m' => 10100.0]);
        F::run($user, '2026-06-12', ['distance_m' => 12500.0]);
        F::run($user, '2026-06-13', ['distance_m' => 5000.0]);
        F::run($user, '2026-06-15', ['distance_m' => 7000.0]);
        F::run($user, '2026-06-16', ['distance_m' => 4000.0, 'sport_type' => 'Ride', 'name' => 'Synthetic ride']);

        return ['plan' => $p, 'weeks' => $w, 'race' => $race, 's' => $s];
    }
}
