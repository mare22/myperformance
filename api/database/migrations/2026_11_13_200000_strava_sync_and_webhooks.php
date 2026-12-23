<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The app's own Strava link:
 * what the account last went wrong with, when its token was last rotated, and the webhook's
 * event log.
 *
 * strava_webhook_events is global on purpose: an event names a Strava athlete, not one of our
 * users (it may name nobody here), and it arrives with no signed-in user. The unique key is the
 * whole event, so Strava's retries and duplicates make one row (idempotent); processed rows are
 * pruned after 30 days (mp:strava-sync). The handler never trusts the body: a delete or a
 * deauthorization is confirmed with Strava before anything changes (App\Domain\Strava\Webhook).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strava_accounts', function (Blueprint $t) {
            $t->string('last_error', 32)->nullable()->comment('a code: token_invalid | deauthorized | scope_missing | ...');
            $t->timestampTz('last_error_at')->nullable();
            $t->timestampTz('token_refreshed_at')->nullable()->comment('the last refresh-token rotation');
        });

        Schema::create('strava_webhook_events', function (Blueprint $t) {
            $t->id();
            $t->bigInteger('subscription_id');
            $t->bigInteger('owner_id')->comment('the Strava athlete id');
            $t->string('object_type', 16)->comment('activity | athlete');
            $t->bigInteger('object_id');
            $t->string('aspect_type', 16)->comment('create | update | delete');
            $t->bigInteger('event_time')->comment('epoch seconds, as Strava sent it');
            $t->jsonb('updates')->nullable();
            $t->timestampTz('received_at');
            $t->timestampTz('processed_at')->nullable();
            $t->string('outcome', 32)->nullable();
            $t->unique(['subscription_id', 'owner_id', 'object_type', 'object_id', 'aspect_type', 'event_time'], 'strava_webhook_events_event_unique');
            $t->index(['processed_at']);
        });

        DB::statement("alter table strava_webhook_events add constraint strava_webhook_events_object_type_check check (object_type in ('activity', 'athlete'))");
        DB::statement("alter table strava_webhook_events add constraint strava_webhook_events_aspect_type_check check (aspect_type in ('create', 'update', 'delete'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('strava_webhook_events');
        Schema::table('strava_accounts', function (Blueprint $t) {
            $t->dropColumn(['last_error', 'last_error_at', 'token_refreshed_at']);
        });
    }
};
