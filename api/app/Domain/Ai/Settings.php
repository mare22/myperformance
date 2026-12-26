<?php

declare(strict_types=1);

namespace App\Domain\Ai;

use App\Models\AiJob;
use App\Models\AiSetting;
use App\Models\Enums\AiJobStatus;
use App\Models\Enums\AiProvider;
use App\Models\User;
use Illuminate\Validation\Rule;

/**
 * A user's AI settings (Settings -> AI): whose credential runs
 * their AI (their own Claude subscription token, their own API key, or none), the model and the
 * effort, and a monthly budget for an API key.
 *
 * The secret is write-only: it is encrypted with the app key (AiSetting's cast), and every answer
 * - the user's own, a log line - shows at most `secret_hint`, its last four
 * characters. Changing the provider wipes the secret (a subscription token is not an API key).
 * Only a queued run decrypts it (credential()), and only to hand it to mp-agent for that run.
 */
final class Settings
{
    /** The CLI's aliases and the models they mean today. */
    public const MODELS = [
        'sonnet' => 'claude-sonnet-5-5',
        'opus' => 'claude-opus-5-5',
        'haiku' => 'claude-haiku-5-5',
    ];

    public const EFFORTS = ['low', 'medium', 'high'];

    /**
     * What a pasted credential may look like: printable ASCII without spaces, quotes or
     * backslashes (it becomes one environment variable of one process), 20-512 characters.
     */
    public const SECRET_PATTERN = '/^[\x21\x23-\x26\x28-\x5b\x5d-\x7e]{20,512}$/';

    /** The user's row, or the defaults (AI off) when they never saved one. */
    public static function of(User $user): AiSetting
    {
        /** @var AiSetting|null $row */
        $row = AiSetting::query()->where('user_id', $user->getKey())->first();

        return $row ?? new AiSetting;
    }

    /** @return array<string, mixed> what GET /api/v1/ai/settings answers */
    public static function payload(User $user): array
    {
        $s = self::of($user);
        $provider = $s->provider instanceof AiProvider ? $s->provider : AiProvider::from((string) ($s->provider ?? 'disabled'));
        $budget = $s->monthly_budget_usd === null ? null : (float) $s->monthly_budget_usd;

        return [
            'provider' => $provider->value,
            'model' => (string) $s->model,
            'model_id' => self::MODELS[(string) $s->model] ?? null,
            'effort' => (string) $s->effort,
            'monthly_budget_usd' => $budget,
            'budget_applies' => $provider === AiProvider::ApiKey,
            'secret' => [
                'set' => $s->secret !== null,
                'hint' => $s->secret === null ? null : $s->secret_hint,
                'updated_at' => $s->secret_updated_at?->toIso8601String(),
                'proved' => self::proved($s),
            ],
            'ready' => $s->exists && $s->isEnabled(),
            'usage' => Usage::monthToDate($user, $provider, $budget),
            'limits' => [
                'chat_runs_per_hour' => (int) config('ai.limits.chat_runs_per_hour'),
                'processing_runs_per_hour' => (int) config('ai.limits.processing_runs_per_hour'),
            ],
            'options' => [
                'providers' => AiProvider::values(),
                'models' => array_map(fn (string $alias, string $id) => ['alias' => $alias, 'model_id' => $id], array_keys(self::MODELS), self::MODELS),
                'efforts' => self::EFFORTS,
                'default_model' => AiSetting::DEFAULT_MODEL,
                'default_effort' => AiSetting::DEFAULT_EFFORT,
            ],
        ];
    }

    /**
     * Whether Claude has answered on the credential on file ("Test connection" or any other run):
     * of the runs made since it was stored, the last one that says anything about it - an answer,
     * or a refusal of the credential itself - was an answer. A run that failed for another reason
     * proves nothing either way.
     */
    private static function proved(AiSetting $s): bool
    {
        if (! $s->isEnabled() || $s->secret_updated_at === null) {
            return false;
        }
        $last = AiJob::query()
            ->where('user_id', $s->user_id)
            ->where('created_at', '>=', $s->secret_updated_at)
            ->where(fn ($q) => $q->where('status', AiJobStatus::Succeeded->value)
                ->orWhere(fn ($w) => $w->where('status', AiJobStatus::Failed->value)->where('error_kind', 'auth_failed')))
            ->orderByDesc('id')
            ->first(['id', 'status']);

        return $last?->status === AiJobStatus::Succeeded;
    }

    /**
     * PUT /api/v1/ai/settings: provider, model, effort, monthly_budget_usd - each optional,
     * merged field by field. A new provider wipes the stored secret.
     *
     * @param  array<string, mixed>  $body
     */
    public static function update(User $user, array $body): void
    {
        if (array_key_exists('secret', $body)) {
            throw AiError::field('secret', 'not_allowed', 'The secret is set with PUT /api/v1/ai/settings/secret.');
        }
        $data = AiError::validate($body, [
            'provider' => ['sometimes', 'required', 'string', Rule::in(AiProvider::values())],
            'model' => ['sometimes', 'required', 'string', Rule::in(array_keys(self::MODELS))],
            'effort' => ['sometimes', 'required', 'string', Rule::in(self::EFFORTS)],
            'monthly_budget_usd' => ['sometimes', 'nullable', 'numeric', 'gte:0', 'lte:10000'],
        ]);
        $s = self::of($user);
        if (isset($data['provider'])) {
            $before = $s->provider instanceof AiProvider ? $s->provider->value : (string) ($s->provider ?? 'disabled');
            if ($before !== $data['provider']) {
                $s->secret = null;
                $s->secret_updated_at = null;
            }
            $s->provider = $data['provider'];
        }
        foreach (['model', 'effort'] as $key) {
            if (isset($data[$key])) {
                $s->setAttribute($key, $data[$key]);
            }
        }
        if (array_key_exists('monthly_budget_usd', $data)) {
            $s->monthly_budget_usd = $data['monthly_budget_usd'] === null ? null : round((float) $data['monthly_budget_usd'], 2);
        }
        $s->save();
    }

    /** PUT /api/v1/ai/settings/secret: store the credential of the provider chosen. */
    public static function setSecret(User $user, mixed $secret): void
    {
        $s = self::of($user);
        $provider = $s->provider instanceof AiProvider ? $s->provider : AiProvider::from((string) ($s->provider ?? 'disabled'));
        if ($provider === AiProvider::Disabled) {
            throw AiError::conflict('provider_disabled', 'Choose a provider (subscription or api_key) before pasting its credential.');
        }
        if (! is_string($secret) || trim($secret) === '') {
            throw AiError::field('secret', 'required', 'The credential is required.');
        }
        $secret = trim($secret);
        if (preg_match(self::SECRET_PATTERN, $secret) !== 1) {
            throw AiError::field('secret', 'invalid', 'That does not look like a credential: 20-512 printable characters without spaces or quotes.');
        }
        // the two kinds Anthropic issues today; a mix-up would only fail at the first run
        if ($provider === AiProvider::ApiKey && str_starts_with($secret, 'sk-ant-oat')) {
            throw AiError::field('secret', 'looks_like_oauth_token', 'This is a subscription token (claude setup-token); choose the subscription provider for it.');
        }
        if ($provider === AiProvider::Subscription && str_starts_with($secret, 'sk-ant-api')) {
            throw AiError::field('secret', 'looks_like_api_key', 'This is an API key; choose the api_key provider for it.');
        }
        $s->secret = $secret;
        $s->secret_updated_at = now();
        $s->save();
    }

    /** DELETE /api/v1/ai/settings/secret */
    public static function clearSecret(User $user): void
    {
        $s = self::of($user);
        if (! $s->exists) {
            return;
        }
        $s->secret = null;
        $s->secret_updated_at = null;
        $s->save();
    }

    /**
     * The credential of a run, for mp-agent's POST /runs only (never stored elsewhere, logged or
     * queued): {type: oauth|api_key, secret}, or null when the user has none.
     *
     * @return array{type: string, secret: string}|null
     */
    public static function credential(AiSetting $s): ?array
    {
        if (! $s->exists || ! $s->isEnabled()) {
            return null;
        }
        $type = match ($s->provider) {
            AiProvider::Subscription => 'oauth',
            AiProvider::ApiKey => 'api_key',
            default => null,
        };

        return $type === null ? null : ['type' => $type, 'secret' => (string) $s->secret];
    }
}
