<?php

namespace App\Console\Commands;

use App\Domain\Strava\StravaConfig;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * The application's Strava webhook subscription (one per application).
 *
 *   mp:strava-webhook            show it (id and callback URL), or say there is none
 *   mp:strava-webhook create     create it for https://<APP_URL>/api/v1/strava/webhook; Strava
 *                                validates the callback with our verify token while it waits
 *   mp:strava-webhook delete     delete it (rollback)
 *
 * Uses the application's client id and secret only (no athlete token). Prints the subscription id
 * (not a secret) to put in secrets/strava.env as STRAVA_WEBHOOK_SUBSCRIPTION_ID; never prints a
 * credential.
 */
class StravaWebhookCommand extends Command
{
    protected $signature = 'mp:strava-webhook {action=show : show | create | delete}';

    protected $description = "Show, create or delete the application's Strava webhook subscription";

    public function handle(): int
    {
        if (! StravaConfig::webhookConfigured()) {
            $this->error('Strava is not configured for a webhook: it needs the application\'s id and secret (./mp strava) and STRAVA_VERIFY_TOKEN in secrets/strava.env.');

            return self::FAILURE;
        }
        $base = rtrim((string) config('strava.api_base'), '/').'/push_subscriptions';
        $auth = ['client_id' => StravaConfig::clientId(), 'client_secret' => StravaConfig::clientSecret()];

        try {
            $existing = Http::acceptJson()->timeout(30)->get($base, $auth);
            $list = $existing->successful() && is_array($existing->json()) ? $existing->json() : null;
            if ($list === null) {
                $this->error("Strava answered {$existing->status()} to the subscription list.");

                return self::FAILURE;
            }

            switch ($this->argument('action')) {
                case 'show':
                    if ($list === []) {
                        $this->line('No webhook subscription.');
                    }
                    foreach ($list as $s) {
                        $this->line(sprintf('subscription %s -> %s', $s['id'] ?? '?', $s['callback_url'] ?? '?'));
                    }

                    return self::SUCCESS;

                case 'create':
                    if ($list !== []) {
                        $this->line(sprintf('Already subscribed: %s -> %s (delete it first to change it).', $list[0]['id'] ?? '?', $list[0]['callback_url'] ?? '?'));

                        return self::SUCCESS;
                    }
                    $created = Http::asForm()->acceptJson()->timeout(60)->post($base, $auth + [
                        'callback_url' => StravaConfig::webhookUrl(),
                        'verify_token' => StravaConfig::verifyToken(),
                    ]);
                    if (! $created->successful() || ! is_numeric($created->json('id'))) {
                        $this->error("Strava refused the subscription ({$created->status()}). Is ".StravaConfig::webhookUrl().' reachable from the internet?');

                        return self::FAILURE;
                    }
                    $this->line('Created subscription '.$created->json('id').' -> '.StravaConfig::webhookUrl());
                    $this->line('Add STRAVA_WEBHOOK_SUBSCRIPTION_ID='.$created->json('id').' to secrets/strava.env (events from any other subscription are then ignored).');

                    return self::SUCCESS;

                case 'delete':
                    foreach ($list as $s) {
                        $deleted = Http::acceptJson()->timeout(30)->delete($base.'/'.(int) ($s['id'] ?? 0).'?'.http_build_query($auth));
                        $this->line(sprintf('subscription %s: %s', $s['id'] ?? '?', $deleted->successful() ? 'deleted' : "Strava answered {$deleted->status()}"));
                    }
                    if ($list === []) {
                        $this->line('No webhook subscription to delete.');
                    }

                    return self::SUCCESS;
            }
        } catch (ConnectionException) {
            $this->error('Strava could not be reached.');

            return self::FAILURE;
        }

        $this->error('The action is show, create or delete.');

        return self::FAILURE;
    }
}
