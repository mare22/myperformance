<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Activity sources: strava_accounts becomes the
 * provider-neutral source_connections, renamed in place rather than copied (Strava rotates the
 * refresh token on every exchange, so a copy would hold a spent token after the next rotation).
 *
 * - provider (strava | garmin); refresh_token is now `credential` (Strava's refresh token or the
 *   Garmin Personal API key, encrypted by the model); external_account_id (Strava's athlete id as
 *   digits, Garmin's garmin_guid); credential_expires_at, import_from (the switch anchor),
 *   paused_until and failures (Garmin's back-off).
 * - One live source per user, in the database: unique (user_id) where disconnected_at is null.
 *   One provider account, one app account: unique (provider, external_account_id).
 * - strava_athlete_id stays, kept equal to external_account_id on Strava rows by a trigger in
 *   both directions, so code that reads or writes either column works, through the view too.
 * - The view strava_accounts (automatically updatable, Strava rows only) keeps the table's
 *   former name and columns for code that reads, writes or locks it.
 *
 * activities gain garmin_activity_id and the source 'garmin'; sync_runs the source 'garmin'.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            alter table strava_accounts rename to source_connections;
            alter sequence strava_accounts_id_seq rename to source_connections_id_seq;
            alter index strava_accounts_pkey rename to source_connections_pkey;
            alter table source_connections rename constraint strava_accounts_user_id_foreign to source_connections_user_id_foreign;
            alter trigger strava_accounts_user_id_immutable on source_connections rename to source_connections_user_id_immutable;
            alter table source_connections drop constraint strava_accounts_user_id_unique;
            alter table source_connections drop constraint strava_accounts_strava_athlete_id_unique;

            alter table source_connections rename column refresh_token to credential;
            alter table source_connections alter column strava_athlete_id drop not null;
            alter table source_connections
                add column provider varchar(16) not null default 'strava',
                add column external_account_id varchar(64),
                add column credential_expires_at timestamp(0) with time zone,
                add column import_from timestamp(0) with time zone,
                add column paused_until timestamp(0) with time zone,
                add column failures smallint not null default 0;
            update source_connections set external_account_id = strava_athlete_id::text where provider = 'strava';

            alter table source_connections add constraint source_connections_provider_check
                check (provider in ('strava', 'garmin'));
            alter table source_connections add constraint source_connections_strava_account_check
                check (provider <> 'strava' or external_account_id is not null);
            alter table source_connections add constraint source_connections_live_credential_check
                check (disconnected_at is not null or credential is not null);

            create unique index source_connections_user_provider_unique on source_connections (user_id, provider);
            create unique index source_connections_one_live on source_connections (user_id) where disconnected_at is null;
            create unique index source_connections_provider_account_unique on source_connections (provider, external_account_id)
                where external_account_id is not null;

            create or replace function mp_source_connections_strava_id() returns trigger language plpgsql as $$
            begin
                if new.provider = 'strava' then
                    if tg_op = 'INSERT' then
                        if new.strava_athlete_id is not null then
                            new.external_account_id := new.strava_athlete_id::text;
                        elsif new.external_account_id is not null then
                            new.strava_athlete_id := new.external_account_id::bigint;
                        end if;
                    elsif new.strava_athlete_id is distinct from old.strava_athlete_id then
                        new.external_account_id := new.strava_athlete_id::text;
                    elsif new.external_account_id is distinct from old.external_account_id then
                        new.strava_athlete_id := new.external_account_id::bigint;
                    end if;
                end if;
                return new;
            end
            $$;
            create trigger source_connections_strava_athlete_id before insert or update on source_connections
                for each row execute function mp_source_connections_strava_id();

            create view strava_accounts as
                select id, user_id, strava_athlete_id, access_token, credential as refresh_token, expires_at, scopes,
                       connected_at, disconnected_at, last_synced_at, created_at, updated_at, last_error, last_error_at,
                       token_refreshed_at
                from source_connections
                where provider = 'strava'
                with cascaded check option;

            alter table activities add column garmin_activity_id bigint;
            alter table activities add constraint activities_user_id_garmin_activity_id_unique unique (user_id, garmin_activity_id);
            alter table activities drop constraint activities_source_check;
            alter table activities add constraint activities_source_check check (source in ('strava', 'manual', 'garmin'));

            alter table sync_runs drop constraint sync_runs_source_check;
            alter table sync_runs add constraint sync_runs_source_check check (source in ('strava', 'import', 'garmin'));
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            delete from sync_runs where source = 'garmin';
            alter table sync_runs drop constraint sync_runs_source_check;
            alter table sync_runs add constraint sync_runs_source_check check (source in ('strava', 'import'));

            delete from activities where source = 'garmin';
            alter table activities drop constraint activities_source_check;
            alter table activities add constraint activities_source_check check (source in ('strava', 'manual'));
            alter table activities drop constraint activities_user_id_garmin_activity_id_unique;
            alter table activities drop column garmin_activity_id;

            drop view strava_accounts;
            drop trigger source_connections_strava_athlete_id on source_connections;
            drop function mp_source_connections_strava_id();
            delete from source_connections where provider <> 'strava';
            drop index source_connections_provider_account_unique;
            drop index source_connections_one_live;
            drop index source_connections_user_provider_unique;
            alter table source_connections drop constraint source_connections_live_credential_check;
            alter table source_connections drop constraint source_connections_strava_account_check;
            alter table source_connections drop constraint source_connections_provider_check;
            alter table source_connections
                drop column failures, drop column paused_until, drop column import_from,
                drop column credential_expires_at, drop column external_account_id, drop column provider;
            alter table source_connections alter column strava_athlete_id set not null;
            alter table source_connections rename column credential to refresh_token;

            alter table source_connections add constraint strava_accounts_strava_athlete_id_unique unique (strava_athlete_id);
            alter table source_connections add constraint strava_accounts_user_id_unique unique (user_id);
            alter trigger source_connections_user_id_immutable on source_connections rename to strava_accounts_user_id_immutable;
            alter table source_connections rename constraint source_connections_user_id_foreign to strava_accounts_user_id_foreign;
            alter index source_connections_pkey rename to strava_accounts_pkey;
            alter sequence source_connections_id_seq rename to strava_accounts_id_seq;
            alter table source_connections rename to strava_accounts;
            SQL);
    }
};
