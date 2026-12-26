<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\ToolError;
use App\Domain\Strength\Payloads\SessionPayload;
use App\Domain\Strength\SessionWriter;
use App\Models\AiRunToken;
use App\Models\StrengthSession;

/**
 * Processing a gym session, the write: answer the lines of the run's one session through
 * SessionWriter::applyParse - the same exercise book, resolution and set rules as a session
 * created from its sets. The session is the token's; the tool takes no session id.
 */
final class ParseStrengthSessionTool extends McpTool
{
    protected string $name = 'parse_strength_session';

    protected string $title = 'Parse the gym session';

    protected string $description = <<<'TXT'
        Write the parse of this run's gym session (the one session_to_parse returned; there is no session id to pass). `items`: one per movement, each with `line` (one line of the sentence, copied verbatim from session_to_parse.lines), the movement - `exercise` (a catalogue id such as Back_Squat, from strength view=search/resolve), `user_exercise_id` (an entry of the athlete's exercise book) or `name` (an ENGLISH name for a movement neither knows; never a Serbian name - the athlete's word goes in aliases) -, `metric` (the LINE's own: weight_reps, reps for a banded or bodyweight line even when the movement is usually weighted, time for holds, distance for carries), `basis` (text = read from the sentence, estimate = you inferred a number; never athlete), `note` (your reading, in the athlete's language, e.g. "dve bučice po 10 kg = 20 kg") and `sets`: one object per set in order {reps, weight_kg (null = bodyweight or band, never 0), seconds, distance_m, per_side, kind normal|warmup|dropset|failure, rpe}. "5x5 85" is five sets; "5-4-4-3-3" is five sets; "2 x 6 x 16kg" before a one-leg movement (bugarski, iskoraci) is ONE set with per_side true and reps 6 per leg; on Bulgarian split squats the kilograms written are the total of both dumbbells. `context`: header lines ("3 serije:", "noge") whose meaning you applied to the lines below. `aliases`: [{exercise | user_exercise_id, alias}] - the athlete's word for a movement, taught in this same call (it resolves this call's items too). `question`: what only the athlete can answer (at most two or three, batched, in their units); with it, unanswered lines wait. A line sent again replaces its earlier answer. The session becomes parsed only when every line is answered; the answer says which lines are still open. Refused rows (learned.refused) must be reported to the athlete.
        TXT;

    public function scopes(): array
    {
        return [AiRunToken::SCOPE_STRENGTH_PARSE];
    }

    public function writes(): bool
    {
        return true;
    }

    protected function properties(): array
    {
        $set = ['type' => 'object', 'additionalProperties' => false, 'properties' => [
            'reps' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 500],
            'weight_kg' => ['type' => ['number', 'null'], 'exclusiveMinimum' => 0, 'maximum' => 500, 'description' => 'Null for bodyweight or a band; never 0.'],
            'seconds' => ['type' => ['number', 'null'], 'minimum' => 0, 'maximum' => 7200],
            'distance_m' => ['type' => ['number', 'null'], 'minimum' => 0, 'maximum' => 100000],
            'per_side' => ['type' => 'boolean', 'description' => 'Left then right is one set; reps are per side.'],
            'kind' => ['type' => 'string', 'enum' => ['normal', 'warmup', 'dropset', 'failure']],
            'rpe' => ['type' => ['number', 'null'], 'minimum' => 0, 'maximum' => 10],
        ]];

        return [
            'items' => ['type' => 'array', 'maxItems' => 40, 'items' => ['type' => 'object', 'additionalProperties' => false,
                'required' => ['line', 'metric', 'basis', 'sets'], 'properties' => [
                    'line' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4000, 'description' => 'One line of the sentence, verbatim.'],
                    'exercise' => ['type' => 'string', 'maxLength' => 128, 'description' => 'A catalogue id (e.g. Back_Squat).'],
                    'user_exercise_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'An entry of the athlete\'s exercise book.'],
                    'name' => ['type' => 'string', 'maxLength' => 120, 'description' => 'English name of a movement neither the book nor the catalogue has.'],
                    'metric' => ['type' => 'string', 'enum' => ['weight_reps', 'reps', 'time', 'distance']],
                    'basis' => ['type' => 'string', 'enum' => ['text', 'estimate', 'photo']],
                    'note' => ['type' => 'string', 'maxLength' => 1000],
                    'sets' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 60, 'items' => $set],
                ]]],
            'context' => ['type' => 'array', 'maxItems' => 60, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4000], 'description' => 'Header lines, verbatim.'],
            'aliases' => ['type' => 'array', 'maxItems' => 30, 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['alias'], 'properties' => [
                'exercise' => ['type' => 'string', 'maxLength' => 128, 'description' => 'A catalogue id.'],
                'user_exercise_id' => ['type' => 'integer', 'minimum' => 1],
                'alias' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 80, 'description' => 'The athlete\'s word for it.'],
            ]]],
            'question' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500, 'description' => 'What only the athlete can answer, in their units.'],
        ];
    }

    protected function run(McpRun $run, array $args): array
    {
        $session = $run->strengthSessionId() === null ? null : StrengthSession::query()->find($run->strengthSessionId());
        if ($session === null) {
            throw ToolError::of('not_found', 'The session of this run is gone. Stop and say so.');
        }
        $result = (new SessionWriter($run->user))->applyParse($session, $args);

        return [
            'written' => true,
            'state' => $result['session']->status->value,
            'open_lines' => $result['learned']['open_lines'],
            'learned' => array_diff_key($result['learned'], ['open_lines' => 1]),
            'session' => SessionPayload::build($this->context($run), $result['session']),
        ];
    }
}
