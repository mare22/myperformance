<?php

declare(strict_types=1);

namespace App\Domain\Strength\Payloads;

use App\Domain\Strength\ExerciseIndex;
use App\Domain\Strength\Rules;
use App\Domain\Training\Payloads\Context;
use App\Models\Enums\ParseStatus;
use App\Models\StrengthMax;
use App\Models\StrengthSession;
use App\Models\StrengthSet;

/**
 * The maxes as the coach reads them (StrengthTool, view maxes): the max cards (MaxCards) of the
 * main lifts the user has a weighed set or a max for, in card order, then of every other movement
 * with a max on file (by name); plus every movement trained, tested or in the book (most recently
 * trained first) and the fixed numbers the cards use.
 */
final class MaxesPayload
{
    /** @return array<string, mixed> */
    public static function build(Context $ctx): array
    {
        $index = ExerciseIndex::load($ctx->today);
        $cards = new MaxCards($ctx, $index);

        $refs = [];
        foreach (Rules::KEY_LIFTS as $slug) {
            $m = $index->forCatalogueSlug($slug);
            if ($m !== null) {
                $refs[] = $m['ref'];
            }
        }
        $others = array_values(array_filter($cards->testedRefs(), fn ($r) => ! in_array($r, $refs, true)));
        usort($others, fn ($a, $b) => mb_strtolower((string) $index->get($a)['name']) <=> mb_strtolower((string) $index->get($b)['name']));
        $out = [];
        foreach ([...$refs, ...$others] as $ref) {
            $card = $cards->card($ref);
            if ($card !== null) {
                $out[] = $card;
            }
        }

        $exercises = [];
        foreach ($index->all() as $m) {
            if ($m['sessions'] > 0 || $m['in_book'] || $m['tested']) {
                $exercises[] = ExerciseIndex::shape($m);
            }
        }
        usort($exercises, fn ($a, $b) => [$b['last_date'] ?? '', mb_strtolower($a['name'])] <=> [$a['last_date'] ?? '', mb_strtolower($b['name'])]);
        $trainedKey = array_values(array_filter($exercises, fn ($e) => $e['key_lift'] && $e['last_date'] !== null));
        $trained = array_values(array_filter($exercises, fn ($e) => $e['last_date'] !== null));
        $default = $trainedKey[0] ?? $trained[0] ?? null;

        $statuses = StrengthSession::query()->recorded()->groupBy('status')->selectRaw('status, count(*) as n')->toBase()->pluck('n', 'status');
        $sessions = (int) array_sum($statuses->all());
        $unparsed = $sessions - (int) ($statuses[ParseStatus::Parsed->value] ?? 0);
        $caveats = [];
        if ($unparsed > 0) {
            $caveats[] = ['code' => 'unparsed', 'n' => $unparsed, 'text' => 'sessions still waiting to be processed: their weights are on no card'];
        }
        if ($out === []) {
            $caveats[] = ['code' => 'no_cards', 'text' => 'no weighed set of a main lift and no max on file, so no cards'];
        }
        if ($cards->bodyMass() === null && array_filter($out, fn ($c) => $c['one_rm'] !== null) !== []) {
            $caveats[] = ['code' => 'no_body_mass', 'text' => 'no body mass in the profile, so no ratio of the max to it'];
        }

        return [
            'today' => $ctx->today,
            'cards' => $out,
            'exercises' => $exercises,
            'default_exercise' => $default === null ? null : $default['ref'],
            'key_lifts' => Rules::KEY_LIFTS,
            'percent_steps' => Rules::percentSteps(),
            'rounding' => ['step_kg' => Rules::ROUND_STEP_KG, 'rule' => 'nearest, halves up'],
            'heavy_pct' => Rules::HEAVY_PCT,
            'maintenance_days' => Rules::MAINTENANCE_DAYS,
            'body_mass' => ['kg' => $cards->bodyMass(), 'source' => $cards->bodyMass() === null ? null : 'profile'],
            'plates' => ['bar_kg' => Rules::BAR_KG, 'plates_kg' => Rules::PLATES_KG, 'equipment' => 'barbell'],
            'coverage' => [
                'sessions' => $sessions,
                'unparsed' => $unparsed,
                'maxes' => StrengthMax::query()->count(),
                'working_sets' => StrengthSet::query()->where('kind', '!=', 'warmup')->count(),
            ],
            'caveats' => $caveats,
            'basis' => [
                'one_rm' => 'the heaviest single on file: a max of one rep (tested or logged) or a logged working set of one; the heaviest weight wins, at the same weight a test, then the newer date. No single, no one-rep max: nothing is estimated from a set of more reps.',
                'heaviest' => 'the heaviest working set or test, warm-ups out; at the same weight more reps, then the earlier date',
                'rounding' => 'percentages of the one-rep max, 40 to 100 % in 5 % steps, to the nearest 2.5 kg',
                'heavy' => 'a working set or a test at 80 % of the card\'s max or more; one a week holds strength if the weight does not drop (Spiering 2021; Ronnestad 2010)',
                'plates' => 'plates per side of a 20 kg bar, barbell lifts only',
            ],
        ];
    }
}
