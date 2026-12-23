<?php

declare(strict_types=1);

namespace App\Domain\Garmin;

/**
 * Garmin's activity type (`activityType.typeKey`) in the app's vocabulary: Strava's sport_type,
 * verbatim, and whether the session was indoors, which
 * Strava keeps as `trainer` (a treadmill run is a Run with trainer; Strava stored every strength
 * session from a Garmin watch as WeightTraining with trainer). Data in code, like Activity::FOOT;
 * a change is replayed from the raw store (`mp:garmin-remap`), never by downloading again.
 *
 * A type the map does not know is read by its words (running, cycling, swimming...) and reported
 * as not known; anything else is a Workout.
 */
final class GarminSports
{
    /** @var array<string, array{0: string, 1: bool}> typeKey => [sport_type, indoors] */
    public const MAP = [
        // on foot
        'running' => ['Run', false], 'street_running' => ['Run', false], 'track_running' => ['Run', false],
        'ultra_run' => ['Run', false], 'obstacle_run' => ['Run', false], 'trail_running' => ['TrailRun', false],
        'treadmill_running' => ['Run', true], 'indoor_running' => ['Run', true], 'virtual_run' => ['VirtualRun', true],
        'walking' => ['Walk', false], 'casual_walking' => ['Walk', false], 'speed_walking' => ['Walk', false],
        'indoor_walking' => ['Walk', true], 'hiking' => ['Hike', false], 'rucking' => ['Hike', false],
        'mountaineering' => ['Hike', false],
        // cycling
        'cycling' => ['Ride', false], 'road_biking' => ['Ride', false], 'track_cycling' => ['Ride', false],
        'cyclocross' => ['Ride', false], 'recumbent_cycling' => ['Ride', false], 'bmx' => ['Ride', false],
        'mountain_biking' => ['MountainBikeRide', false], 'downhill_biking' => ['MountainBikeRide', false],
        'gravel_cycling' => ['GravelRide', false], 'e_bike_fitness' => ['EBikeRide', false],
        'e_bike_mountain' => ['EMountainBikeRide', false], 'e_enduro_mtb' => ['EMountainBikeRide', false],
        'indoor_cycling' => ['Ride', true], 'virtual_ride' => ['VirtualRide', true],
        'hand_cycling' => ['Handcycle', false], 'indoor_hand_cycling' => ['Handcycle', true],
        // swimming
        'lap_swimming' => ['Swim', true], 'open_water_swimming' => ['Swim', false], 'swimming' => ['Swim', false],
        // gym and classes
        'strength_training' => ['WeightTraining', true], 'fitness_equipment' => ['Workout', true],
        'indoor_cardio' => ['Workout', true], 'hiit' => ['HighIntensityIntervalTraining', true],
        'yoga' => ['Yoga', true], 'pilates' => ['Pilates', true], 'elliptical' => ['Elliptical', true],
        'stair_climbing' => ['StairStepper', true], 'floor_climbing' => ['StairStepper', true],
        'indoor_rowing' => ['Rowing', true], 'breathwork' => ['Workout', true], 'meditation' => ['Workout', true],
        'mobility' => ['Workout', true],
        // climbing
        'indoor_climbing' => ['RockClimbing', true], 'bouldering' => ['RockClimbing', false],
        'rock_climbing' => ['RockClimbing', false],
        // racket and team sports
        'tennis' => ['Tennis', false], 'tennis_v2' => ['Tennis', false], 'table_tennis' => ['TableTennis', true],
        'pickleball' => ['Pickleball', false], 'badminton' => ['Badminton', true], 'squash' => ['Squash', true],
        'racquetball' => ['Racquetball', true], 'soccer' => ['Soccer', false], 'golf' => ['Golf', false],
        // winter
        'resort_skiing' => ['AlpineSki', false], 'resort_skiing_snowboarding' => ['AlpineSki', false],
        'resort_skiing_snowboarding_ws' => ['AlpineSki', false], 'resort_snowboarding' => ['Snowboard', false],
        'backcountry_skiing' => ['BackcountrySki', false], 'backcountry_skiing_snowboarding_ws' => ['BackcountrySki', false],
        'cross_country_skiing' => ['NordicSki', false], 'cross_country_skiing_ws' => ['NordicSki', false],
        'skate_skiing_ws' => ['NordicSki', false], 'snowshoeing' => ['Snowshoe', false], 'snowshoeing_ws' => ['Snowshoe', false],
        'skating' => ['IceSkate', false], 'ice_skating' => ['IceSkate', false], 'inline_skating' => ['InlineSkate', false],
        // water
        'stand_up_paddleboarding' => ['StandUpPaddling', false], 'stand_up_paddleboarding_v2' => ['StandUpPaddling', false],
        'kayaking' => ['Kayaking', false], 'kayaking_v2' => ['Kayaking', false],
        'whitewater_rafting_kayaking' => ['Kayaking', false], 'paddling' => ['Canoeing', false], 'paddling_v2' => ['Canoeing', false],
        'rowing' => ['Rowing', false], 'rowing_v2' => ['Rowing', false], 'surfing' => ['Surfing', false],
        'surfing_v2' => ['Surfing', false], 'windsurfing' => ['Windsurf', false], 'windsurfing_v2' => ['Windsurf', false],
        'kiteboarding' => ['Kitesurf', false], 'kiteboarding_v2' => ['Kitesurf', false], 'sailing' => ['Sail', false],
        'sailing_v2' => ['Sail', false],
        // other
        'wheelchair_push_walk' => ['Wheelchair', false], 'wheelchair_push_run' => ['Wheelchair', false],
        'multi_sport' => ['Workout', false], 'other' => ['Workout', false],
    ];

    /** For a type the map does not know: words in the key => sport_type, the first that matches. */
    private const WORDS = [
        'swim' => 'Swim', 'cycl' => 'Ride', 'bik' => 'Ride', 'ride' => 'Ride', 'trail_run' => 'TrailRun',
        'run' => 'Run', 'walk' => 'Walk', 'hik' => 'Hike', 'yoga' => 'Yoga', 'strength' => 'WeightTraining',
    ];

    /**
     * @return array{sport_type: string, trainer: bool, known: bool}
     */
    public static function map(?string $typeKey): array
    {
        $key = $typeKey === null ? '' : strtolower(trim($typeKey));
        if (isset(self::MAP[$key])) {
            [$sport, $indoors] = self::MAP[$key];

            return ['sport_type' => $sport, 'trainer' => $indoors, 'known' => true];
        }
        $indoors = $key !== '' && (bool) preg_match('/(^|_)(indoor|treadmill|virtual)(_|$)/', $key);
        foreach (self::WORDS as $word => $sport) {
            if ($key !== '' && str_contains($key, $word)) {
                return ['sport_type' => $sport, 'trainer' => $indoors, 'known' => false];
            }
        }

        return ['sport_type' => 'Workout', 'trainer' => $indoors, 'known' => false];
    }
}
