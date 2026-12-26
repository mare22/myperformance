<div align="center">
  <img src="theme/brand/app-icon.svg" alt="MyPerformance logo" width="88">
  <h1>MyPerformance</h1>
  <p>
    <strong>A self-hosted training log, nutrition diary and AI coach for one athlete.</strong><br>
    Your Strava or Garmin activities, your food and your plan in one place, on your own machine,
    with a coach that reads your data and nothing else.
  </p>
  <p>
    <a href="https://github.com/mare22/myperformance/actions/workflows/ci.yml"><img src="https://github.com/mare22/myperformance/actions/workflows/ci.yml/badge.svg?branch=main" alt="CI status"></a>
    <a href="LICENSE"><img src="https://img.shields.io/badge/licence-MIT-C8F135" alt="Licence: MIT"></a>
  </p>
  <p>
    <a href="#install">Install</a> ·
    <a href="#screenshots">Screenshots</a> ·
    <a href="#connect-your-data">Connect your data</a> ·
    <a href="#how-it-is-built">How it is built</a> ·
    <a href="#contributing">Contributing</a>
  </p>
  <img src=".github/readme/hero.png" alt="The Today screen on a desktop, with readiness, this week's plan and today's session, and an activity with its map on a phone" width="100%">
</div>

## What it is

MyPerformance pulls your activities from Strava or Garmin, keeps your food diary, your training
plan and your morning check-ins next to them, and turns the lot into the few screens an athlete
opens every day:

| Screen | What you get |
| --- | --- |
| **Today** | Readiness from a one-minute morning check-in (sleep, HRV, resting heart rate, how you feel) against your own average, freshness from your training load, today's planned session, the week so far and what is still waiting to be written down. |
| **Training** | Every activity with its route on a map, splits, heart-rate and pace zones, effort and notes. A gym session is typed as one sentence on its activity, and the coach turns it into exercises and sets; each can be changed, added or removed there, and all of it written by hand. |
| **Statistics** | Running volume, training load (fitness, fatigue and form), time in zones, aerobic efficiency, strength and nutrition, over the weeks or months you pick. |
| **Records** | Best efforts from 400 m up, critical speed and a time prediction for your next race. |
| **Plan** | A training plan you write as a text file: weeks with a purpose and a load target, planned against done as plain counts, and a season view with your races. |
| **Nutrition** | A food diary with your own foods and recipes, a weekly meal plan with its shopping list, and a catalogue of about 8,000 foods to search (more with Open Food Facts and its barcodes). |
| **Coach** | A chat with Claude that reads your training, sleep, plan and food through read-only tools. It can ask you what it needs to know, draft a whole training plan and change it as you ask, and propose a change to your plan or meal plan; nothing changes until you accept it. |

The interface is built for a phone first and laid out again for a desktop, in Serbian (Latin) and
English.

### What it is not

- **Not a hosted service.** There is no cloud and no account with anybody. You run it, on a
  laptop, a home server or a small VPS.
- **Not multi-user.** One install is one athlete: one account, no sign-up page, no sharing, no
  feed.
- **No telemetry.** No analytics, no error reporting, and no font, script, map tile or image from
  a third party: the pages are served under `Content-Security-Policy: default-src 'self'`.
- **Nothing leaves your machine except what you connect:** Strava or Garmin when you link one,
  Anthropic when you give the coach a credential, the datasets you download (foods, the map),
  and Apple's push service if you turn notifications on.
- **Not medical advice.** It describes your training; it does not diagnose anything.

## Screenshots

All screens show a synthetic season, not a real person's data. The coach's reply is scripted:
nothing was sent to Anthropic for these pictures.

<table>
  <tr>
    <td align="center"><img src=".github/readme/phone-today.png" alt="Today on a phone: readiness, the check-in summary and today's planned session" width="250"></td>
    <td align="center"><img src=".github/readme/phone-activity.png" alt="A trail run on a phone: the route on the map, distance, pace, climb and heart rate" width="250"></td>
    <td align="center"><img src=".github/readme/phone-coach.png" alt="The coach on a phone: the answer to a question about moving a run, quoting the week's numbers, and a proposed plan change waiting to be accepted" width="250"></td>
  </tr>
  <tr>
    <td align="center"><sub>Today</sub></td>
    <td align="center"><sub>An activity</sub></td>
    <td align="center"><sub>The coach</sub></td>
  </tr>
  <tr>
    <td align="center"><img src=".github/readme/phone-nutrition.png" alt="The meal plan on a phone: the days of the week, calories against the day's target and the macros" width="250"></td>
    <td align="center"><img src=".github/readme/phone-plan.png" alt="The plan on a phone: today's session as planned and as run, the next one, and the week's days, done and still to come" width="250"></td>
    <td align="center"><img src=".github/readme/phone-records.png" alt="Records on a phone: personal bests from 400 m to 20 km and the history of the 5 km" width="250"></td>
  </tr>
  <tr>
    <td align="center"><sub>Nutrition</sub></td>
    <td align="center"><sub>The plan</sub></td>
    <td align="center"><sub>Records</sub></td>
  </tr>
</table>

<table>
  <tr>
    <td><img src=".github/readme/desktop-load.png" alt="Statistics on a desktop: fitness, fatigue and form over twelve weeks, with the daily load below" width="100%"></td>
    <td><img src=".github/readme/desktop-season.png" alt="The season on a desktop: the goal race with its predicted time and the weeks of the plan by block, kilometres planned and run" width="100%"></td>
  </tr>
  <tr>
    <td align="center"><sub>Training load</sub></td>
    <td align="center"><sub>The season</sub></td>
  </tr>
  <tr>
    <td><img src=".github/readme/desktop-activity.png" alt="An activity on a desktop: the route on the map, the headline figures, best efforts, the effort rating and heart rate by zone" width="100%"></td>
    <td><img src=".github/readme/desktop-zones.png" alt="Statistics on a desktop: weekly time in each heart-rate zone as stacked bars" width="100%"></td>
  </tr>
  <tr>
    <td align="center"><sub>An activity</sub></td>
    <td align="center"><sub>Time in zones</sub></td>
  </tr>
  <tr>
    <td><img src=".github/readme/desktop-gym.png" alt="A gym session on a desktop: the headline figures, its exercises with the trained muscle, the sets and the heaviest weight of each, and beside them the sets of the chosen one, with a medal on the record" width="100%"></td>
    <td><img src=".github/readme/desktop-strength.png" alt="Strength on a desktop: the muscles and the days since each was trained, the last gym session and the new records in a column, and beside it one exercise with its last sets, its records and its estimated maximum over six months" width="100%"></td>
  </tr>
  <tr>
    <td align="center"><sub>A gym session</sub></td>
    <td align="center"><sub>Strength</sub></td>
  </tr>
</table>

## Install

You need Docker with Compose 2.24 or newer, `git` and `bash`; PHP and Node run in containers. It
takes about 5 GB of disk and idles at about 350 MB of memory. It is tested on Linux x86-64 with
8 GB; macOS and Windows with WSL2 are not tested yet.

```bash
git clone https://github.com/mare22/myperformance.git
cd myperformance
./mp setup
```

Setup asks for a port and the address you will open the app at (Enter takes `8095` and
`http://localhost:8095`), builds the stack, then asks for your e-mail address, a language, a time
zone, a password and where your activities come from (Strava, Garmin, or Enter to decide later).
The first run takes five to ten minutes, most of it Docker building images. The install itself
needs no file edited by hand, and running setup again is safe: it does only what is still
missing.

Then open <http://localhost:8095>, or the address you gave (the app accepts a sign-in only
there), and sign in with your e-mail address and password. If you pressed Enter at the password
prompt, the one made for you is in `secrets/first-password.txt`. The first sign-in opens a short
setup: about you, heart-rate zones, a nutrition goal, where your activities come from, the AI
coach, and what the coach should know. Every step can be skipped, and all of it is in Settings
afterwards. The app starts empty: [load a demo season](#try-it-with-demo-data) or
[connect your data](#connect-your-data).

`./mp setup --help` lists the options.

## Try it with demo data

A synthetic athlete's six months around Lake Bled, in a throwaway account that is never yours:

```bash
./mp artisan mp:e2e-user create e2e-demo@example.com --setup --locale=en --password-file=storage/app/demo-password.txt
./mp artisan mp:demo-seed e2e-demo@example.com
./mp basemap --bbox 14.05,46.34,14.14,46.39
```

That gives you runs with their routes, gym sessions, a plan with a goal race, meals and check-ins,
and the map of the area. Sign out, then sign in as `e2e-demo@example.com` with the password in
`api/storage/app/demo-password.txt` (artisan works inside `api/`); the app asks you to choose a
new one. The coach does not answer a demo account. To remove it:

```bash
./mp artisan mp:e2e-user delete e2e-demo@example.com && rm api/storage/app/demo-password.txt
```

## Connect your data

The setup at the first sign-in asks for each of these; here is what stands behind them and where
they are afterwards.

### Strava

The app reaches Strava through an API application of your own:

1. Create an application at <https://www.strava.com/settings/api>. As its **Authorization Callback
   Domain** give the host of your address: `localhost` for a default install.
2. Run `./mp strava` and give it the Client ID and the Client Secret from the application's page.
3. In the app, open Settings → Strava and connect.

The first sync brings your history in, 25 activities every 15 minutes; after that new ones arrive
within the hour. At a [public https address](#on-a-server) a webhook brings them at once: set
`STRAVA_VERIFY_TOKEN` (any long random string) in `secrets/strava.env`, restart with
`./mp compose restart app queue scheduler`, run `./mp artisan mp:strava-webhook create`, then put
the id it prints in the file as `STRAVA_WEBHOOK_SUBSCRIPTION_ID` and restart again.

### Garmin

In the app, open Settings → Garmin: it links to where you make a Personal API key in Garmin
Connect and takes the key. Garmin support is experimental and brings activities only. One source
is active at a time: connecting Garmin disconnects Strava.

### The AI coach

The coach runs on your own Claude account. Under Settings → AI coach, paste either a token from
`claude setup-token`, run in [Claude Code](https://claude.com/claude-code) on your computer (a Pro
or Max plan, at no extra cost), or an Anthropic API key (pay per use; you can set a monthly budget
there).

### Your profile

The coach and the analytics depend on what the app knows about you. Fill in Settings → Profile and
zones and Settings → About me (free text the coach reads), add your race under Plan → Season → Add
a race, and import your plan under Plan → Import a plan, where a template explains the format.

Plans and meal plans are read by rules that know Serbian wording: of a session written in English
only the repetitions become workout steps (`Tempo: 3 × 12 min`), and a meal-plan row written as a
sentence is split on commas and the Serbian *i*, not on "and".

### The map

Routes are drawn on plain ground until you add the map of where you train:

```bash
./mp basemap --bbox 14.05,46.34,14.14,46.39    # west,south,east,north, in degrees
```

That cuts the box out of a [Protomaps](https://protomaps.com) build of OpenStreetMap and keeps it
on your disk; no tile server is contacted afterwards. The example is Lake Bled, where the demo
season runs.

### Packaged foods

Setup brings about 8,000 basic foods (USDA). For packaged products with barcodes from Open Food
Facts, first list the countries you shop in under `off.countries` in `api/config/catalogue.php`
(it ships with Serbia and five countries around it), then run:

```bash
./mp artisan mp:catalogue-off --download    # a 1.5 GB download, filtered as it arrives
```

### Notifications

A morning reminder to do the check-in, switched on under Settings → Notifications. For now it
reaches only Apple devices: an iPhone or iPad on iOS 18.4 or later with the app added to the Home
Screen, or Safari 18.5 on a Mac. It needs https, so [a server address](#on-a-server).

## On a server

The app listens on `127.0.0.1` over plain http, which suits the machine you sit at. To use it from
your phone, put it behind a reverse proxy that ends TLS and run setup again:

```bash
./mp setup --url https://app.example.com --proxy-network PROXY_NETWORK --trusted-proxy PROXY_IP
```

- `--url` is the public address; the app's links and cookies follow it, and Strava's callback
  domain has to be its host.
- `--proxy-network` is the Docker network your proxy is on (`docker network ls`).
- `--trusted-proxy` is the proxy's address on that network (`docker inspect` on the proxy).

For nginx, copy [`reverse-proxy.example.conf`](docker/reverse-proxy.example.conf) into the proxy
and change the host name and the ACME folder in it (and `mp-nginx`, if you gave setup `--name`).
It sets up TLS, HSTS and rate limits. Other proxies are untested: they must set `X-Forwarded-For`
themselves and must not buffer `/api/v1/ai/`, where the coach's answers stream. Then turn on
two-step verification in Settings.

On a home network, `./mp setup --bind 0.0.0.0 --url http://192.0.2.10:8095` lets other devices in
without a proxy, but your password then crosses the network unencrypted.

## Updating

```bash
./mp backup
git pull
./mp setup
```

Setup builds only what changed and runs any new migrations.

## Backup and restore

```bash
./mp backup
```

That writes one file, `mp-backup-mp-<date>-<time>.tar.gz`, in the repository folder
(`./mp backup /mnt/disk/` writes it there instead). It holds the database, the files the app
stored, and your settings and keys, among them the key your Strava and Claude tokens are encrypted
with: keep it as private as a password.

`./mp restore FILE` brings a backup back. It says what it will replace, asks first, and backs up
the install as it is now, so a restore can itself be undone. Restore only a file you made
yourself: its database is loaded with superuser rights.

To move to another machine, clone the repository there and restore into it without running setup;
restore builds and starts the stack itself:

```bash
git clone https://github.com/mare22/myperformance.git
cd myperformance
./mp restore /path/to/mp-backup-mp-20270131-221500.tar.gz
```

If the old machine's address or reverse proxy does not exist here, add `--local`: the app then
comes up at `http://localhost:<port>`, and `./mp setup --url …` moves it later. The map is not in
the backup; run your `./mp basemap` command again.

## Commands

Everything goes through `./mp`; `./mp help` lists it all.

| Command | What it does |
| --- | --- |
| `./mp setup` | Install, or bring the install up to date. |
| `./mp up`, `./mp down` | Start the stack; stop it. `./mp down -v` also deletes the database. |
| `./mp ps`, `./mp logs [-f] [service]` | What is running, and what it says. |
| `./mp artisan …`, `./mp psql` | `php artisan` in the app container; `psql` on the database. |
| `./mp sh [service]`, `./mp compose …` | A shell in a container; `docker compose` for this stack. |

The stack comes back with Docker after a reboot, unless you stopped it.

Forgot your password or lost your authenticator app? The first command writes a temporary
password to `api/storage/app/pw.txt`, the second turns two-step verification off:

```bash
./mp artisan mp:user-reset-password you@example.com --password-file=storage/app/pw.txt
./mp artisan mp:user-reset-2fa you@example.com
```

## How it is built

A Laravel 12 API (`api/`, PHP 8.4, PostgreSQL 16, Redis, Horizon), a Vue 3 single-page app
(`web/`, TypeScript, Vite), a design system of its own (`theme/`) and an AI worker (`agent/`,
Node and the Claude Code CLI). One Compose file, nine containers:

```mermaid
flowchart LR
    you(["Your browser"])
    sources(["Strava · Garmin"])
    anthropic(["api.anthropic.com"])

    subgraph front ["network: mp"]
        nginx["mp-nginx<br/>web app, security headers,<br/>the only published ports"]
        app["app<br/>Laravel API (php-fpm)"]
        queue["queue<br/>Horizon workers"]
        scheduler["scheduler"]
    end

    subgraph data ["network: mp-data · internal, no route out"]
        postgres[("postgres")]
        redis[("redis<br/>queues, cache")]
        sessions[("redis-sessions")]
    end

    subgraph ai ["the AI worker's networks · internal"]
        agent["agent<br/>Claude Code CLI<br/>no shell, no mounts, no credential"]
        egress["egress<br/>allow-list proxy"]
    end

    you -- "127.0.0.1:8095" --> nginx
    nginx -- "FastCGI" --> app
    app --> data
    queue --> data
    scheduler --> data
    queue -- "sync" --> sources
    queue -- "start a run,<br/>hand over the credential" --> agent
    agent -- "your data: MCP tools,<br/>one token per run" --> nginx
    agent --> egress
    egress -- "CONNECT<br/>api.anthropic.com:443<br/>and nothing else" --> anthropic
```

A language model that reads your health data and holds a credential is the part most worth
distrusting, so the coach runs in a container of its own. It has no shell, no volumes and a
read-only filesystem, and every built-in tool of the CLI is off. Your credential reaches it for
one run on a file descriptor, never in its environment, a file or a log. It reads your data only
through the app's MCP tools, with a token for that run and that account, and its one way out is a
proxy that allows `api.anthropic.com:443` and nothing else. `./mp ai-netcheck` checks that from
inside the worker.

## Development

The stack you installed is the development environment: `api/` is mounted, PHP is live on save.

```bash
./mp test                    # Pest, against a separate test database
./mp web-build               # typecheck, lint and build web/dist, which the stack serves at once
./mp shots <name> <route…>   # screenshots at 390 and 1440 px of a synthetic athlete (Node 22)
./mp e2e                     # the browser check, Playwright (Node 22)
./mp ai-test                 # the AI worker's unit tests
./mp ai-smoke                # a real run of the worker against a mock of Anthropic (Node 22)
./mp ai-netcheck             # what the worker can reach, checked from inside it (Node 22)
```

Those marked Node 22 need it on your machine. Format PHP with Pint: `./mp sh`, then
`vendor/bin/pint`.

## Contributing

Every change is a pull request, the maintainer's included. For anything large, open an issue
first.

- CI is green, and a change that adds behaviour adds its test.
- Data is synthetic: no real activity, name, e-mail address, token or location in code, tests,
  fixtures, screenshots or commit messages.
- Every string is in Serbian and English. If you do not speak Serbian, say so in the pull request.
- Anything on screen comes with screenshots at 390 and 1440 px (`./mp shots`, with `--locale en`
  for English).

[`CLAUDE.md`](CLAUDE.md) has the rules for changing the code and lists what a change must not
break.

## Security

[Report a vulnerability privately](https://github.com/mare22/myperformance/security/advisories/new)
on GitHub, not in a public issue.

## Licence and credits

[MIT](LICENSE). What it ships with or downloads keeps its own licence; [`NOTICE`](NOTICE) has them.

- Fonts: Inter, JetBrains Mono and Space Grotesk, SIL OFL 1.1. Icons:
  [Phosphor Icons](https://phosphoricons.com), MIT.
- Maps: [Protomaps](https://protomaps.com) basemaps of
  [OpenStreetMap](https://www.openstreetmap.org/copyright) data, © OpenStreetMap contributors, ODbL.
  The demo routes follow OpenStreetMap paths, with altitudes from NASA SRTM.
- Foods: [USDA FoodData Central](https://fdc.nal.usda.gov), public domain, and
  [Open Food Facts](https://world.openfoodfacts.org), ODbL. Exercises:
  [free-exercise-db](https://github.com/yuhonas/free-exercise-db), public domain.

Built with [Laravel](https://laravel.com), [Vue](https://vuejs.org),
[ECharts](https://echarts.apache.org), [MapLibre](https://maplibre.org) and
[Claude Code](https://claude.com/claude-code).
