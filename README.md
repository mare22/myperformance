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
    <a href="#quick-start">Quick start</a> ·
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
| **Training** | Every activity with its route on a map, splits, heart-rate and pace zones, effort and notes. Gym sessions set by set, typed in or parsed from one sentence. |
| **Statistics** | Running volume, training load (fitness, fatigue and form), time in zones, aerobic efficiency, strength and nutrition, over the weeks or months you pick. |
| **Records** | Best efforts from 400 m up, critical speed and a time prediction for your next race. |
| **Plan** | A training plan you write as a text file: weeks with a purpose and a load target, planned against done as plain counts, and a season view with your races. |
| **Nutrition** | A food diary with your own foods and recipes, a weekly meal plan with its shopping list, and a catalogue of about 8,000 foods to search (more with Open Food Facts and its barcodes). |
| **Coach** | A chat with Claude that reads your training, sleep, plan and food through read-only tools. It can propose a change to your plan or meal plan; nothing changes until you accept it. |

The interface is built for a phone first and laid out again for a desktop.

**Languages.** The interface is in Serbian (Latin) and English and follows the account's
language, and so does the demo season. Three things that work by fixed rules understand Serbian
wording only. A plan session's text becomes workout steps from the notation plans are written
in: the repetitions are read in either language when their length is written with `min`
(`Tempo: 3 × 12 min`), but the heart-rate target, the recoveries, the warm-up, the cool-down
and a steady run only from the Serbian words (`na pulsu 160–170, između 3 min lagano`), so a
session written in English shows fewer steps, or its name and text alone. A meal-plan row
written as a sentence is read into foods by splitting on commas and the Serbian *i* ("and") and
matching each food's own unit words, and the line the diary writes for a logged recipe is
Serbian (`2 porcije`).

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
</table>

## Contents

- [Requirements](#requirements)
- [Quick start](#quick-start)
- [Try it with demo data](#try-it-with-demo-data)
- [Connect your data](#connect-your-data): [Strava](#strava) · [Garmin](#garmin) ·
  [the AI coach](#the-ai-coach) · [the map](#the-map) · [foods](#the-food-catalogue) ·
  [notifications](#notifications)
- [Your profile](#your-profile)
- [Everyday commands](#everyday-commands)
- [Updating](#updating)
- [Backup and restore](#backup-and-restore)
- [Running it on a server](#running-it-on-a-server)
- [How it is built](#how-it-is-built)
- [Development](#development)
- [Contributing](#contributing)
- [Security](#security)
- [Licence and credits](#licence-and-credits)

## Requirements

| | What you need |
| --- | --- |
| **Docker** | Docker Engine with Compose v2, **2.24 or newer** (`docker compose version`). `./mp` uses `docker`, or `sudo -n docker` when your user is not in the `docker` group. |
| **Shell** | `bash` and `git`. Nothing else is installed on your machine: PHP, Composer and Node run in containers. |
| **Memory** | About 350 MB when idle. The containers are capped at 3.5 GB between them, and building the web app briefly uses one more, capped at 3 GB. It is tested on machines with 8 GB. |
| **Disk** | About 5 GB: 2 GB of images, 2 GB of Docker build cache, the rest packages. Your data and the map come on top. |
| **System** | Linux on x86-64 is what it is developed and tested on (CI installs it from scratch on Ubuntu on every change). macOS and Windows with WSL2 have **not been tested**; reports are welcome. |

Node 22 on your machine is needed only for some [development](#development) commands.

## Quick start

```bash
git clone https://github.com/mare22/myperformance.git
cd myperformance
./mp setup
```

`./mp setup` asks for a port (8095), the address you will open the app at
(`http://localhost:8095`), your e-mail address, the app's language, your time zone and a
password, then:

1. writes the stack's settings to `mp.env` and makes its secrets (`api/.env`, `secrets/`),
2. builds the images, installs the PHP packages and builds the web app,
3. starts the stack and waits until every container is healthy,
4. creates the database, the exercise catalogue (899 exercises) and the food catalogue
   (USDA FoodData Central, a 7 MB download),
5. creates your account, checks that the site answers and prints where to sign in.

The first run takes five to ten minutes, most of it Docker building images. Running it again is
safe and takes well under a minute: it does only what is still missing. `./mp setup --help`
lists the options; with `--yes --email you@example.com` it asks nothing and takes the language
and the time zone from your machine, unless you add `--locale en --timezone America/New_York`.

Then open **<http://localhost:8095>** and sign in. Use exactly the address you gave setup: the
app knows itself by it.

- **Your password** is the one you typed. If you pressed Enter instead, one was made for you and
  left in `secrets/first-password.txt`: change it under Settings, then delete the file.
- **Language and time zone.** Setup suggests English (Serbian on a machine set to Serbian) and
  your machine's time zone (UTC when it cannot tell), by its name in the
  [tz database](https://en.wikipedia.org/wiki/List_of_tz_database_time_zones). Days and weeks
  are counted in that zone. Both are changed in the app: open Settings (the gear next to your
  name on a desktop, your initials at the top of Today on a phone) → Language and time zone.
  A new time zone applies from then on; days already recorded keep their dates.
- **Two-step verification** is off until you turn it on under Settings → Two-step verification
  (any authenticator app, with recovery codes). Turn it on before you put the app on a network.
- **Locked out?** `./mp artisan mp:user-reset-password you@example.com --password-file=storage/app/new-password.txt`
  writes a temporary password to `api/storage/app/new-password.txt`, and
  `./mp artisan mp:user-reset-2fa you@example.com` turns two-step verification off.

A new install is empty. [Connect Strava or Garmin](#connect-your-data), or look around a
synthetic season first.

## Try it with demo data

The repository carries a synthetic athlete: six months of runs with GPS and heart rate around
Lake Bled, gym sessions, rides, a training plan with a goal race, meals and morning check-ins.
It fills a throwaway account (an address shaped `e2e-…@example.com`), never your own:

```bash
./mp artisan mp:e2e-user create e2e-demo@example.com --setup --locale=en --password-file=storage/app/demo-password.txt
./mp artisan mp:demo-seed e2e-demo@example.com
```

Sign out, then sign in as `e2e-demo@example.com` with the password in
`api/storage/app/demo-password.txt`; the app asks you to choose a new one. To see the routes on a
map, add the map of that area: `./mp basemap --bbox 14.05,46.34,14.14,46.39`. The coach does not
answer a throwaway account. When you are done:

```bash
./mp artisan mp:e2e-user delete e2e-demo@example.com
rm api/storage/app/demo-password.txt
```

## Connect your data

### Strava

MyPerformance talks to Strava as your own API application: your credentials, your rate limits.

1. Create an application at <https://www.strava.com/settings/api>. Set its **Authorization
   Callback Domain** to the host of your address (`localhost` for the default install); Strava
   sends you back to `/settings/strava/callback` there.
2. Put its id and secret in `secrets/strava.env`: uncomment `STRAVA_CLIENT_ID` and
   `STRAVA_CLIENT_SECRET`, and set `STRAVA_VERIFY_TOKEN` to any long random string.
3. Run `./mp compose restart app queue scheduler`.
4. In the app, open Settings → Strava (`/settings/strava`) and connect.

It asks Strava for read access only (`read,activity:read_all`) and never writes to your Strava
account. The first sync lists your whole history, then downloads details and GPS and heart-rate
streams in batches that stay inside Strava's rate limits, so a long history fills in over hours.
After that new activities arrive within the hour, or at once when you press *Sync now*.

A webhook brings a new activity in as soon as Strava has it, but Strava must be able to reach
your install, so it works only at a public https address: `./mp artisan mp:strava-webhook create`,
then put the id it prints in `secrets/strava.env` as `STRAVA_WEBHOOK_SUBSCRIPTION_ID` and restart
as in step 3.

### Garmin

**Experimental, and off by default.** It uses Garmin's Personal API key, which Garmin issues to
an individual for personal, non-commercial use: read-only, pulled on a schedule, activities only
(no sleep or other wellness data).

1. Add `MP_GARMIN_ENABLED=true` to `api/.env` and run `./mp compose restart app queue scheduler`.
2. In the app, open Settings → Garmin (`/settings/garmin`). It links to the page in Garmin Connect
   where you create a key; paste the key and say how long you made it valid for (30 days to a
   year).

The app reminds you before the key expires. One source is active at a time: switching from Strava
to Garmin disconnects Strava, keeps the activities you already have and imports new ones from
Garmin.

### The AI coach

The coach runs on **your own** Claude credential, entered under Settings → AI coach
(`/settings/ai`). There are two kinds:

| Credential | Where it comes from | What it costs |
| --- | --- | --- |
| **Claude subscription** (Pro or Max) | Run `claude setup-token` with [Claude Code](https://claude.com/claude-code) on your computer and paste the token | Nothing extra: it uses your plan's usage limits |
| **Anthropic API key** | <https://console.anthropic.com> | Pay per use. You set a monthly budget in the app, and no single run may spend more than 5 USD |

The credential is stored encrypted and is used by one thing only: the AI worker described under
[How it is built](#how-it-is-built).

A token from a Team or Enterprise organisation whose administrator pushes managed settings that
add something (hooks, environment variables, plugins) is refused on every run: the worker reads
the organisation's settings before each run and refuses what could reach around its confinement.
A personal subscription or an API key works.

What the coach can do:

- **Read** your profile, activities, load, zones, check-ins, plan, season, food diary and gym
  sessions, through 17 tools that answer for your account only.
- **Propose** a change to your training plan or meal plan. A proposal is a card in the chat; it
  changes nothing until you accept it.
- **Process** two things you ask for with a button: estimate the calories and macros of a meal
  you described or photographed, and turn a gym session written as one sentence into sets.

It cannot browse the web, run code or read files: the model has no tool but those. Limits: 30
chat messages and 120 processing runs an hour, a chat answer may take 30 steps or five minutes,
and two runs at a time.

### The map

Activity maps are drawn from a map file on your own disk; no tile server is ever contacted.
Until you add one, routes are drawn on plain ground. Cut out the area you train in:

```bash
./mp basemap --bbox 14.05,46.34,14.14,46.39    # west,south,east,north in degrees
```

This downloads only that box from a [Protomaps](https://protomaps.com) daily build of
OpenStreetMap into `api/storage/app/basemap/` and prints its size. The example is Lake Bled,
where the demo season runs. `--maxzoom` (15 by default: streets and paths) trades detail for
size, `./mp basemap` with no option shows what is installed, and `--from FILE` installs a
`.pmtiles` archive you already have. The map is served to you alone, after sign-in.

### The food catalogue

| Dataset | How | Size |
| --- | --- | --- |
| [USDA FoodData Central](https://fdc.nal.usda.gov) (public domain): about 8,000 basic foods, 1,145 of them with Serbian names | Imported by `./mp setup`. Again later: `./mp artisan mp:catalogue-usda --download` | 7 MB |
| [Open Food Facts](https://world.openfoodfacts.org) (ODbL): packaged products with barcodes | `./mp artisan mp:catalogue-off --download` | a 1.5 GB download, filtered as it streams |

The Open Food Facts import keeps the products sold in the countries listed under `off.countries`
in `api/config/catalogue.php`. The list ships with Serbia and five countries around it; edit it
for where you shop before you import. Your own foods always rank first in search.

### Notifications

One optional notification: a morning reminder to do the check-in, at the time you choose under
Settings → Notifications. It uses Declarative Web Push, which today means **Apple devices only**:
an iPhone or iPad on iOS 18.4 or later with the app added to the Home Screen, or Safari 18.5 on
a Mac. The phone must reach the app over https, so this needs
[a server address](#running-it-on-a-server). The signing key is `secrets/vapid-private.pem`;
keep it, because a new key silently ends every subscription.

## Your profile

Analytics are only as good as what the app knows about you. Four places hold it:

- **Settings → Profile and zones** (*Profil i zone*): sex, date of birth, height and weight;
  maximum, resting and threshold heart rate; threshold pace; heart-rate and pace zones as
  explicit bounds, dated, so a new set never rewrites old sessions; and the nutrition goal (your
  own numbers or an estimate from the profile). The app can suggest zones from your thresholds.
- **Settings → About me** (*O meni*): free text the coach reads before it answers. Injuries,
  what you are training for, what you do not eat.
- **Plan → Season → Add a race**: name, date, distance, climb, priority (A, B or C) and goal.
  The season gets a countdown and a time prediction, and the coach knows your goal.
- **Plan → Import a plan**: a training plan is a Markdown file, a header with its name and
  dates and one table per week. Download the template from that screen (it explains every
  column), write the plan, paste it or pick the file, press *Check* (it lists every error and
  warning with its line), then save. Importing a plan with the same name and start date updates
  it. A plan names its goal race by the tag shown in that race's edit sheet. From a terminal,
  with the file at `api/storage/app/plan.md`:
  `./mp artisan mp:plan-import you@example.com storage/app/plan.md --dry-run` checks it, and the
  same without `--dry-run` saves it.

## Everyday commands

Everything goes through `./mp`; `./mp help` lists it all.

| Command | What it does |
| --- | --- |
| `./mp setup` | Install, or bring an existing install up to date. Safe to repeat. |
| `./mp up` / `./mp down` | Start the stack and wait until it is healthy / stop it. Your data stays. |
| `./mp ps`, `./mp logs [-f] [service]` | What is running, and what it says. |
| `./mp artisan …` | Laravel's `php artisan` in the app container. |
| `./mp psql` | `psql` on the app's database. |
| `./mp sh [service]` | A shell in a container. |
| `./mp compose …` | `docker compose` with this stack's files and settings. |
| `./mp backup [FILE]` | Everything that is not in the repository, in one private file ([below](#backup-and-restore)). |
| `./mp restore FILE` | Bring a backup back, here or in a fresh clone; what is here is backed up first. |
| `./mp basemap …` | Install or inspect the map (above). |
| `./mp build` | Rebuild the images after a change under `docker/` or `agent/`. |
| `./mp nginx-reload` | Apply an edit under `docker/nginx/`: render, test, reload. |

> [!CAUTION]
> `./mp down -v` deletes the database along with the containers. Plain `./mp down` does not.

`./mp artisan mp:derive you@example.com` recomputes, in the terminal, the numbers of sessions
that miss them and the load curve, from the raw data the app stored (`--all` for every session).
It is also the way out after you emptied the queue yourself (`queue:clear`, `horizon:clear`): a
session whose job never started is not queued again for up to an hour, and this command does not
wait for that.

## Updating

```bash
git pull
./mp setup
```

`./mp setup` rebuilds what changed, installs new packages, rebuilds the web app, runs new
database migrations and restarts the background workers, which keep the old code loaded until
then. A worker finishes the job it has in hand first, and the jobs that wait stay queued for the
new workers. Take a [backup](#backup-and-restore) first.

## Backup and restore

```bash
./mp backup
```

This writes one file, `mp-backup-mp-<date>-<time>.tar.gz`, at the top of the repository folder,
wherever you typed the command (give a folder or a file name outside the repository to put it
elsewhere, such as `./mp backup /mnt/disk/`). The stack keeps running. The file holds everything
that is not in the repository and cannot be fetched again:

- the database, as a `pg_dump` taken from the running Postgres,
- the files the app stored under `api/storage/app`: raw activity data, photos,
- the settings and the keys: `mp.env`, `api/.env` and `secrets/`.

Two things are left out because a command fetches them again: the map (`./mp basemap`) and the
files the food catalogue was imported from (`mp:catalogue-usda --download`,
`mp:catalogue-off --download`; the foods themselves are in the database). The file can be read
only by you (mode 600), is never written over another one, and git ignores it. Keep it private:
`api/.env` holds the key your Strava tokens and your Claude credential are encrypted with, so a
database without it cannot use them, and with it the backup is as good as your passwords.

```bash
./mp restore mp-backup-mp-20270131-221500.tar.gz
```

Restore says what it is about to replace and asks before it does (`--yes` answers for a script).
Then, in this order:

1. It builds what `./mp setup` builds. Nothing of the install's data, settings or keys is
   touched yet.
2. It stops the app and its workers and writes a backup of the install as it is now,
   `mp-backup-mp-<date>-<time>-before-restore.tar.gz`, and says where. There is no switch to
   skip this; only an install whose database is empty has nothing to keep.
3. It replaces the whole database in one transaction. If the archive is damaged or a statement
   fails, the database is exactly as it was and the app starts again. Ctrl-C does not cut this
   one step off (what the step has to say is shown when it ends), and whether it went through
   is asked of the database itself, so a connection lost half-way cannot leave the message
   saying one thing and the database holding the other.
4. It starts the app on the restored database, runs any migration that is newer than the backup,
   checks that the site answers and moves the backup's files in under `api/storage/app`. They
   are unpacked under `.cache/` first, whole, which takes their size in free disk once more. If
   the app does not come up, the install is put back as it was from the backup of step 2, and
   the message says which of the two happened.
5. It empties the queue and the cache, which belonged to the database that went, and starts the
   background workers. Sessions are kept, so you stay signed in unless the keys changed.

A file that is on disk and not in the backup stays. Like `./mp setup`, backup and restore refuse
to run as root. One restore runs in a folder at a time: while it does, a second restore, a
backup and `./mp setup` there are turned away with nothing touched.

> [!WARNING]
> Restore only an archive you made yourself. Its database is loaded with the rights of the
> database's superuser, and its `api/.env` and `secrets/` become the install's.

Restore refuses, with nothing changed, a file that is not what `./mp backup` writes and a backup
whose database has run a migration the code in the folder does not have. That is a backup made
by a newer version of the app (run `git pull` first) or code that has since lost the migration
(check out the version the backup was made with; the message names its commit).

**On a new machine** the same command is the whole move: clone the repository and restore into
it, before any setup.

```bash
git clone https://github.com/mare22/myperformance.git
cd myperformance
./mp restore /path/to/mp-backup-mp-20270131-221500.tar.gz
```

It takes the settings and the keys from the backup, builds and starts the stack as `./mp setup`
does, and restores into it. The settings in the backup's `mp.env` are those of the old machine:
the name, the address and the ports, and on a server the address it listens on and the reverse
proxy's Docker network. The user the containers run as, the AI worker's networks and its share
of the CPUs, and whether the web app is built in a container are settled again for this machine.
Restore checks the rest before it writes anything and names what this machine cannot run: a
proxy network that does not exist here, an address the machine does not have, a port in use.
Then either make the machine fit (on a new server, start the reverse proxy first) or restore
with `--local`:

```bash
./mp restore --local /path/to/mp-backup-mp-20270131-221500.tar.gz
```

That keeps the name and the ports and sets the app up at `http://localhost:<port>`, on this
machine alone and without a reverse proxy. `./mp setup --url … --bind … --proxy-network …`
changes the address afterwards, as on any install.

**A backup of another install** has another encryption key, and a database next to the wrong
key cannot read its own tokens. Restore notices, changes nothing and says so. With `--keys` the
backup's `api/.env` and `secrets/` replace the install's once the backup's database is in, and
are swapped back if the app does not come up on them. The replaced ones are kept in
`secrets/replaced-<date>-<time>/` (as `api.env` and `secrets/`), beside the ones an earlier
restore kept, and the backup of step 2 is the way back to the whole install:
`./mp restore --keys` with that file.

## Running it on a server

The default install listens on `127.0.0.1` and speaks plain http, which is right for the machine
you sit at. To reach it from your phone, put it behind a reverse proxy that ends TLS. The stack
ships an overlay for an nginx proxy running in Docker on the same machine:

```bash
./mp setup --url https://app.example.com --proxy-network PROXY_NETWORK --trusted-proxy PROXY_ADDRESS
```

- `--url` is the public address. Everything follows from it: the host the app accepts, its
  links, and `Secure` `__Host-` cookies under https.
- `--proxy-network` is the name of the Docker network your proxy is on (`docker network ls`).
  The stack's nginx joins it (through `compose.proxy.yaml`) and answers there as `mp-nginx:80`.
- `--trusted-proxy` is your proxy's address on that network, the only peer whose
  `X-Forwarded-For` is believed; the sign-in throttle counts by the address it reports.
  `docker inspect <proxy container>` shows it under `Networks`.

[`docker/reverse-proxy/site.conf.example`](docker/reverse-proxy/site.conf.example) is a complete
site file for the proxy: TLS, HSTS, request rate limits (stricter on sign-in), a 12 MB upload
limit, and unbuffered streaming for the coach's answers. Only nginx has been tested. Another
proxy must pass everything to the stack, set `X-Forwarded-For` itself instead of passing a
client's along, and not buffer `/api/v1/ai/`.

What a self-hoster should know:

- **The stack refuses to start exposed in debug mode.** When other machines can reach it (an
  address other than this machine's, `MP_BIND` other than `127.x`, or a proxy overlay), `./mp`
  starts it only if `api/.env` says `APP_ENV=production` and `APP_DEBUG=false`, which is how
  setup writes it.
- **The security headers come from the stack itself** (`docker/nginx/snippets/`), the same on a
  laptop and behind a proxy: a strict Content-Security-Policy, `X-Frame-Options: DENY`,
  `nosniff`, a same-origin referrer policy. The proxy adds only HSTS.
- **Sign-in is rate limited** in the app (5 failed attempts a minute per address, 30 an hour per
  account) on top of whatever the proxy does. Turn two-step verification on.
- **Without a proxy on a home network**, `./mp setup --bind 0.0.0.0 --url http://192.0.2.10:8095`
  lets other devices in over plain http. Passwords then cross your network unencrypted; do this
  only on a network you trust, and not for notifications, which need https.
- **Only the stack's nginx publishes a port.** The database and Redis sit on a Docker network
  with no route out and no published port, and the app connects to Postgres as a role that owns
  its own schema and nothing else.
- Sessions last 90 days with "remember me" and 12 hours of inactivity without it. Changing your
  password signs every other device out.

## How it is built

A Laravel 12 API (`api/`, PHP 8.4, PostgreSQL 16, Redis, Horizon), a Vue 3 single-page app
(`web/`, TypeScript, Vite), a design system of its own (`theme/`), and an AI worker (`agent/`,
Node, no packages of its own). One Compose file, nine containers:

```mermaid
flowchart LR
    you(["Your browser"])
    sources(["Strava · Garmin"])
    anthropic(["api.anthropic.com"])

    subgraph front ["network: mp"]
        nginx["mp-nginx<br/>web app, security headers,<br/>the only published port"]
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

### The AI worker is a confinement

A language model that reads your health data and holds a credential is the part of this system
most worth distrusting, so the coach does not run inside the app. It runs in a separate
container built to have nothing worth taking and nowhere to send it:

- **No shell, no mounts, no tools.** The image holds Node and one pinned version of the Claude
  Code CLI; the shell and package manager are removed. The root filesystem is read-only, a run
  lives in memory, and the CLI starts with every built-in tool off (`--tools ""`), no settings
  files, and one permitted tool server: this app's.
- **A credential it never keeps.** Your token or key is stored encrypted by Laravel and handed to
  each run on a file descriptor. It is never in the worker's environment, a file, a command line
  or a log.
- **Your data by token, not by network.** The worker cannot reach the database, Redis or
  php-fpm: they are on networks it is not on. It reads your data only through the app's MCP
  endpoint, with a token that is valid for one run and one account for 15 minutes, and every
  tool is a query scoped to you.
- **One door out.** Its networks have no route to the internet. The only way out is a small
  proxy that allows `CONNECT api.anthropic.com:443` and refuses everything else, including
  addresses on your own network.
- **Proven, not promised.** `./mp ai-netcheck` checks from inside the worker that Anthropic is
  reachable and that nothing else is; `./mp ai-smoke security` runs hostile scenarios against a
  scripted mock. CI runs the first on every change. No test sends a byte to Anthropic.

Other choices worth knowing about: every row belongs to a user and every query is scoped to
them, with database triggers behind the code; activity data is stored as received and everything
derived from it can be rebuilt; a missing value is never shown as zero.

## Development

The stack you installed is the development environment: `api/` is mounted into the containers
and PHP changes are live on save.

| Command | What it does |
| --- | --- |
| `./mp test [pest args]` | The API's test suite (Pest, well over a thousand tests, a few minutes) against a separate test database. |
| `./mp web-check` | Typecheck the web app (`vue-tsc`). |
| `./mp web-build` | Typecheck, lint and build `web/` into `web/dist`, which the stack serves: this is a deploy. |
| `./mp web-preview <name>` | Build the working tree into `.preview/` and serve it at `http://<name>.localhost:8096/` against the real API, without touching the live build. |
| `./mp shots <name> <route…>` | Preview, then sign in a throwaway account with the demo season and save a full-page screenshot of every route at 390 and 1440 px in `.preview/shots/<name>/`. `--locale en` for English. |
| `./mp e2e` | The browser check (Playwright): sign-in, password change, two-step verification, language and time zone. |
| `./mp ai-test` | The AI worker's unit tests. No stack needed. |
| `./mp ai-smoke [scenario…]` | A real run of the worker against a scripted mock of Anthropic's API. `./mp ai-smoke list` names the scenarios. |
| `./mp ai-netcheck` | What the worker can reach, checked from inside it. |

`shots`, `e2e`, `ai-smoke` and `ai-netcheck` need Node 22 on your machine; the rest runs in
containers. `shots` and `e2e` also need an install that has its account: the throwaway they sign
in is deleted afterwards, and the first account of an install never is.

**PHP** is formatted with [Pint](https://laravel.com/docs/pint), Laravel's default preset:
`./mp sh` then `vendor/bin/pint` (CI runs `vendor/bin/pint --test`).

**The web app** has its own checks. `./mp web-build` runs the typecheck and both lints before
it builds. With Node 22 on your machine you can run each in `web/` after `npm ci`:
`npm run typecheck`, `npm run lint:colors` (no colour outside the theme), `npm run lint:i18n`
(every string in both languages) and the unit suites (`npm run test:outbox` and its siblings in
`package.json`).

**The look** lives in `theme/` and nowhere else: colours in `theme/src/tokens.css`, components as
`mp-` CSS classes, chart presets in `theme/src/charts/`. `web/src/components/ui/` are thin Vue
wrappers around that markup. A new look starts in the theme: in `theme/`,
`node scripts/showcase.mjs` builds a page of every component (`theme/dist/showcase.html`) and
`node scripts/shoot.mjs` screenshots it.

[`CLAUDE.md`](CLAUDE.md) is the short version of the rules for anyone, human or AI agent, who
changes the code.

## Contributing

Contributions are welcome. A few rules keep a one-maintainer project healthy:

1. **Every change is a pull request.** Nothing is pushed straight to `main`, by anyone. Open an
   issue first for anything large, so nobody builds what will not be merged.
2. **CI is green.** `./mp test`, the web checks and Pint pass, and a change that adds behaviour
   adds its test.
3. **Synthetic data only.** No real activity, name, e-mail address, token or location in code,
   tests, fixtures, screenshots or commit messages. `./mp shots` gives you a synthetic athlete.
4. **Both languages.** Every string a user reads goes through `vue-i18n`, filled in for Serbian
   (`sr`) and English (`en`). `npm run lint:i18n` checks it. If you do not speak Serbian, say so
   in the pull request and a maintainer will translate.

A good pull request says what changes and why, keeps to one thing, and for anything on screen
includes screenshots at 390 and 1440 px (`./mp shots`).

Some things a change must not break. Tests guard most of them:

- **Every query is scoped to the signed-in user.** A new table with user data gets the user
  scope, a policy, a `{table}_user_id_immutable` trigger, `user_id` in every unique key, an owner
  trigger on any link into a shared table, and a test that another user cannot read it.
- **Every route has a name.** The gate that makes a temporary password be replaced denies by
  default and allows by route name.
- **No third party in the page:** no hosted font, script, tile, image or analytics. The CSP
  enforces it.
- **The AI worker is never widened:** no new mount, network, capability, tool, settings source or
  egress host, and no credential in its environment.
- **SI units in the database**, formatted only when shown; dates are the user's local dates;
  zones are explicit bounds.
- **Missing is not zero.** An unlogged day, an unsynced watch and a real 0 are three different
  facts, in the database, the API and on screen.

## Security

Please report a vulnerability privately, through
[GitHub's private vulnerability reporting](https://github.com/mare22/myperformance/security/advisories/new)
(the repository's **Security** tab → **Report a vulnerability**), not in a public issue. You
will get an answer, and credit in the fix if you want it.

## Licence and credits

[MIT](LICENSE). The third-party data and assets it ships with or downloads keep their own
licences; [`NOTICE`](NOTICE) has the full list:

- Fonts: [Inter](https://github.com/rsms/inter),
  [JetBrains Mono](https://github.com/JetBrains/JetBrainsMono) and
  [Space Grotesk](https://github.com/floriankarsten/space-grotesk), SIL Open Font License 1.1.
- Icons: [Phosphor Icons](https://phosphoricons.com), MIT.
- Maps: [Protomaps](https://protomaps.com) basemaps of
  [OpenStreetMap](https://www.openstreetmap.org/copyright) data, © OpenStreetMap contributors,
  ODbL 1.0. The demo routes follow OpenStreetMap paths, with altitudes from NASA SRTM.
- Foods: [USDA FoodData Central](https://fdc.nal.usda.gov), public domain, and
  [Open Food Facts](https://world.openfoodfacts.org), ODbL 1.0.
- Exercises: [free-exercise-db](https://github.com/yuhonas/free-exercise-db), public domain.

Built with [Laravel](https://laravel.com), [Vue](https://vuejs.org),
[ECharts](https://echarts.apache.org), [MapLibre](https://maplibre.org) and
[Claude Code](https://claude.com/claude-code).
