<?php

declare(strict_types=1);

use App\Domain\Training\Analytics\Figures;

/*
| Figures::notApplicable: the figures a sport cannot have, for synthetic rows of each kind.
| Figures::shape is the one way every resource hands a session out.
*/

dataset('not applicable', [
    'run outdoors' => [['sport_type' => 'Run', 'distance_m' => 10000.0, 'total_elevation_gain_m' => 50.0, 'elev_high_m' => 120.0, 'elev_low_m' => 80.0], []],
    'ride with a climb' => [['sport_type' => 'Ride', 'distance_m' => 30000.0, 'total_elevation_gain_m' => 200.0, 'elev_high_m' => 300.0, 'elev_low_m' => 100.0], ['pace', 'gap', 'decoupling']],
    'flat ride, no altitude' => [['sport_type' => 'Ride', 'distance_m' => 30000.0, 'total_elevation_gain_m' => 0.0, 'elev_high_m' => 0.0, 'elev_low_m' => 0.0], ['pace', 'gap', 'elevation', 'decoupling']],
    'pool' => [['sport_type' => 'Swim', 'distance_m' => 1500.0, 'total_elevation_gain_m' => 0.0], ['pace', 'gap', 'elevation', 'decoupling']],
    'gym, Strava zeros' => [['sport_type' => 'WeightTraining', 'distance_m' => 0.0, 'total_elevation_gain_m' => 0.0], Figures::ALL],
    'gym, nulls' => [['sport_type' => 'WeightTraining', 'distance_m' => null, 'total_elevation_gain_m' => null, 'span_m' => null], Figures::ALL],
    'HIIT that stored kilometres' => [['sport_type' => 'HighIntensityIntervalTraining', 'distance_m' => 2500.0, 'total_elevation_gain_m' => 0.0, 'span_m' => 120.0], ['pace', 'gap', 'elevation', 'decoupling']],
    'treadmill' => [['sport_type' => 'Run', 'distance_m' => 5000.0, 'total_elevation_gain_m' => 0.0, 'trainer' => 1], []],
    'flat walk' => [['sport_type' => 'Walk', 'distance_m' => 3000.0, 'total_elevation_gain_m' => 0.0, 'elev_high_m' => 200.0, 'elev_low_m' => 190.0], []],
    'table tennis' => [['sport_type' => 'TableTennis', 'distance_m' => 800.0, 'total_elevation_gain_m' => 0.0], ['pace', 'gap', 'elevation', 'decoupling']],
    'hike without numbers' => [['sport_type' => 'Hike', 'distance_m' => null, 'total_elevation_gain_m' => null], []],
    'no sport' => [['sport_type' => null], ['pace', 'gap', 'elevation', 'decoupling']],
]);

it('names the figures a session does not have', function (array $row, array $expected) {
    expect(Figures::notApplicable($row))->toBe($expected);
})->with('not applicable');

it('blanks GAP, NGP, decoupling and EF on a ride and keeps them on a run', function () {
    $metrics = ['gap_avg_speed_mps' => 3.2, 'gap_distance_m' => 30500.0, 'ngp_speed_mps' => 3.3,
        'efficiency_factor' => 1.6, 'decoupling_pct' => 4.2, 'vam_m_per_h' => 300.0, 'elevation_loss_m' => 190.0];
    $base = ['distance_m' => 30000.0, 'moving_time_s' => 3600, 'total_elevation_gain_m' => 200.0,
        'elev_high_m' => 300.0, 'elev_low_m' => 100.0, 'span_m' => 9000.0] + $metrics;

    $ride = Figures::shape(['sport_type' => 'Ride'] + $base);
    $run = Figures::shape(['sport_type' => 'Run'] + $base);

    foreach (['gap_avg_speed_mps', 'gap_distance_m', 'gap_s_per_km', 'ngp_speed_mps', 'efficiency_factor', 'decoupling_pct', 'pace_s_per_km'] as $column) {
        expect($ride[$column])->toBeNull("ride {$column}")
            ->and($run[$column])->not->toBeNull("run {$column}");
    }
    expect($ride['not_applicable'])->toBe(['pace', 'gap', 'decoupling'])
        ->and($ride['total_elevation_gain_m'])->toBe(200.0) // a measured climb is a climb on any sport
        ->and($ride['distance_m'])->toBe(30000.0)
        ->and($run['not_applicable'])->toBe([])
        ->and($run['pace_s_per_km'])->toBe(120.0)
        ->and($run['gap_s_per_km'])->toBe(312.5);
});

it('blanks a gym session\'s climb, descent and climbing rate and keeps its heart-rate numbers', function () {
    $gym = Figures::shape(['sport_type' => 'WeightTraining', 'distance_m' => null, 'moving_time_s' => 3300,
        'total_elevation_gain_m' => null, 'elevation_loss_m' => 30.0, 'vam_m_per_h' => 90.0,
        'span_m' => null, 'hrtss' => 41.0, 'decoupling_pct' => 2.0]);

    expect($gym['not_applicable'])->toBe(Figures::ALL)
        ->and($gym['elevation_loss_m'])->toBeNull()
        ->and($gym['vam_m_per_h'])->toBeNull()
        ->and($gym['decoupling_pct'])->toBeNull()
        ->and($gym['pace_s_per_km'])->toBeNull()
        ->and($gym['hrtss'])->toBe(41.0);
});
