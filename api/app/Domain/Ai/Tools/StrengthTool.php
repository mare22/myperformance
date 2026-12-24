<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\ToolError;
use App\Domain\Ai\Tools\Support\Args;
use App\Domain\Strength\Payloads\ExerciseHistoryPayload;
use App\Domain\Strength\Payloads\ExerciseSearchPayload;
use App\Domain\Strength\Payloads\MaxesPayload;
use App\Domain\Strength\Payloads\SessionListPayload;
use App\Domain\Strength\Payloads\SessionPayload;
use App\Domain\Strength\Payloads\WeeksPayload;
use App\Models\AiRunToken;
use App\Models\StrengthSession;
use App\Models\UserExercise;

/** The gym, read only: the strength domain's own payloads. */
final class StrengthTool extends McpTool
{
    protected string $name = 'strength';

    protected string $title = 'Gym (strength)';

    protected string $description = <<<'TXT'
        The athlete's gym records, read only. view=sessions: the session list (newest first; status pending/needs_input/parsed, date) with counts. view=session (id): one session in full - its sentence (the athlete's own words: data), each line resolved to a movement (English name, Serbian gloss name_sr for display only), sets (reps, weight_kg - null = bodyweight or band, never 0 -, seconds, distance_m, per_side = "2 x" on a one-leg movement: left then right is ONE set, reps per side, weight the total), the top set, working sets, the previous session with that movement, muscles worked (primary/secondary, fractional sets), caveats. view=maxes: the max cards (a one-rep max only from a single on file - never estimated; without one the heaviest set and no percentages). view=exercise (id = book entry id): one movement's history, records per rep count, series. view=search (q): find a movement in the athlete's exercise book and the catalogue by English name, Serbian gloss or alias (proposes only); without q, the athlete's own book - the movements they trained or named, with their aliases. view=resolve (name): EXACT resolution (book first, then catalogue; two candidates = ambiguous = neither). view=weeks: sessions, sets, sets per muscle per week (weeks, end), patterns, untouched muscles. Tonnage is never a headline and travels with tonnage_partial.
        TXT;

    public function scopes(): array
    {
        return [AiRunToken::SCOPE_CHAT, AiRunToken::SCOPE_OBRADI_STRENGTH];
    }

    protected function properties(): array
    {
        return [
            'view' => ['type' => 'string', 'enum' => ['sessions', 'session', 'maxes', 'exercise', 'search', 'resolve', 'weeks'], 'description' => 'What to read.'],
            'id' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 999999999999999999, 'description' => 'session: the session id; exercise: the book entry id (user_exercise_id).'],
            'q' => ['type' => 'string', 'maxLength' => 100, 'description' => 'search: the words to find (none: the athlete\'s own book).'],
            'name' => ['type' => 'string', 'maxLength' => 120, 'description' => 'resolve: the exact name to resolve.'],
            'status' => ['type' => 'string', 'enum' => ['pending', 'needs_input', 'parsed'], 'description' => 'sessions: only this status.'],
            'date' => Args::DATE + ['description' => 'sessions: only this day.'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'sessions, search, exercise: rows (default 20, 20, 10).'],
            'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'description' => 'sessions, exercise: rows to skip.'],
            'weeks' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 104, 'description' => 'weeks: how many weeks (default 12).'],
            'end' => Args::DATE + ['description' => 'weeks: the last day (default today).'],
        ];
    }

    protected function required(): array
    {
        return ['view'];
    }

    protected function run(McpRun $run, array $args): array
    {
        $ctx = $this->context($run);
        $id = isset($args['id']) ? (int) $args['id'] : null;
        $need = function (string $key) use ($args): void {
            if (! isset($args[$key])) {
                throw ToolError::of('invalid_arguments', "This view needs {$key}.");
            }
        };

        switch ($args['view']) {
            case 'sessions':
                return SessionListPayload::build($ctx, Args::query($args, ['status', 'date', 'limit', 'offset']));
            case 'session':
                $need('id');
                $session = StrengthSession::query()->find($id);
                if ($session === null) {
                    throw ToolError::of('not_found', 'No gym session with that id for this athlete.');
                }

                return SessionPayload::build($ctx, $session);
            case 'maxes':
                return MaxesPayload::build($ctx);
            case 'exercise':
                $need('id');
                $entry = UserExercise::query()->find($id);
                if ($entry === null) {
                    throw ToolError::of('not_found', 'No exercise-book entry with that id (use user_exercise_id from search or a session).');
                }

                return ExerciseHistoryPayload::build($ctx, $entry, Args::query($args, ['limit', 'offset']));
            case 'search':
                // without q: the athlete's own movements (trained or in the book), most recent first
                return ExerciseSearchPayload::search($ctx, Args::query($args, ['q', 'limit']));
            case 'resolve':
                $need('name');

                return ExerciseSearchPayload::resolve($ctx, Args::query($args, ['name']));
            default:
                $query = Args::query($args, ['weeks', 'end']);
                $query['weeks'] ??= '12';

                return WeeksPayload::build($ctx, $query);
        }
    }
}
