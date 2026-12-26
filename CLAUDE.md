# MyPerformance

A self-hosted training log, nutrition diary and AI coach for one athlete on their own machine.
`README.md` is the manual; this file is the rules for changing the code. There is no other
documentation: explain code in a comment next to it, never in a new `.md` file.

| Folder | What it is |
| --- | --- |
| `api/` | Laravel 12 JSON API under `/api/v1` (PHP 8.4, PostgreSQL 16, Redis, Horizon, Pest). Domain code in `app/Domain/*`, one payload class per screen. |
| `web/` | Vue 3 + TypeScript single-page app (Vite). `src/api/*` mirrors the API's payloads, `src/components/ui/` wraps the theme, `src/i18n/{sr,en}.json` holds every string. |
| `theme/` | The design system: `src/tokens.css`, `mp-` component classes, chart presets, the showcase (`showcase/sections/*.html`). |
| `agent/` | The AI worker (the Claude Code CLI, confined) and its egress proxy. Its own code is Node's standard library only. |
| `docker/`, `compose.yaml`, `mp` | The stack, and the one script that drives it. |

## Commands

Everything goes through `./mp` (`./mp help`); PHP and Composer exist only in containers.

- `./mp setup` installs or updates the stack (and restarts Horizon); `./mp up`, `down`, `build`,
  `ps`, `logs`; `./mp backup [FILE]`, `./mp restore FILE`; `./mp strava` writes the Strava
  application's id and secret into `secrets/strava.env` (asked for, or two lines of stdin).
- `./mp artisan …`, `./mp composer …`, `./mp psql`, `./mp sh [service]`, `./mp compose …`.
- `./mp test [--filter=Name]`: Pest in the app container against the `mp_test` database.
- Web: `./mp web-check` (typecheck). The lints and unit suites are npm scripts in `web/`: with
  Node 22 here `npm --prefix web run lint:i18n`, without it
  `./mp compose --profile tools run --rm --no-deps node npm run lint:i18n`.
- PHP formatting: `./mp sh`, then `vendor/bin/pint` (Laravel's default preset).
- Screens: `./mp shots <name> <route…>`. The worker: `./mp ai-test`, `./mp ai-smoke`,
  `./mp ai-netcheck`. The browser check: `./mp e2e`.

**Before a pull request:** `./mp test`, `vendor/bin/pint --test`, and in `web/` `typecheck`,
`lint:colors`, `lint:i18n`, every `test:*` script and `vite build`; `./mp ai-test` after a change
in `agent/`. CI (`.github/workflows/ci.yml`) runs the same on a fresh install, then
`./mp backup`, `./mp restore` and `./mp e2e`.

## Rules that bite

- **Every change is a pull request.** Work on a branch; never push to `main`, never force-push
  it. One topic per pull request, and a message that says why: `main` is what people install.
- **Touch only this stack.** `./mp` acts on the compose project named in `mp.env` and refuses
  another folder's. Never `docker volume prune` or `docker system prune`, and `./mp down -v` or
  `./mp restore` only when asked: the volumes are somebody's training history.
- **A running stack is live.** `api/` is mounted into the containers and opcache revalidates on
  every request, so a saved PHP file is served at once; `./mp web-build` replaces `web/dist`,
  which nginx serves. Horizon keeps code loaded: after changing anything a queued job runs,
  `./mp compose restart queue`.
- **Check a screen with a preview, never by deploying.** `./mp shots <name> <route…>` builds the
  working tree into `.preview/`, serves it at `http://<name>.localhost:8096/` against the real
  API, signs in a throwaway account filled with a synthetic season (`mp:demo-seed`), saves
  full-page PNGs at 390 and 1440 px in `.preview/shots/<name>/` and deletes the account. Read
  the PNGs. `./mp web-preview <name>` builds only; `--act <module.mjs>` taps and shoots again.
- **Settings and secrets.** `mp.env` is the stack's (name, address, ports; `mp.env.example`
  explains each key), `api/.env` the app's, `secrets/` the keys; `./mp` makes all three and
  replaces one only in `./mp restore --keys`, which keeps the old ones in `secrets/replaced-*`.
  None is committed, printed or copied into a test, and neither is a backup
  (`mp-backup-*.tar.gz`), which holds all three and the database. The Postgres superuser exists
  only in `secrets/postgres-admin.env`, which only the `postgres` container reads.
- **The app is not a database superuser.** It connects as `mp_app`, which owns the `public`
  schema in `mp` and `mp_test` and nothing else. A role, grant or extension goes in
  `docker/postgres/init/01-app-role.sh` (applied by `./mp db-roles`), never in a migration: a
  migration runs as the app and cannot do it.
- **A migration that has reached `main` is never edited, renamed or deleted.** A change to the
  schema is a new migration: installs out there have already run the old one and would never
  see the edit, and `./mp restore` refuses a backup whose migration names the code no longer
  has.
- **Every query is scoped to the signed-in user.** Owned models use `BelongsToUser`; with nobody
  in context the scope returns nothing. A new table with user data gets, in the same change: the
  scope, a policy, a `{table}_user_id_immutable` trigger (`…_lock_row_owners`), `user_id` in
  every unique key, an owner trigger on any link into a shared-or-owned table such as `foods`
  (`…_guard_cross_user_catalogue_links`), and a test that another user cannot read or change
  it. `SchemaCoverageTest` and `CrossUserIsolationTest` fail otherwise.
- **Never an Eloquent `upsert()` on an owned model with keys a client sent**: its
  `ON CONFLICT UPDATE` skips the scope and overwrites another user's row. New rows on a request
  path come from `create()` or a relation, never `insert()`; no `withoutGlobalScope` in `app/`.
- **Name every route.** `RequirePasswordChange` denies by default and allows by route name
  (`ALLOWED_ROUTES`); `SecurityHardeningTest` fails on a route without a name.
- **Security headers and the CSP** are the stack's own:
  `docker/nginx/snippets/security-headers.conf`, included from
  `docker/nginx/templates/default.conf.template`. After an edit under `docker/nginx/` run
  `./mp nginx-reload`, which tests the configuration before it reloads.
  `docker/reverse-proxy.example.conf` is only an example for a TLS proxy in front. The CSP
  is why `web/` has no inline script, no `eval`, no injected `<style>` and no other origin.
- **The AI worker is a confinement, not just a service** (`agent/`, the `agent` and `egress`
  services). Never give it a mount, a shell, a network, a capability, a tool, a settings source
  or an egress host it does not have, and never put a credential in its environment or a CLI
  child's: a run brings its own on fd 3. The model's only tools are the MCP tools in
  `App\Mcp\CoachServer`: they read the run's user's data, and a write is a proposal the user
  accepts. No test reaches Anthropic: `./mp ai-smoke` runs the real CLI against a mock. After
  any change there or a CLI upgrade, `./mp ai-netcheck` and `./mp ai-smoke discover` re-prove
  the network, the egress list and the managed-settings check.
- **No third party in the page.** No hosted font, script, image, tile, glyph or analytics. The
  map is the local archive at `GET /api/v1/tiles/basemap.pmtiles` (signed in only), styled in
  `web/src/lib/basemap.ts` from the theme's `.mp-map` classes. No service worker.
- **The look comes only from `theme/`.** Colour literals live only in `theme/src/tokens.css`;
  styling only in the theme's `mp-` classes; `web/src/components/ui/` are thin Vue wrappers
  around the markup in `theme/showcase/sections/`; charts use the presets in
  `theme/src/charts/`. Screens compose wrappers and own data, layout and copy, nothing else. A
  new look is a new variant in the theme first (CSS and a showcase partial), then
  `node scripts/showcase.mjs` and `node scripts/shoot.mjs` in `theme/`.
- **Both languages.** Every string goes through vue-i18n with `sr` and `en` filled
  (`lint:i18n`). Numbers and dates are formatted with `Intl` (`sr-Latn-RS`, `en-GB`) at render
  time only; a formatted number never goes back into data, a URL or a chart value.
  Addresses, file names, code, stored values and comments are English; Serbian lives in `sr.json`,
  `api/lang/sr` and the data people type.
- **Data principles.** Missing is not zero: `null` in the database and the API, a dash on
  screen, and never in a mean. SI units in the database. Dates are the user's local dates and
  weeks start on the user's `week_start`. Zones are explicit bounds per user, never percentages
  evaluated at read time. Thresholds and bands come from the API, never from a constant in
  `web/`. Activity data is stored as received (`storage/app/raw`) and everything derived is
  rebuilt from it (`mp:derive`), never downloaded again.
- **Contracts move together.** A field added to a payload class is added to its TypeScript
  mirror in `web/src/api/*/types.ts` and to a test in the same change. A create takes a
  `client_id` and is idempotent, an edit of a stale row answers 409, and offline writes go
  through the outbox (`web/src/lib/outbox.ts`).
- **Nothing personal is committed.** Tests, fixtures, seeders and screenshots are synthetic
  (`example.com` addresses, invented athletes). Before a commit read `git status --porcelain`:
  nothing from `mp.env`, `.env*`, `secrets/`, `api/storage/`, `.cache/` or `.preview/` is
  staged. Tests never touch real stores or third parties: `phpunit.xml` points the database and
  the file roots away, Strava and the AI have mocks.
- **Comments say what the code does and why.** No dates, names, host names or history of how it
  got there.
