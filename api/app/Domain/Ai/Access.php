<?php

declare(strict_types=1);

namespace App\Domain\Ai;

use App\Models\AiJob;
use App\Models\AiSetting;
use App\Models\Enums\AiJobStatus;
use App\Models\Enums\AiProvider;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * May this user start a run now? Asked before anything is stored or queued, and again by the
 * queued job before it hands the run to mp-agent (a budget can run out while runs wait):
 *
 * - 409 `ai_not_configured`: no provider, or no credential for it;
 * - 402 `budget_exceeded`: an API key whose monthly budget is spent (this month's API-key runs);
 * - 429 `rate_limited`: more runs this hour than config('ai.limits.*_runs_per_hour').
 */
final class Access
{
    public const CHAT = 'chat';

    public const PROCESSING = 'processing';

    public const TEST = 'test';

    /** The user's settings when they can run at all, else the refusal. */
    public static function configured(User $user): AiSetting
    {
        $s = Settings::of($user);
        if (! $s->exists || ! $s->isEnabled()) {
            throw AiError::conflict('ai_not_configured', 'The AI is off for this account: choose a provider and paste its credential in Settings -> AI.');
        }

        return $s;
    }

    public static function withinBudget(User $user, AiSetting $s): void
    {
        $remaining = self::remainingBudget($user, $s);
        if ($remaining !== null && $remaining <= 0.0) {
            throw new AiError(402, 'budget_exceeded', 'This month\'s budget for the API key is spent. Raise it in Settings -> AI, or wait for the next month.', [
                'budget_usd' => (float) $s->monthly_budget_usd,
                'spent_usd' => Usage::apiKeySpend($user),
            ]);
        }
    }

    /** Dollars left this month for an API key with a budget; null = no cap applies. */
    public static function remainingBudget(User $user, AiSetting $s): ?float
    {
        if ($s->provider !== AiProvider::ApiKey || $s->monthly_budget_usd === null) {
            return null;
        }

        return round((float) $s->monthly_budget_usd - Usage::apiKeySpend($user), 6);
    }

    /** The lock class of a user's budget reservations (pg_advisory_xact_lock(class, user)). */
    public const BUDGET_LOCK_CLASS = 5_301;

    /**
     * Reserve what a run that is starting may spend (RunStarter, the run already claimed): the
     * month's remainder, less what the user's other running runs reserved, at most
     * ai.budget.max_run_usd. Stored on the run (input.max_budget_usd), sent as its cap. Under a
     * per-user lock, so two runs starting together never both count the same dollars.
     *
     * Returns ['cap' => dollars] (null: no budget applies), or ['wait' => true] when other runs hold
     * the rest (try again when they end), or ['spent' => true] when nothing is left at all.
     *
     * @return array{cap?: float|null, wait?: bool, spent?: bool}
     */
    public static function reserve(User $user, AiSetting $s, AiJob $job): array
    {
        $remaining = self::remainingBudget($user, $s);
        if ($remaining === null) {
            return ['cap' => null];
        }

        return DB::transaction(function () use ($user, $remaining, $job): array {
            DB::select('select pg_advisory_xact_lock(?::int, ?::int)', [self::BUDGET_LOCK_CLASS, (int) $user->getKey()]);
            $reserved = (float) AiJob::query()->where('status', AiJobStatus::Running->value)->whereKeyNot($job->getKey())
                ->where('provider', AiProvider::ApiKey->value)
                ->sum(DB::raw("coalesce((input->>'max_budget_usd')::numeric, 0)"));
            $available = $remaining - $reserved;
            // whole cents, rounded down: the cap never exceeds what is left
            $cap = floor(round(min($available, (float) config('ai.budget.max_run_usd', 5.0)) * 100, 4)) / 100;
            if ($cap < 0.01) {
                return $reserved > 0 ? ['wait' => true] : ['spent' => true];
            }
            $job->input = array_merge(is_array($job->input) ? $job->input : [], ['max_budget_usd' => $cap]);
            $job->save();

            return ['cap' => $cap];
        });
    }

    /** A run's reservation (input.max_budget_usd), or null. */
    public static function reservationOf(AiJob $job): ?float
    {
        $v = is_array($job->input) ? ($job->input['max_budget_usd'] ?? null) : null;

        return is_int($v) || is_float($v) ? (float) $v : null;
    }

    /**
     * The price of a model call the CLI never priced (cut off mid-answer), from ai.prices; null
     * when the model is not there (the cost stays unknown).
     *
     * @param  array<string, mixed>  $usage  input_tokens, output_tokens, cache_read_input_tokens, cache_creation_input_tokens
     */
    public static function priceOf(?string $model, array $usage): ?float
    {
        $p = $model === null ? null : (config('ai.prices.'.$model) ?? null);
        if (! is_array($p)) {
            return null;
        }
        $n = fn (string $k) => max(0, (int) ($usage[$k] ?? 0));

        return round(($n('input_tokens') * (float) $p['input'] + $n('output_tokens') * (float) $p['output']
            + $n('cache_read_input_tokens') * (float) $p['cache_read'] + $n('cache_creation_input_tokens') * (float) $p['cache_write']) / 1_000_000, 6);
    }

    /** Count one run against the hourly limit of its kind, or refuse it. */
    public static function hit(User $user, string $kind, int $runs = 1): void
    {
        $max = match ($kind) {
            self::CHAT => (int) config('ai.limits.chat_runs_per_hour', 30),
            self::PROCESSING => (int) config('ai.limits.processing_runs_per_hour', 120),
            default => (int) config('ai.limits.test_runs_per_hour', 6),
        };
        $key = "ai:runs:{$kind}:{$user->getKey()}";
        if (RateLimiter::attempts($key) + $runs > $max) {
            $wait = max(1, RateLimiter::availableIn($key));
            throw AiError::throttled('rate_limited', "At most {$max} runs of this kind an hour.", $wait);
        }
        for ($i = 0; $i < $runs; $i++) {
            RateLimiter::hit($key, 3600);
        }
    }

    /** Everything a new run must pass, in the order a user can act on. */
    public static function assertCanStart(User $user, string $kind, int $runs = 1): AiSetting
    {
        $s = self::configured($user);
        self::withinBudget($user, $s);
        self::hit($user, $kind, $runs);

        return $s;
    }
}
