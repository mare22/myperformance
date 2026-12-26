#!/usr/bin/env bash
# MyPerformance: the whole stack through one script. It needs Docker (with compose v2) and bash on
# this machine, nothing else. Start with:
#
#   ./mp setup              ask a few questions (or take flags), then build, start and fill the
#                           stack and say where to sign in. Safe to run again: it does only what
#                           is still missing. `./mp setup --help` lists the options.
#
# Running it:
#   ./mp up [svc...]        start, wait until healthy (it never builds: ./mp build, ./mp setup)
#   ./mp down               stop and remove the containers (volumes stay; `down -v` deletes the
#                           database with them)
#   ./mp build [svc...]     rebuild images (after a docker/ or agent/ change)
#   ./mp ps | logs [-f] [svc...]
#   ./mp artisan ...        php artisan in the app container    (./mp artisan migrate --force)
#   ./mp composer ...       composer in a one-off container      (./mp composer require foo/bar)
#   ./mp sh [svc]           a shell in a container (default app)
#   ./mp psql [args]        psql on the app database (-d mp_test for the tests')
#   ./mp db-roles           (re)apply the database roles: the app's own non-superuser role owns
#                           the schema (docker/postgres/init/01-app-role.sh; idempotent)
#   ./mp compose ...        docker compose with this stack's files and settings
#   ./mp backup [FILE]      everything that is not in the repository and cannot be fetched
#                           again, in one private archive: the database, mp.env, api/.env,
#                           secrets/ and the files the app stored (not the map, not the food
#                           catalogue's downloads). Without FILE: at the top of this folder, as
#                           mp-backup-<stack>-<date>-<time>.tar.gz
#   ./mp restore FILE [--yes] [--keys] [--local]
#                           bring back such an archive (one you made: its database is loaded
#                           with full rights). Into this install: what is here is backed up
#                           first, then the database is replaced whole, or not at all; if the
#                           app does not come up on it, the install is put back as it was. Into
#                           a fresh clone: it also does the setup. It asks first (--yes: do not
#                           ask). --keys: this install's api/.env and secrets/ make way for the
#                           archive's. --local: in a fresh clone, do not take the address and
#                           reverse proxy of the machine the backup was made on
#   ./mp nginx-reload       apply an edit of docker/nginx: render the template, nginx -t, reload
#   ./mp web-build          web/'s packages if needed, typecheck, lint and vite build into
#                           web/dist (that is a deploy: nginx serves it)
#   ./mp strava             Strava as the source of your activities: says where to create your
#                           Strava API application, asks for its Client ID and Client Secret,
#                           writes them to secrets/strava.env and restarts what reads it. Run
#                           again, it replaces them. Without a terminal it reads the two from two
#                           lines of standard input (printf '%s\n%s\n' ID SECRET | ./mp strava)
#   ./mp basemap --bbox W,S,E,N [--maxzoom 15] [--build YYYYMMDD]
#                           the map under activities: cut that box (degrees) out of a Protomaps
#                           daily build of OpenStreetMap into api/storage/app/basemap/
#                           (--bbox 14.05,46.34,14.14,46.39 is Lake Bled, where the synthetic
#                           season of ./mp shots runs)
#   ./mp basemap --from FILE   install a .pmtiles archive you already have; no option: what is there
#
# Developing (shots, e2e, ai-smoke and ai-netcheck also need Node 22 on this machine):
#   ./mp test [args]        Pest in the app container against the test database
#   ./mp web-check          vue-tsc only
#   ./mp web-preview <name> vite build of the working tree into .preview/builds/<name> (NOT a
#                           deploy), served with the real API at http://<name>.localhost:<preview port>/
#   ./mp shots <name> [opts] <route...>
#                           web-preview, then a throwaway account with a synthetic season signs in
#                           and every route is shot at 390 and 1440 px into .preview/shots/<name>/;
#                           the account is always deleted. Options: --no-build --no-seed
#                           --locale en --widths 390,1440 --wait <css> --timeout ms --days N
#                           --unsynced N (the last N days unsynced: the plan's unknown state)
#                           --act <module.mjs> (taps, opens sheets and shoots again on each route)
#   ./mp preview-clean [name]  delete a preview build and its shots (all of them without a name)
#   ./mp e2e [args]         Playwright against the stack's address with three throwaway accounts
#                           (two of them new to the first-run setup), always deleted
#   ./mp ai-smoke [scenario...|all|security|discover|up|down] [--mcp mock|laravel] [--keep] [--json]
#                           a real run of the AI worker (the pinned Claude Code CLI in the agent
#                           image) against the scripted mock of the Messages API: prints the events
#                           Laravel would receive and checks them. Never reaches Anthropic.
#                           `./mp ai-smoke list` names the scenarios. One at a time
#                           (.cache/ai-smoke.lock, shared with shots --act and e2e); `up` leaves
#                           the stack for 90 min at most.
#   ./mp ai-netcheck        from inside the AI worker: api.anthropic.com reachable through the
#                           egress proxy; every other host, the database, Redis, php-fpm and this
#                           machine refused
#   ./mp ai-test            the agent's unit tests (node --test, no stack needed)
#
# Settings: mp.env holds this stack's (its name, address, ports, ...; `./mp setup` writes it,
# mp.env.example explains each), api/.env the app's own. Two checkouts on one machine need two
# names: ./mp refuses to act on a stack that was started from another folder, and on the volumes
# of one this folder never started (`./mp up --adopt` takes those over).
set -euo pipefail

ORIGIN_DIR="$PWD"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
cd "$ROOT"

SETTINGS="$ROOT/mp.env"
STACK_ENV="$ROOT/.cache/stack.env"
# the pmtiles CLI that cuts a basemap out of a Protomaps build (./mp basemap)
PMTILES_IMAGE="protomaps/go-pmtiles:v1.31.2@sha256:06574f01f55a78f78f887bc7ebf729a5c093c0d6e17d9876300cfcb0758b59d3"
BASEMAP_BUILDS="https://build-metadata.protomaps.dev/builds.json"
BASEMAP_SOURCE="https://build.protomaps.com"
# Lake Bled: where the synthetic season of ./mp shots runs (api/database/seeders/DemoRoutes.php)
BASEMAP_EXAMPLE="14.05,46.34,14.14,46.39"

die() { echo "mp: $*" >&2; exit 1; }
step() { echo; echo "==> $*"; }

# -T when there is no terminal (agents, scripts), so exec/run do not fail on TTY allocation.
tty_flag() { if [ -t 0 ] && [ -t 1 ]; then echo ""; else echo "-T"; fi; }

# A path the user typed, made absolute against the folder they typed it in.
abs_path() { case "$1" in /*) echo "$1" ;; *) echo "$ORIGIN_DIR/$1" ;; esac; }

lower() { printf '%s' "$1" | tr '[:upper:]' '[:lower:]'; }

rand_hex() { openssl rand -hex "$1" 2>/dev/null || od -An -tx1 -N "$1" /dev/urandom | tr -d ' \n'; }
rand_base64() { openssl rand -base64 "$1" 2>/dev/null || head -c "$1" /dev/urandom | base64 | tr -d '\n'; }

# --- Settings (mp.env) --------------------------------------------------------------------------
# What differs between one stack and another. Read as plain KEY=value lines, never executed.
SETTING_KEYS="MP_NAME MP_URL MP_BIND MP_HTTP_PORT MP_PREVIEW_PORT MP_UID MP_GID MP_SUBNET MP_AGENT_CPUS MP_NODE MP_COMPOSE_FILES MP_PROXY_NETWORK MP_TRUSTED_PROXY MP_PREVIEW_PEERS MP_DOCKER"

# What the caller's environment says (setup's answers; MP_DOCKER for every command) is kept apart
# from what mp.env says, and none of it stays in the environment: compose would take a variable
# from there before the env file ./mp writes for it. Compose's own switches likewise.
for key in $SETTING_KEYS; do
  printf -v "ENV_$key" '%s' "${!key:-}"
  unset "$key"
  printf -v "$key" '%s' ''
done
unset key COMPOSE_PROFILES COMPOSE_FILE COMPOSE_PROJECT_NAME COMPOSE_ENV_FILES \
  MP_PUBLIC_ORIGIN MP_PUBLIC_NAME MP_PUBLIC_HOST MP_PUBLIC_PORT MP_PUBLIC_HTTPS MP_SESSION_COOKIE \
  MP_AGENT_SUBNET MP_AGENT_EGRESS_SUBNET MP_AGENT_CTL_SUBNET

# A rebuild that Docker answers from its cache gives the same image only without the provenance
# record BuildKit adds by default, which is new every time: with it, every `./mp setup` would
# recreate the containers of images that did not change. (`sudo` drops the variable: there a
# rebuild costs that recreate, nothing else.)
export BUILDX_NO_DEFAULT_ATTESTATIONS=1
# macOS tar writes a file's extended attributes as an extra ._<name> member, which the check of a
# backup (archive_check) refuses, so a backup made on a Mac could not be made or restored. This
# turns those members off; GNU tar ignores it.
export COPYFILE_DISABLE=1

is_setting() { case " $SETTING_KEYS " in *" $1 "*) return 0 ;; *) return 1 ;; esac; }

# Fills the MP_* variables from mp.env; 1 when there is no such file.
read_settings() {
  [ -f "$SETTINGS" ] || return 1
  local line key value
  while IFS= read -r line || [ -n "$line" ]; do
    line="${line%$'\r'}"
    case "$line" in '' | '#'*) continue ;; esac
    key="${line%%=*}"
    value="${line#*=}"
    is_setting "$key" || die "mp.env: '$key' is not a setting (./mp setup --help lists them)"
    case "$value" in
      \"*\") value="${value#\"}"; value="${value%\"}" ;;
      \'*\') value="${value#\'}"; value="${value%\'}" ;;
    esac
    printf -v "$key" '%s' "$value"
  done < "$SETTINGS"
}

matches() { [[ "$1" =~ $2 ]]; }

# MP_URL -> URL_SCHEME, URL_NAME (the host name), URL_PORT, URL_HOST (as a browser's Host header:
# the port only when it is not the scheme's own) and URL (normalised). scheme://host[:port] only.
parse_url() {
  local url rest
  url="$(lower "$1")"
  case "$url" in
    http://*) URL_SCHEME=http; rest="${url#http://}" ;;
    https://*) URL_SCHEME=https; rest="${url#https://}" ;;
    *) die "the address must start with http:// or https:// (got '$1')" ;;
  esac
  rest="${rest%/}"
  matches "$rest" '^[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:[0-9]{1,5})?$' \
    || die "the address must be scheme://host[:port], nothing after it (got '$1')"
  case "$rest" in
    *:*) URL_NAME="${rest%:*}"; URL_PORT="${rest##*:}" ;;
    *) URL_NAME="$rest"; if [ "$URL_SCHEME" = https ]; then URL_PORT=443; else URL_PORT=80; fi ;;
  esac
  if { [ "$URL_SCHEME" = https ] && [ "$URL_PORT" = 443 ]; } || { [ "$URL_SCHEME" = http ] && [ "$URL_PORT" = 80 ]; }; then
    URL_HOST="$URL_NAME"
  else
    URL_HOST="$URL_NAME:$URL_PORT"
  fi
  URL="$URL_SCHEME://$URL_HOST"
}

is_port() { matches "$1" '^[1-9][0-9]{0,4}$' && [ "$1" -le 65535 ]; }

# a.b.c.d, each 0-255 and written without leading zeros (arithmetic would read 010 as octal)
is_ipv4() {
  matches "$1" '^[0-9]{1,3}(\.[0-9]{1,3}){3}$' || return 1
  local part rest="$1."
  while [ -n "$rest" ]; do
    part="${rest%%.*}"
    rest="${rest#*.}"
    matches "$part" '^(0|[1-9][0-9]{0,2})$' || return 1
    [ "$part" -le 255 ] || return 1
  done
}

# is_cidr <value> [narrowest prefix allowed]: an address, or address/prefix up to /32
is_cidr() {
  local prefix
  case "$1" in
    */*)
      prefix="${1##*/}"
      is_ipv4 "${1%/*}" && matches "$prefix" '^(0|[1-9][0-9]?)$' && [ "$prefix" -ge "${2:-0}" ] && [ "$prefix" -le 32 ]
      ;;
    *) is_ipv4 "$1" ;;
  esac
}

# Defaults for what mp.env may leave out, then every value checked: they end up in compose and in
# nginx's configuration, so nothing but the expected shape passes.
check_settings() {
  MP_BIND="${MP_BIND:-127.0.0.1}"
  MP_AGENT_CPUS="${MP_AGENT_CPUS:-2}"
  MP_NODE="${MP_NODE:-container}"
  matches "$MP_NAME" '^[a-z][a-z0-9-]{0,30}$' || die "MP_NAME: lower-case letters, digits and dashes, starting with a letter (got '$MP_NAME')"
  parse_url "$MP_URL"
  MP_URL="$URL"
  is_ipv4 "$MP_BIND" || die "MP_BIND: an IPv4 address of this machine, 127.0.0.1 unless the app should be reachable from others (got '$MP_BIND')"
  is_port "$MP_HTTP_PORT" || die "MP_HTTP_PORT: a port number (got '$MP_HTTP_PORT')"
  is_port "$MP_PREVIEW_PORT" || die "MP_PREVIEW_PORT: a port number (got '$MP_PREVIEW_PORT')"
  [ "$MP_HTTP_PORT" != "$MP_PREVIEW_PORT" ] || die "MP_HTTP_PORT and MP_PREVIEW_PORT must differ"
  if ! matches "$MP_UID" '^(0|[1-9][0-9]{0,9})$' || ! matches "$MP_GID" '^(0|[1-9][0-9]{0,9})$'; then
    die "MP_UID and MP_GID: the numeric user and group that own this folder (got '$MP_UID' and '$MP_GID')"
  fi
  [ "$MP_UID" != 0 ] || die "MP_UID is 0: the PHP containers never run as root; use the user that owns this folder"
  is_ipv4 "$MP_SUBNET.0" || die "MP_SUBNET: the first three numbers of the AI worker's first /24, e.g. 10.0.250 (got '$MP_SUBNET')"
  [ "${MP_SUBNET##*.}" -le 253 ] || die "MP_SUBNET: three /24s in a row are taken from it, so its last number is 253 at most"
  matches "$MP_AGENT_CPUS" '^[0-9]+(\.[0-9]+)?$' || die "MP_AGENT_CPUS: a number of CPUs (got '$MP_AGENT_CPUS')"
  case "$MP_NODE" in container | host) ;; *) die "MP_NODE: container or host (got '$MP_NODE')" ;; esac
  matches "$MP_PROXY_NETWORK" '^([A-Za-z0-9][A-Za-z0-9_.-]*)?$' || die "MP_PROXY_NETWORK: a Docker network name (got '$MP_PROXY_NETWORK')"
  # Whoever this names is believed about every visitor's address, so it is one proxy or its
  # Docker network: nothing wider than a /16.
  [ -z "$MP_TRUSTED_PROXY" ] || is_cidr "$MP_TRUSTED_PROXY" 16 \
    || die "MP_TRUSTED_PROXY: the reverse proxy's IPv4 address, or its network as a CIDR of /16 or narrower (got '$MP_TRUSTED_PROXY')"
  matches "$MP_PREVIEW_PEERS" '^[0-9./ ]*$' || die "MP_PREVIEW_PEERS: IPv4 addresses or CIDRs, space separated (got '$MP_PREVIEW_PEERS')"
  local item
  for item in $MP_PREVIEW_PEERS; do
    is_cidr "$item" || die "MP_PREVIEW_PEERS: '$item' is not an IPv4 address or CIDR"
  done
  # names only (no path, nothing a shell would expand): the overlays that sit beside compose.yaml
  matches "$MP_COMPOSE_FILES" '^[A-Za-z0-9._ -]*$' || die "MP_COMPOSE_FILES: names of compose.*.yaml files in this folder, space separated (got '$MP_COMPOSE_FILES')"
  for item in $MP_COMPOSE_FILES; do
    if ! matches "$item" '^compose\.[A-Za-z0-9_-]+\.yaml$' || [ ! -f "$ROOT/$item" ]; then
      die "MP_COMPOSE_FILES: '$item' is not a compose.<name>.yaml file in this folder"
    fi
  done
}

# What compose and nginx need that follows from the settings: the address in pieces, the cookie
# name for its scheme, three /24s in a row for the AI worker. Written with the settings to
# .cache/stack.env, the env file every compose call gets (a file, not the environment: `sudo`
# would drop the environment).
write_stack_env() {
  local a b c https="" cookie="mp_session" tmp="$STACK_ENV.$$"
  IFS=. read -r a b c <<EOF
$MP_SUBNET
EOF
  if [ "$URL_SCHEME" = https ]; then https=on; cookie="__Host-mp_session"; fi
  mkdir -p "$ROOT/.cache"
  (
    umask 077
    cat > "$tmp" <<EOF
# Written by ./mp from mp.env on every run. Do not edit: change mp.env.
MP_NAME=$MP_NAME
MP_URL=$MP_URL
MP_BIND=$MP_BIND
MP_HTTP_PORT=$MP_HTTP_PORT
MP_PREVIEW_PORT=$MP_PREVIEW_PORT
MP_UID=$MP_UID
MP_GID=$MP_GID
MP_AGENT_CPUS=$MP_AGENT_CPUS
MP_PROXY_NETWORK=$MP_PROXY_NETWORK
MP_TRUSTED_PROXY=${MP_TRUSTED_PROXY:-127.0.0.1/32}
MP_PREVIEW_PEERS=$MP_PREVIEW_PEERS
MP_PUBLIC_ORIGIN=$URL
MP_PUBLIC_NAME=$URL_NAME
MP_PUBLIC_HOST=$URL_HOST
MP_PUBLIC_PORT=$URL_PORT
MP_PUBLIC_HTTPS=$https
MP_SESSION_COOKIE=$cookie
MP_AGENT_SUBNET=$a.$b.$c.0/24
MP_AGENT_EGRESS_SUBNET=$a.$b.$((c + 1)).0/24
MP_AGENT_CTL_SUBNET=$a.$b.$((c + 2)).0/24
EOF
  )
  mv -f "$tmp" "$STACK_ENV"
}

# --- Docker -------------------------------------------------------------------------------------
DOCKER=()
COMPOSE=()

# Plain `docker` when this user may talk to the daemon, `sudo -n docker` when only root may;
# MP_DOCKER (mp.env or the environment) names another command.
find_docker() {
  [ "${#DOCKER[@]}" -eq 0 ] || return 0
  local cmd="${MP_DOCKER:-$ENV_MP_DOCKER}"
  if [ -n "$cmd" ]; then
    read -r -a DOCKER <<< "$cmd"
  elif docker version > /dev/null 2>&1; then
    DOCKER=(docker)
  elif command -v sudo > /dev/null 2>&1 && sudo -n docker version > /dev/null 2>&1; then
    DOCKER=(sudo -n docker)
  elif command -v docker > /dev/null 2>&1; then
    die "docker is installed, but this user cannot reach it (is Docker running? on Linux: is the user in the docker group, or may it 'sudo -n docker'?)"
  else
    die "docker is not installed: https://docs.docker.com/get-docker/ (Docker Desktop on macOS and Windows/WSL2, Docker Engine with the compose plugin on Linux)"
  fi
  local version major minor
  version="$("${DOCKER[@]}" compose version --short 2> /dev/null)" || die "docker compose (v2) is missing: install the compose plugin"
  version="${version#v}"
  major="${version%%.*}"
  minor="${version#*.}"
  minor="${minor%%.*}"
  # compose.yaml uses what 2.24 brought (env_file entries with path and required)
  if matches "$major" '^[0-9]+$' && matches "$minor" '^[0-9]+$'; then
    if [ "$major" -lt 2 ] || { [ "$major" -eq 2 ] && [ "$minor" -lt 24 ]; }; then
      die "docker compose $version is too old: this needs 2.24 or newer (update Docker Desktop, or the docker-compose-plugin package)"
    fi
  fi
}

# Two checkouts, one name: the second would rebuild the first one's images, recreate its
# containers with its own files and run its code on the first one's database. So ./mp acts on a
# stack only from the folder that started it:
# - containers of that name made from another folder are never touched from here;
# - with no container left (after `down`), volumes of that name are used only by a folder that
#   started the stack before. A folder notes each name it starts in .cache/stacks, and one whose
#   containers are there to see needs no note; `--adopt` (up, setup) takes volumes over;
# - containers made from this folder under another name (MP_NAME changed while the stack ran)
#   are stopped first: two stacks would share api/ and secrets/.
STACKS="$ROOT/.cache/stacks"
ADOPT=0
GUARDED=0

# "project|folder it was started from|its compose files", for every compose project with containers
compose_projects() {
  "${DOCKER[@]}" ps -a --filter label=com.docker.compose.project \
    --format '{{.Label "com.docker.compose.project"}}|{{.Label "com.docker.compose.project.working_dir"}}|{{.Label "com.docker.compose.project.config_files"}}' | sort -u
}

# The stacks that have containers made from this folder's compose.yaml, space separated.
stacks_here() {
  local project dir files real found=""
  while IFS='|' read -r project dir files; do
    [ -n "$dir" ] || continue
    real="$(cd "$dir" 2> /dev/null && pwd -P || true)"
    [ "${real:-$dir}" = "$ROOT" ] || continue
    case ",$files," in *",$dir/compose.yaml,"*) found="$found $project" ;; esac
  done << EOF
$(compose_projects)
EOF
  echo "${found# }"
}

claimed() { [ -f "$STACKS" ] && grep -Fqx -- "$MP_NAME" "$STACKS"; }
claim() {
  if ! claimed; then
    mkdir -p "$ROOT/.cache"
    echo "$MP_NAME" >> "$STACKS"
  fi
}

guard() {
  [ "$GUARDED" = 0 ] || return 0
  local project dir files real here=0 other=""
  while IFS='|' read -r project dir files; do
    [ -n "$dir" ] || continue
    real="$(cd "$dir" 2> /dev/null && pwd -P || true)"
    real="${real:-$dir}"
    if [ "$project" = "$MP_NAME" ]; then
      if [ "$real" = "$ROOT" ]; then
        here=1
        continue
      fi
      cat >&2 << EOF
mp: a stack named "$MP_NAME" already runs on this machine from another folder:
      $dir
    This folder is $ROOT. Acting on it from here would rebuild its images and recreate its
    containers with this folder's code and settings, so nothing was done.
    - A second copy beside it: give this one its own name (MP_NAME in mp.env, or
      ./mp setup --name <other>, with its own ports).
    - The folder was moved: stop the old stack first (${DOCKER[*]} compose -p $MP_NAME down;
      volumes stay), then ./mp up --adopt here.
EOF
      exit 1
    elif [ "$real" = "$ROOT" ]; then
      case ",$files," in *",$dir/compose.yaml,"*) other="$other $project" ;; esac
    fi
  done << EOF
$(compose_projects)
EOF
  if [ -n "$other" ]; then
    cat >&2 << EOF
mp: mp.env names this stack "$MP_NAME", but this folder's containers run under another name:$other
    Both would work on the same api/ and secrets/, each with a database of its own, so nothing
    was done.
    - Set MP_NAME back to the name that runs, or
    - stop that one first (${DOCKER[*]} compose -p <name> down; its volumes stay), then ./mp up.
EOF
    exit 1
  fi
  if [ "$here" = 1 ]; then
    claim
  elif ! claimed; then
    local volumes
    volumes="$("${DOCKER[@]}" volume ls -q --filter "label=com.docker.compose.project=$MP_NAME" | tr '\n' ' ')"
    if [ -n "$volumes" ] && [ "$ADOPT" = 1 ]; then
      echo "mp: taking over the volumes of \"$MP_NAME\" (${volumes% }), as --adopt says" >&2
      claim
    elif [ -n "$volumes" ]; then
      cat >&2 << EOF
mp: volumes of a stack named "$MP_NAME" are on this machine:
      ${volumes% }
    and this folder ($ROOT) never started that stack. They hold another checkout's database
    (or this one's, if .cache/ was deleted since): starting here would run this folder's code
    on that data, and "down -v" would delete it. So nothing was done.
    - A second copy beside the other: give this one its own name (./mp setup --name <other>,
      with its own ports).
    - They are this folder's to use: ./mp up --adopt (or ./mp setup --adopt), once.
EOF
      exit 1
    fi
  fi
  GUARDED=1
}

# Everything a command that touches the stack needs: settings, the docker command, compose's
# arguments. Without mp.env there is no stack to act on.
STACK_READY=0

# No mp.env, yet containers made from this folder: the stack was started before ./mp kept its
# settings in a file. Nothing can be guessed (a default would bring it back up on another address
# or port, without its reverse proxy), so mp.env is written by hand first.
no_settings() {
  find_docker
  local here
  here="$(stacks_here)"
  [ -n "$here" ] || return 0
  cat >&2 << EOF
mp: this folder already runs a stack ($here), but has no mp.env, the file that says how it is
    started. Guessing would bring it back up with other settings, so nothing was done.
    Write mp.env by hand first: copy mp.env.example and set each value to what the running
    stack has:
      MP_NAME                        the name above (the prefix of its containers)
      MP_URL                         the address people open it at (APP_URL in api/.env)
      MP_BIND, MP_HTTP_PORT, MP_PREVIEW_PORT   ${DOCKER[*]} port <name>-nginx
      MP_UID, MP_GID                 ${DOCKER[*]} exec <name>-app id
      MP_SUBNET                      first three numbers of: ${DOCKER[*]} network inspect <name>-agent
      MP_COMPOSE_FILES, MP_PROXY_NETWORK, MP_TRUSTED_PROXY   when a reverse proxy is in front
    Then ./mp up.
EOF
  exit 1
}

stack() {
  [ "$STACK_READY" = 0 ] || return 0
  if ! read_settings; then
    no_settings
    die "no mp.env here yet: run ./mp setup first (it asks what it needs and writes it)"
  fi
  check_settings
  find_docker
  write_stack_env
  COMPOSE=(compose -p "$MP_NAME" --project-directory "$ROOT" --env-file "$ROOT/api/.env" --env-file "$STACK_ENV" -f "$ROOT/compose.yaml")
  local file
  for file in $MP_COMPOSE_FILES; do COMPOSE+=(-f "$ROOT/$file"); done
  STACK_READY=1
}

dc() {
  stack
  [ -f "$ROOT/api/.env" ] || die "api/.env is missing: ./mp setup makes it (with fresh secrets)"
  guard
  # without descriptor 8, on which a restore or a backup holds its lock (lock_now): a helper that
  # Docker starts and leaves running would hold the lock on with it
  "${DOCKER[@]}" "${COMPOSE[@]}" "$@" 8<&-
}

# One holder at a time: with_lock <file> <s|x> <command...>. flock(1) where there is one (shared
# and exclusive holders); elsewhere (macOS) a lock folder, exclusive whatever was asked.
with_lock() {
  local file="$1" mode="$2"
  shift 2
  mkdir -p "$(dirname "$file")"
  if command -v flock > /dev/null 2>&1; then
    if ! flock -n "-$mode" "$file" true; then echo "waiting for ${file#"$ROOT/"}: another ./mp command holds it ..." >&2; fi
    flock "-$mode" "$file" "$@"
    return
  fi
  local dir="$file.d" told=0 rc=0
  until mkdir "$dir" 2> /dev/null; do
    if [ -f "$dir/pid" ] && ! kill -0 "$(cat "$dir/pid" 2> /dev/null)" 2> /dev/null; then
      rm -rf "$dir" # its holder is gone
      continue
    fi
    if [ "$told" = 0 ]; then echo "waiting for ${file#"$ROOT/"}: another ./mp command holds it ..." >&2; told=1; fi
    sleep 1
  done
  echo "$$" > "$dir/pid"
  "$@" || rc=$?
  rm -rf "$dir"
  return "$rc"
}

# The lock <file> for this script itself, until it ends or gives it back: lock_now <file> <s|x>.
# Nobody waits: 1 when a holder that does not go with this one is there (two shared ones go
# together), and the caller says what is running. flock(1) on a descriptor this script keeps
# open, where there is one: its subshells hold the lock with it, so a step that outlives a killed
# script keeps it. Elsewhere (macOS) an entry under this script's number in a lock folder, which
# is passed over once that script is gone.
LOCK_ENTRY=""
lock_now() {
  local file="$1" mode="$2" other
  mkdir -p "$(dirname "$file")"
  if command -v flock > /dev/null 2>&1; then
    # opened for reading: a lock file another user made (root, in a setup with --uid) still serves
    [ -e "$file" ] || : > "$file"
    exec 8< "$file"
    if flock -n "-$mode" 8; then return 0; fi
    exec 8<&-
    return 1
  fi
  mkdir -p "$file.d"
  LOCK_ENTRY="$file.d/$mode.$$"
  : > "$LOCK_ENTRY"
  for other in "$file.d"/[sx].*; do
    if [ "$other" = "$LOCK_ENTRY" ] || [ ! -e "$other" ]; then continue; fi
    if ! kill -0 "${other##*.}" 2> /dev/null; then
      rm -f "$other" # its holder is gone
      continue
    fi
    case "$mode${other##*/}" in ss.*) continue ;; esac
    lock_release
    return 1
  done
}

lock_release() {
  if [ -n "$LOCK_ENTRY" ]; then
    rm -f "$LOCK_ENTRY"
    LOCK_ENTRY=""
  else
    exec 8<&-
  fi
}

# --- Files a stack needs before it starts -----------------------------------------------------------
# api/.env and the secrets, each made once with fresh random values and never overwritten or
# printed; and the folders compose bind-mounts (docker would create a missing one owned by root).
ensure_env() {
  # bind-mount sources must exist, or docker creates them owned by root
  mkdir -p web/dist api/storage/app/basemap .preview/builds .cache/ai-smoke/tls .cache/npm
  if [ ! -f api/.env ]; then
    echo "api/.env missing: generating it from api/.env.example with fresh secrets" >&2
    # line by line in the shell itself: a secret never becomes an argument of a command
    (
      umask 077
      key="base64:$(rand_base64 32)"
      db="$(rand_hex 24)"
      redis="$(rand_hex 24)"
      while IFS= read -r line || [ -n "$line" ]; do
        case "$line" in
          APP_KEY=*) line="APP_KEY=$key" ;;
          DB_PASSWORD=*) line="DB_PASSWORD=$db" ;;
          REDIS_PASSWORD=*) line="REDIS_PASSWORD=$redis" ;;
        esac
        printf '%s\n' "$line"
      done < api/.env.example > api/.env
    )
  fi
  (umask 077; mkdir -p secrets)
  # The Postgres superuser: only the postgres container and its init script read this
  # (compose.yaml), never the app. On an existing cluster, `./mp db-roles` sets the superuser's
  # password to it.
  if [ ! -f secrets/postgres-admin.env ]; then
    echo "secrets/postgres-admin.env missing: generating the Postgres superuser's password" >&2
    (umask 077; printf 'POSTGRES_USER=mp\nPOSTGRES_PASSWORD=%s\n' "$(rand_hex 24)" > secrets/postgres-admin.env)
  fi
  # The HMAC key Laravel signs its requests to the AI worker with (compose secret mp_agent_hmac).
  # 644 inside the 700 secrets/ folder: the containers' own users (the PHP one, 65531 in the
  # worker) read it through the bind mount, nobody else can.
  if [ ! -f secrets/ai-agent-hmac.key ]; then
    echo "secrets/ai-agent-hmac.key missing: generating the AI worker's HMAC key" >&2
    (umask 077; rand_hex 32 > secrets/ai-agent-hmac.key; echo >> secrets/ai-agent-hmac.key)
    chmod 644 secrets/ai-agent-hmac.key
  fi
  # ... and the smoke stack's own (the mock and the smoke worker; the queue signs a throwaway's
  # runs with it), so the test containers never hold the real worker's key
  if [ ! -f secrets/ai-agent-smoke-hmac.key ]; then
    echo "secrets/ai-agent-smoke-hmac.key missing: generating the smoke stack's HMAC key" >&2
    (umask 077; rand_hex 32 > secrets/ai-agent-smoke-hmac.key; echo >> secrets/ai-agent-smoke-hmac.key)
    chmod 644 secrets/ai-agent-smoke-hmac.key
  fi
  # The Strava API application's credentials: whoever runs the stack creates the application at
  # strava.com and gives its id and secret to ./mp strava, which writes them here. Empty means
  # "not configured". Mounted at /run/secrets/mp_strava in the PHP containers, which run as this
  # file's owner.
  if [ ! -f secrets/strava.env ]; then
    echo "secrets/strava.env missing: creating it empty (Strava stays not configured)" >&2
    (umask 077; printf '# STRAVA_CLIENT_ID=\n# STRAVA_CLIENT_SECRET=\n# STRAVA_VERIFY_TOKEN=\n# STRAVA_WEBHOOK_SUBSCRIPTION_ID=\n' > secrets/strava.env)
  fi
  # The VAPID key pair: the app's identity to every push service. Made once and never printed; a
  # new one silently invalidates every browser's subscription.
  if [ ! -s secrets/vapid-private.pem ]; then
    echo "secrets/vapid-private.pem missing: generating the Web Push (VAPID) key" >&2
    # this machine's openssl (either spelling of the curve), else Node in the tools container
    (
      umask 077
      openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256 -out secrets/vapid-private.pem 2> /dev/null || true
      [ -s secrets/vapid-private.pem ] \
        || openssl ecparam -name prime256v1 -genkey -noout 2> /dev/null | openssl pkcs8 -topk8 -nocrypt -out secrets/vapid-private.pem 2> /dev/null || true
      [ -s secrets/vapid-private.pem ] \
        || dc --profile tools run --rm --no-deps -T node node -e 'process.stdout.write(require("crypto").generateKeyPairSync("ec", { namedCurve: "prime256v1" }).privateKey.export({ type: "pkcs8", format: "pem" }))' > secrets/vapid-private.pem || true
    )
    [ -s secrets/vapid-private.pem ] || die "could not make the EC key for Web Push (neither openssl here nor Node in a container worked)"
  fi
  # Other users than this one read these: nginx (its configuration, the web build, the basemap,
  # the preview builds) and the image builds (docker/, agent/). A checkout made under a umask of
  # 077 hides them: nginx would start with no site at all. Nothing here is secret.
  local open="docker agent web/dist api/storage/app/basemap .preview/builds" hidden
  chmod a+rx .preview
  # shellcheck disable=SC2086
  hidden="$(find $open \( -type d ! -perm -005 \) -o \( -type f ! -perm -004 \) 2> /dev/null | head -n 1 || true)"
  if [ -n "$hidden" ]; then
    # shellcheck disable=SC2086
    chmod -R a+rX $open 2> /dev/null \
      || die "the containers cannot read $hidden (and more), and this user may not change that: sudo chmod -R a+rX $open"
  fi
}

# What api/.env (or another file written like it) gives Laravel for <KEY>: the last assignment,
# read as phpdotenv reads it (an optional "export", spaces around "=", quotes, a comment after an
# unquoted value). Status 1 when the key is not set at all.
env_value() {
  awk -v key="$1" -v quote="'" '
    {
      line = $0
      sub(/\r$/, "", line)
      sub(/^[ \t]+/, "", line)
      sub(/^export[ \t]+/, "", line)
      eq = index(line, "=")
      if (eq == 0) next
      name = substr(line, 1, eq - 1)
      sub(/[ \t]+$/, "", name)
      if (name != key) next
      value = substr(line, eq + 1)
      sub(/^[ \t]+/, "", value)
      first = substr(value, 1, 1)
      if (first == "\"" || first == quote) {
        value = substr(value, 2)
        end = index(value, first)
        if (end > 0) value = substr(value, 1, end - 1)
      } else {
        sub(/[ \t]+#.*$/, "", value)
        sub(/[ \t]+$/, "", value)
      }
      found = 1
      last = value
    }
    END { if (!found) exit 1; print last }' "${2:-api/.env}"
}

# Why other machines reach this stack; nothing when only this one does.
exposed() {
  case "$MP_BIND" in 127.*) ;; *) echo "MP_BIND is $MP_BIND"; return 0 ;; esac
  [ -z "$MP_COMPOSE_FILES" ] || { echo "it runs with $MP_COMPOSE_FILES"; return 0; }
  case "$URL_SCHEME://$URL_NAME" in
    http://localhost | http://127.0.0.1) ;;
    *) echo "its address is $MP_URL" ;;
  esac
}

# A stack other machines can reach never runs in Laravel's development modes: with APP_DEBUG on
# a failing request shows a stranger the code and its variables, and outside production packages
# open what they keep for developers (Horizon lets everyone past its sign-in gate under local).
# So there api/.env says exactly APP_ENV=production and APP_DEBUG=false, or leaves them out
# (those are config/app.php's defaults): one accepted spelling each, not a list of bad ones.
# ./mp setup writes them so; on a stack only this machine reaches they are yours to change.
check_modes() {
  [ -f api/.env ] || return 0
  local why value
  why="$(exposed)"
  [ -n "$why" ] || return 0
  if value="$(env_value APP_DEBUG)" && [ "$value" != false ]; then
    die "api/.env sets APP_DEBUG to '$value', and other machines reach this stack ($why): write APP_DEBUG=false"
  fi
  if value="$(env_value APP_ENV)" && [ "$value" != production ]; then
    die "api/.env sets APP_ENV to '$value', and other machines reach this stack ($why): write APP_ENV=production"
  fi
}

# nginx's configuration as it would be now, rendered and tested (nginx -t) in a throwaway container
# with the real one's image, mounts and settings (compose.yaml, nginx-check), before anything
# touches the one that runs: a setting or an edit nginx cannot read stops here.
nginx_check() {
  local out
  if ! out="$(dc --profile tools run --rm --no-deps -T nginx-check 2>&1)"; then
    echo "$out" >&2
    die "nginx would not start with this configuration (above; docker/nginx, mp.env), so nothing was changed"
  fi
}

# A new Redis volume is root's, not the user's Redis runs as here: the redis-init tool hands both
# volumes over. Run when a volume does not exist yet (or always, on `setup`); it changes nothing
# on volumes that are already right.
redis_volumes() {
  local volume fresh="${1:-}"
  for volume in redisdata redissessions; do
    "${DOCKER[@]}" volume inspect "${MP_NAME}_$volume" > /dev/null 2>&1 || fresh=1
  done
  if [ -n "$fresh" ]; then dc --profile tools run --rm --no-deps -T redis-init; fi
}

up() {
  if [ "${1:-}" = --adopt ]; then
    ADOPT=1
    shift
  fi
  stack
  guard
  ensure_env
  check_modes
  claim
  nginx_check
  redis_volumes
  dc up -d --wait "$@"
}

# `docker compose exec` skips the image's entrypoint, so set its umask (027) here as well.
artisan() { dc exec $(tty_flag) app sh -c 'umask 027; exec php artisan "$@"' artisan "$@"; }

# --- Node ---------------------------------------------------------------------------------------
# web/ is built with Node in a tools container (MP_NODE=container, the default: nothing to
# install) or with this machine's own Node (MP_NODE=host). npm keeps its cache in .cache/npm and
# Playwright its browser in web/node_modules, never under $HOME.
export npm_config_cache="$ROOT/.cache/npm"
export PLAYWRIGHT_BROWSERS_PATH=0

# A command in web/.
web_run() {
  stack
  if [ "$MP_NODE" = host ]; then
    command -v node > /dev/null 2>&1 || die "MP_NODE=host in mp.env, but there is no node on this machine"
    (cd web && "$@")
  else
    mkdir -p .cache/npm .preview/builds
    dc --profile tools run --rm --no-deps $(tty_flag) node "$@"
  fi
}

# npm ci when web/node_modules is missing, or was installed from another package-lock.json or by
# the other kind of Node (the host's and the container's native packages differ on macOS).
web_deps() {
  stack
  local want have
  want="$MP_NODE $(cksum < web/package-lock.json)"
  have="$(cat web/node_modules/.mp-deps 2> /dev/null || true)"
  [ "$want" != "$have" ] || return 0
  web_run npm ci --no-audit --no-fund
  echo "$want" > web/node_modules/.mp-deps
}

# shots, e2e, ai-smoke and ai-netcheck drive a browser or docker from Node on this machine.
host_node() {
  command -v node > /dev/null 2>&1 || die "'$1' needs Node 22 on this machine (the stack itself does not)"
}

playwright_browser() {
  [ -d web/node_modules/playwright-core/.local-browsers ] || npm --prefix web run e2e:install
}

# What the Node tools (agent/test/*-run.mjs) need to reach this stack: the docker command and
# compose's arguments, one per line.
export_stack() {
  stack
  guard
  MP_STACK_NAME="$MP_NAME"
  MP_DOCKER_ARGV="$(printf '%s\n' "${DOCKER[@]}")"
  MP_COMPOSE_ARGV="$(printf '%s\n' "${COMPOSE[@]}")"
  MP_SELF="$ROOT/mp"
  export MP_STACK_NAME MP_DOCKER_ARGV MP_COMPOSE_ARGV MP_SELF
}

# One user of the AI smoke stack at a time (its two containers have fixed names): `./mp ai-smoke`
# takes it exclusively (it recreates and removes both), `./mp shots --act` and `./mp e2e` share
# it (their throwaways' runs go to the smoke worker). Waits; says so first.
smoke_lock() {
  local mode="$1"
  shift
  with_lock "$ROOT/.cache/ai-smoke.lock" "$mode" "$@"
}

# One synthetic season at a time: each seed runs the whole derive in its own container.
demo_seed() {
  stack
  guard
  mkdir -p "$ROOT/.preview"
  with_lock "$ROOT/.preview/seed.lock" x "${DOCKER[@]}" "${COMPOSE[@]}" run --rm --no-deps -T app php artisan mp:demo-seed "$@"
}

# The Playwright check (web/e2e) needs an account without two-factor, and turns 2FA on for it, so
# each run makes a new one, and two more that have not been through the first-run setup (the
# check of that setup skips out of it with one and walks it to the end with the other, and either
# way finishes it): their passwords go to a 700 temp folder (never printed), and the accounts and
# the folder are deleted on exit, whatever happened.
# shots and e2e sign in a throwaway account and delete it afterwards. The first account of an
# install is never deleted (mp:e2e-user), so a throwaway must not become it.
needs_account() {
  [ "$(account_count)" != 0 ] \
    || die "$1: this install has no account yet, and the first account of an install is never deleted, so the throwaway this makes would stay. Make yours first: ./mp setup --email you@example.com"
}

e2e() {
  host_node e2e
  stack
  needs_account e2e
  web_deps
  playwright_browser
  local dir email first save
  dir="$(mktemp -d)"
  chmod 700 "$dir"
  email="e2e-$(date +%s)-$RANDOM@example.com"
  # two more throwaways, which have not been through the first-run setup: one for each walk of
  # web/e2e/onboarding.spec.ts (out of the setup at once, and through it to the end)
  first="e2e-first-$(date +%s)-$RANDOM@example.com"
  save="e2e-first-save-$(date +%s)-$RANDOM@example.com"
  # shellcheck disable=SC2064
  trap "dc exec -T app php artisan mp:e2e-user delete '$email' >/dev/null 2>&1 || true; dc exec -T app php artisan mp:e2e-user delete '$first' >/dev/null 2>&1 || true; dc exec -T app php artisan mp:e2e-user delete '$save' >/dev/null 2>&1 || true; rm -rf '$dir'" EXIT
  dc run --rm --no-deps -T -v "$dir:/e2e" app php artisan mp:e2e-user create "$email" --setup --password-file=/e2e/password.txt
  dc run --rm --no-deps -T -v "$dir:/e2e" app php artisan mp:e2e-user create "$first" --setup --first-run --password-file=/e2e/first-run.txt
  dc run --rm --no-deps -T -v "$dir:/e2e" app php artisan mp:e2e-user create "$save" --setup --first-run --password-file=/e2e/first-run-save.txt
  # failure artifacts can hold typed passwords: they stay in the temp folder and go with it
  smoke_lock s env E2E_BASE_URL="$MP_URL" E2E_EMAIL="$email" E2E_PASSWORD_FILE="$dir/password.txt" \
    E2E_FIRST_RUN_EMAIL="$first" E2E_FIRST_RUN_PASSWORD_FILE="$dir/first-run.txt" \
    E2E_FIRST_RUN_SAVE_EMAIL="$save" E2E_FIRST_RUN_SAVE_PASSWORD_FILE="$dir/first-run-save.txt" E2E_OUTPUT_DIR="$dir/results" \
    npm --prefix web run e2e -- "$@"
}

# --- The basemap --------------------------------------------------------------------------------
# The map under an activity's route is one PMTiles archive on this machine (Protomaps basemap, ©
# OpenStreetMap contributors, ODbL), never a third party's tile server: a tile request is a
# coordinate. Served to signed-in users from /api/v1/tiles/basemap.pmtiles (api/config/maps.php).
# Without one the app still works: a route is drawn on a plain ground.
basemap() {
  stack
  local dir="$ROOT/api/storage/app/basemap" bbox="" from="" maxzoom=15 build=""
  local file="$dir/basemap.pmtiles" tmp=".basemap.pmtiles.tmp"
  while [ "$#" -gt 0 ]; do
    case "$1" in
      --bbox) bbox="${2:-}"; shift ;;
      --from) from="$(abs_path "${2:-}")"; shift ;;
      --maxzoom) maxzoom="${2:-}"; shift ;;
      --build) build="${2:-}"; shift ;;
      *) die "basemap: unknown option $1 (./mp help)" ;;
    esac
    shift
  done
  mkdir -p "$dir"
  chmod a+rx "$dir"
  if [ -n "$from" ]; then
    [ -f "$from" ] || die "basemap: $from is not a file"
    cp "$from" "$dir/$tmp"
  elif [ -n "$bbox" ]; then
    local number='-?[0-9]+(\.[0-9]+)?'
    matches "$bbox" "^$number,$number,$number,$number\$" || die "basemap: --bbox is west,south,east,north in degrees, e.g. --bbox $BASEMAP_EXAMPLE"
    matches "$maxzoom" '^[0-9]{1,2}$' || die "basemap: --maxzoom is a zoom level (15 shows streets and paths)"
    if [ -z "$build" ]; then
      # the newest daily build, read by the app's own PHP image (nothing else to install)
      build="$(dc run --rm --no-deps -T app php -r '
        $builds = json_decode((string) @file_get_contents($argv[1]), true);
        $days = [];
        foreach (is_array($builds) ? $builds : [] as $b) {
            $key = (string) ($b["key"] ?? "");
            if (strlen($key) === 16 && ctype_digit(substr($key, 0, 8)) && substr($key, 8) === ".pmtiles") {
                $days[] = substr($key, 0, 8);
            }
        }
        echo $days === [] ? "" : max($days);' "$BASEMAP_BUILDS")"
      [ -n "$build" ] || die "basemap: could not read the list of builds at $BASEMAP_BUILDS (no network?); name one with --build YYYYMMDD"
    fi
    matches "$build" '^[0-9]{8}$' || die "basemap: --build is a date, YYYYMMDD"
    echo "basemap: cutting $bbox (zoom 0-$maxzoom) out of the Protomaps build of $build ..."
    rm -f "$dir/$tmp"
    # as this user (the folder is theirs), with no capability and a ceiling on its memory
    "${DOCKER[@]}" run --rm -u "$(id -u):$(id -g)" --cap-drop ALL --security-opt no-new-privileges \
      --memory 1g -v "$dir:/out" "$PMTILES_IMAGE" \
      extract "$BASEMAP_SOURCE/$build.pmtiles" "/out/$tmp" --bbox="$bbox" --maxzoom="$maxzoom"
  else
    if [ -f "$file" ]; then
      echo "basemap: $(du -h "$file" | cut -f1) in api/storage/app/basemap/basemap.pmtiles"
    else
      echo "basemap: none yet (routes are drawn on a plain ground). To add the map of where you train:"
      echo "  ./mp basemap --bbox <west,south,east,north>      e.g. --bbox $BASEMAP_EXAMPLE"
    fi
    return 0
  fi
  [ -s "$dir/$tmp" ] || die "basemap: nothing was written"
  # nginx's workers read it
  chmod 644 "$dir/$tmp"
  mv -f "$dir/$tmp" "$file"
  echo "basemap: installed ($(du -h "$file" | cut -f1)); open an activity with a route to see it"
}

# --- Previews: the working tree's web/ against the real API, without deploying ---------------
# The stack's nginx serves .preview/builds/<name>/ at http://<name>.localhost:<MP_PREVIEW_PORT>/
# (this machine only) and sends /api and /sanctum to the same php-fpm as the site, so cookies,
# CSRF and Sanctum work as they do there (docker/nginx/templates/default.conf.template,
# "Preview"). Several at once: one name each, one build folder each; nothing else is shared but
# the database.
preview_name() {
  matches "${1:-}" '^[a-z0-9]([a-z0-9-]{0,38}[a-z0-9])?$' \
    || { echo "preview name: lower-case letters, digits and dashes, e.g. activity-detail (got '${1:-}')" >&2; exit 2; }
}

# GET a path at an address and port of this machine with a Host header, and print the status
# code: bash's own /dev/tcp, so no curl is needed.
http_status() {
  local address="$1" port="$2" host="$3" path="$4" line=""
  exec 9<> "/dev/tcp/$address/$port" || return 1
  printf 'GET %s HTTP/1.0\r\nHost: %s\r\nConnection: close\r\n\r\n' "$path" "$host" >&9
  IFS= read -r line <&9 || true
  exec 9<&- 9>&-
  line="${line#HTTP/* }"
  echo "${line%% *}"
}

web_preview() {
  local name="${1:-}"
  preview_name "$name"
  stack
  web_deps
  local builds="$ROOT/.preview/builds"
  mkdir -p "$builds"
  chmod a+rx "$ROOT/.preview" "$builds"
  local out="$builds/$name" tmp=".$name.build.$$" old="$builds/.$name.old.$$"
  # vite build only (no typecheck: ./mp web-check does that); never into web/dist, the deploy
  if ! web_run npx vite build --outDir "../.preview/builds/$tmp" --emptyOutDir --logLevel warn; then
    rm -rf "${builds:?}/$tmp"
    echo "web-preview: the build failed (above); the previous preview, if any, is unchanged" >&2
    exit 1
  fi
  chmod -R a+rX "$builds/$tmp"
  # swap in place: nginx reads per request, so a request sees the old build or the new one
  if [ -d "$out" ]; then mv "$out" "$old"; fi
  mv "$builds/$tmp" "$out"
  rm -rf "$old"
  local code
  code="$(http_status 127.0.0.1 "$MP_PREVIEW_PORT" "$name.localhost:$MP_PREVIEW_PORT" / 2> /dev/null || true)"
  if [ "$code" != "200" ]; then
    echo "web-preview: built, but http://$name.localhost:$MP_PREVIEW_PORT/ answers '${code:-nothing}' (is the stack up? ./mp up)" >&2
    exit 1
  fi
  echo "preview: http://$name.localhost:$MP_PREVIEW_PORT/ (built from the working tree; .preview/builds/$name)"
}

preview_clean() {
  local name="${1:-}"
  if [ -n "$name" ]; then
    preview_name "$name"
    rm -rf "$ROOT/.preview/builds/$name" "$ROOT/.preview/shots/$name"
  else
    rm -rf "$ROOT/.preview/builds/"* "$ROOT/.preview/builds/".[!.]* "$ROOT/.preview/shots"
  fi
  echo "preview-clean: done"
}

# Screenshots of preview routes as a signed-in user with a synthetic season. Each run makes its
# own throwaway (e2e-shots-<name>-...@example.com: two-factor on, password and TOTP secret in a
# 700 temp folder, never printed), fills it with mp:demo-seed (the real import and derive, one
# seed at a time), signs in with Playwright and shoots; on exit, whatever happened, the account
# (rows and raw files) and the folder are deleted. Throwaways left by a killed run are pruned at
# the start of the next one (older than two hours).
shots() {
  host_node shots
  local name="${1:-}"
  shift || true
  preview_name "$name"
  stack
  local build=1 seed=1 days="" unsynced="" locale="" args=() routes=()
  while [ "$#" -gt 0 ]; do
    case "$1" in
      --no-build) build=0 ;;
      --no-seed) seed=0 ;;
      --days) days="$2"; shift ;;
      --unsynced) unsynced="$2"; shift ;;
      # the throwaway is made in that language, so the demo season is written in it too
      --locale) locale="$2"; args+=("$1" "$2"); shift ;;
      --widths | --wait | --timeout) args+=("$1" "$2"); shift ;;
      --act) args+=("$1" "$(abs_path "$2")"); shift ;;
      --*) echo "shots: unknown option $1" >&2; exit 2 ;;
      *) routes+=("$1") ;;
    esac
    shift
  done
  if [ "${#routes[@]}" -eq 0 ]; then routes=(/); fi
  needs_account shots
  if [ "$build" = 1 ] || [ ! -d "$ROOT/.preview/builds/$name" ]; then web_preview "$name"; fi
  web_deps
  playwright_browser

  dc exec -T app php artisan mp:e2e-user prune --older-than=120 > /dev/null || true
  local dir email
  dir="$(mktemp -d)"
  chmod 700 "$dir"
  email="e2e-shots-$name-$(date +%s)-$RANDOM@example.com"
  # shellcheck disable=SC2064
  trap "dc exec -T app php artisan mp:e2e-user delete '$email' >/dev/null 2>&1 || true; rm -rf '$dir'" EXIT
  trap 'exit 130' INT TERM
  dc run --rm --no-deps -T -v "$dir:/e2e" app php artisan mp:e2e-user create "$email" ${locale:+--locale="$locale"} \
    --password-file=/e2e/password.txt --totp-file=/e2e/totp.txt > /dev/null
  if [ "$seed" = 1 ]; then
    demo_seed "$email" ${days:+--days="$days"} ${unsynced:+--unsynced="$unsynced"}
  fi
  local shoot=(node web/scripts/shots.mjs --base "http://$name.localhost:$MP_PREVIEW_PORT" --email "$email" --secrets "$dir"
    --out "$ROOT/.preview/shots/$name" ${args[@]+"${args[@]}"} -- "${routes[@]}")
  # an act may start AI runs (a throwaway's go to the smoke worker): never while ai-smoke rebuilds it
  case " ${args[*]-} " in
    *" --act "*) smoke_lock s "${shoot[@]}" ;;
    *) "${shoot[@]}" ;;
  esac
}

# --- Backup and restore -------------------------------------------------------------------------
# One archive holds everything that is not in the repository and cannot be fetched again: the
# database (pg_dump's own format), mp.env, api/.env, secrets/ and what the app stored under
# api/storage/app (raw activity data, photos). Left out are the map, which ./mp basemap cuts
# again, and the files the food catalogue was imported from, which mp:catalogue-usda and
# mp:catalogue-off download again (the foods themselves are in the database). The archive is as
# good as the passwords (api/.env holds the key the stored Strava tokens and the Claude
# credential are encrypted with), so it is written for this user alone and nothing of it is ever
# printed. Restoring one runs its SQL as the database's superuser: bring back only an archive
# you made.
BACKUP_FORMAT=1
BACKUP_META="mp-backup" # the folder in the archive with the dump and the notes that say what it is
BACKUP_TMP=""           # backup's work folder
BACKUP_PART=""          # the archive while it is written
BACKUP_HOLD=""          # its name, held by an empty file until the archive is whole
RESTORE_TMP=""          # restore's work folder
# Held by a restore for itself alone and by a backup with other backups, each for its whole run;
# setup looks at it. Half-way through a restore the database, the keys and the files are not one
# install's: a backup would archive the mix, a setup would start the app on it, and a second
# restore would take away the fence the first one's answer depends on (restore_fence). ./mp
# strava holds it as a backup does, while it replaces secrets/strava.env and restarts what reads
# the file: a restore swaps secrets/ and has the app stopped.
RESTORE_ALONE="$ROOT/.cache/restore.lock"

backup_cleanup() {
  [ -z "$BACKUP_TMP" ] || rm -rf "$BACKUP_TMP"
  [ -z "$BACKUP_PART" ] || rm -f "$BACKUP_PART"
  # the name was only held: an empty file there is this run's own
  if [ -n "$BACKUP_HOLD" ] && [ -f "$BACKUP_HOLD" ] && [ ! -s "$BACKUP_HOLD" ]; then rm -f "$BACKUP_HOLD"; fi
}

# The work folder goes, unless it still holds the keys this install had before a restore swapped
# them (a restore that was cut off before the swap was either undone or settled): those are
# never removed by a cleanup.
restore_cleanup() {
  backup_cleanup
  lock_release
  [ -n "$RESTORE_TMP" ] || return 0
  if [ -e "$RESTORE_TMP/before" ] && [ ! -e "$RESTORE_TMP/settled" ]; then
    rm -rf "$RESTORE_TMP/app"
    echo "mp: the api/.env and secrets/ this install had are in ${RESTORE_TMP#"$ROOT/"}/before/" >&2
  else
    rm -rf "$RESTORE_TMP"
  fi
}

# What backup and restore write is the folder's owner's: root is turned away where setup turns
# it away (it goes on only when told which user the containers run as).
not_root() {
  [ "$(id -u)" != 0 ] || [ -n "$ENV_MP_UID" ] \
    || die "$1: run it as the user that owns this folder, not as root (what it writes would be root's)"
}

# "$@" in a shell of its own, so that a step that gives up (die) ends only itself; ATTEMPT is how
# it ended. Always called as a plain command: after `if`, `!`, `&&` or `||` bash would not stop
# at a failing command inside it either.
ATTEMPT=0
attempt() {
  set +e
  (
    set -e
    INTERRUPT='-' # a shell of its own starts without its parent's traps
    "$@"
  )
  ATTEMPT=$?
  set -e
}

# What Ctrl-C or a kill of this script does where a step can be cut off: `-` ends the shell, as
# anywhere; restore sets a line to say instead, and goes on to answer for the step that was cut.
INTERRUPT='-'
on_interrupt() {
  INTERRUPT="$1"
  # shellcheck disable=SC2064
  trap "$1" INT TERM
}

# "$@" where neither Ctrl-C nor a kill of this script reaches it: in a process group of its own
# (the terminal sends Ctrl-C to the group in front, which this script stays in), while this script
# answers with one line and waits on. UNBROKEN is how it ended. For the one step that must not be
# left half-told: a database client that is cut off after it has sent everything is still obeyed.
#
# A group that is not in front is stopped by the terminal when it reads from it, and when it
# writes to it where the terminal is set so (stty tostop); a stopped step would never end, and
# nothing could end it. So it reads nothing, ignores the terminal's stop signals, and what it
# says goes to a file that is shown when it has ended: sudo, where docker is `sudo -n docker`,
# takes those signals up again and would be caught writing.
UNBROKEN=0
unbroken() {
  local pid result="$RESTORE_TMP/unbroken" said="$RESTORE_TMP/said"
  # (nothing but the step itself is a process here: one of this script's own would be cut off by
  # Ctrl-C, and end the script with it)
  : > "$result"
  trap 'echo "mp: the database is being replaced, and that is never left half-way: wait" >&2' INT TERM
  set -m
  (
    set +m
    trap '' INT TERM TSTP TTIN TTOU
    set +e
    (
      set -e
      "$@"
    )
    echo "$?" > "$result"
  ) < /dev/null > "$said" 2>&1 &
  pid=$!
  set +m
  # an interrupt ends the wait, not what is waited for
  while kill -0 "$pid" 2> /dev/null; do wait "$pid" 2> /dev/null || true; done
  # shellcheck disable=SC2064
  trap "$INTERRUPT" INT TERM
  cat "$said" >&2 || true
  UNBROKEN=1
  if [ -s "$result" ]; then IFS= read -r UNBROKEN < "$result" || true; fi
}

# Dies unless the archive holds what ./mp backup writes and nothing else: the notes, the dump,
# the settings, the keys and the app's files, each a plain file or folder under its own name
# inside this folder (a link could point anywhere).
archive_check() {
  local file="$1" why
  why="$(
    set +e
    tar -tzf "$file" 2> /dev/null | awk -v meta="$BACKUP_META" '
      function bad(reason) { print reason " (" $0 ")"; failed = 1; exit }
      /^\// || /(^|\/)\.\.(\/|$)/ { bad("a path that leads out of the folder") }
      $0 == meta "/info" { info = 1; next }
      $0 == meta "/migrations" { migrations = 1; next }
      $0 == meta "/db.dump" { dump = 1; next }
      $0 == "mp.env" || $0 == "api/.env" { next }
      index($0, "secrets/") == 1 || index($0, "api/storage/app/") == 1 { next }
      { bad("a file ./mp backup does not write") }
      END {
        if (failed) exit 2
        if (!info || !migrations || !dump) print "no " meta "/info, " meta "/migrations and " meta "/db.dump in it"
      }'
    status=("${PIPESTATUS[@]}")
    # tar stopped by itself, not because awk had seen enough
    if [ "${status[1]}" = 0 ] && [ "${status[0]}" != 0 ]; then echo "tar cannot read it to its end as a gzipped archive"; fi
  )"
  why="${why##*$'\n'}"
  if [ -z "$why" ]; then
    # the long listing begins every line with the member's kind: - a file, d a folder
    why="$(tar -tvzf "$file" 2> /dev/null | awk 'substr($0, 1, 1) !~ /^[-d]$/ { print "a member that is neither a file nor a folder (a link, or a device)"; exit }' || true)"
  fi
  [ -z "$why" ] || die "$file is not an archive ./mp backup made: $why"
}

# Writes the archive <file>: a name nothing has yet, in a folder that exists. The caller has set
# the trap that clears up (backup_cleanup) and says where the archive is.
backup_write() {
  local out="$1" rc=0 commit="" folder
  folder="$(dirname "$out")"
  [ -n "$(dc ps -q --status running postgres)" ] \
    || die "backup: the stack is not running, and the database is copied out of the running Postgres: ./mp up"
  # The name is taken before anything is written, by an empty file that is made only if nothing
  # has the name (a link that leads nowhere included). The archive grows beside it under a name
  # of its own and takes its place when it is whole.
  if ! (umask 077; set -o noclobber; : > "$out") 2> /dev/null; then
    if [ -e "$out" ] || [ -L "$out" ]; then die "backup: $out exists already, and a backup is never written over another file"; fi
    die "backup: $out cannot be written (is the folder $folder this user's to write in?)"
  fi
  BACKUP_HOLD="$out"
  # .mp-backup.*: ignored by git like the archive itself, should one be left behind by a kill
  BACKUP_PART="$(umask 077; mktemp "$folder/.mp-backup.XXXXXX")" || die "backup: nothing can be written in $folder"
  BACKUP_TMP="$ROOT/.cache/backup.$$"
  rm -rf "$BACKUP_TMP"
  (umask 077; mkdir -p "$BACKUP_TMP/$BACKUP_META")

  step "The database"
  # to a file first (tar writes a member's size before its bytes), in a folder of its own
  # (without what a restore that was killed may have left beside the app's schema: restore_fence)
  (umask 077; dc exec -T postgres sh -c 'exec pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" --format=custom --exclude-schema="mp_restore_*"' > "$BACKUP_TMP/$BACKUP_META/db.dump" < /dev/null)
  # The migrations the dump holds, read back out of the dump itself: restore compares them with
  # the code it is run from before it touches anything.
  (
    umask 077
    dc exec -T postgres pg_restore --data-only --table=migrations -f - < "$BACKUP_TMP/$BACKUP_META/db.dump" \
      | awk -F '\t' 'rows && $0 == "\\." { rows = 0 } rows { print $2 } /^COPY public\.migrations / { rows = 1 }' > "$BACKUP_TMP/$BACKUP_META/migrations"
  ) || die "backup: the dump could not be read back (above), so no archive was kept"
  echo "dumped ($(du -h "$BACKUP_TMP/$BACKUP_META/db.dump" | cut -f1))"
  if command -v git > /dev/null 2>&1; then commit="$(git rev-parse --short HEAD 2> /dev/null || true)"; fi
  printf 'format=%s\ncreated=%s\nstack=%s\ncommit=%s\n' "$BACKUP_FORMAT" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$MP_NAME" "$commit" > "$BACKUP_TMP/$BACKUP_META/info"

  step "Settings, keys and files"
  # straight from disk into the archive, which only this user can read from its first byte on
  (
    umask 077
    tar -czf "$BACKUP_PART" --exclude=api/storage/app/basemap \
      --exclude='api/storage/app/catalogue/usda/*.zip' --exclude='api/storage/app/catalogue/off/off-region-*.gz' \
      --exclude='api/storage/app/catalogue/off/*.part' \
      -C "$BACKUP_TMP" "$BACKUP_META/info" "$BACKUP_META/migrations" -C "$ROOT" mp.env api/.env secrets \
      -C "$BACKUP_TMP" "$BACKUP_META/db.dump" -C "$ROOT" api/storage/app
  ) || rc=$?
  # GNU tar's 1: a file changed while it was read (the app is running), and the archive is whole
  if [ "$rc" = 1 ] && tar --version 2> /dev/null | grep -q 'GNU tar'; then
    echo "a file changed while it was being read (the app is running): the archive holds it as it was then"
  elif [ "$rc" != 0 ]; then
    die "backup: tar could not read everything (above), so no archive was kept. Run it as the user that owns this folder."
  fi
  archive_check "$BACKUP_PART"
  chmod 600 "$BACKUP_PART"
  # still the empty file this run made: nothing else took the name meanwhile
  if [ ! -f "$out" ] || [ -L "$out" ] || [ -s "$out" ]; then die "backup: $out was changed by something else while the archive was written, so it was left alone"; fi
  mv -f "$BACKUP_PART" "$out"
  BACKUP_PART=""
  BACKUP_HOLD=""
  rm -rf "$BACKUP_TMP"
  BACKUP_TMP=""
  echo "mp.env, api/.env, secrets/ and api/storage/app (without the map and the food catalogue's downloaded files: both are fetched again)"
}

backup() {
  local out="" folder
  while [ "$#" -gt 0 ]; do
    case "$1" in
      -*) die "backup: unknown option $1 (./mp help)" ;;
      *) [ -z "$out" ] || die "backup: one file at a time"; out="$(abs_path "$1")" ;;
    esac
    shift
  done
  not_root backup
  command -v tar > /dev/null 2>&1 || die "backup: there is no tar on this machine"
  trap 'backup_cleanup; lock_release' EXIT
  lock_now "$RESTORE_ALONE" s \
    || die "backup: no backup was written. A ./mp restore is running in this folder (it holds .cache/restore.lock), and half-way through one the database, the keys and the files are not one install's: let it finish, then run this again."
  stack
  # no name given: at the top of this folder, wherever the command was typed
  [ -n "$out" ] || out="$ROOT"
  if [ -d "$out" ]; then out="${out%/}/mp-backup-$MP_NAME-$(date +%Y%m%d-%H%M%S).tar.gz"; fi
  folder="$(dirname "$out")"
  [ -d "$folder" ] || die "backup: the folder $folder does not exist"
  folder="$(cd "$folder" && pwd -P)"
  out="$folder/$(basename "$out")"
  # Inside this folder an archive lies only at its top. Below it, api/ is mounted into the PHP
  # containers, web/dist is what nginx serves, and api/storage/app would carry it into the next
  # backup.
  case "$folder/" in
    "$ROOT"/?*) die "backup: inside this folder a backup is written only at its top ($ROOT), not in ${folder#"$ROOT/"}/: the folders below are mounted into the containers or served by them. Give a name outside it, or none." ;;
  esac
  trap 'exit 130' INT TERM
  backup_write "$out"
  cat << EOF

Backup written: $out ($(du -h "$out" | cut -f1), readable by you alone)
Keep it private: with the key in api/.env it is as good as your passwords.
To bring it back, here or in a fresh clone on another machine: ./mp restore <that file>
EOF
}

# The archive's dump in place of this stack's database, whole or not at all. pg_restore turns
# the dump into SQL as it arrives and psql runs it in one transaction that begins by emptying the
# database: the schema (a table of a newer version must not survive beside an older dump's list
# of migrations) and the large objects, which live outside it. pg_restore is told that the
# restore is one transaction, so it puts no BEGIN and COMMIT of its own around large objects,
# which would end this one half-way. The BEGIN it writes first is taken out (the transaction is
# open already), and the COMMIT it writes last, only after it has read the dump to its end, is
# the one that commits: a damaged archive or any failing statement leaves the database exactly
# as it was.
#
# Whether it went through is asked of the database, not of the client that sent it: one that is
# cut off (a lost connection to Docker) after it has sent everything says "failed" while the
# psql in the container goes on to commit. So each load has a fence, an empty schema of a name
# made for it. The load's transaction begins by dropping it, under a lock it holds to its end;
# whoever asks afterwards waits for that lock, looks whether the fence is still there, and takes
# it away if it is. "Still there" is "the database is as it was", and stays true: a load that
# had not begun yet finds no fence to drop and ends there.
#
# The question does not wait for ever. Of a load whose client failed, what still holds the lock
# is ended first (a psql whose input Docker never closed would hold it for good); and the wait
# for the lock has an end, after which the answer is "the database did not say".
RESTORE_EMPTY='DROP SCHEMA public CASCADE; CREATE SCHEMA public; SELECT pg_catalog.lo_unlink(oid) FROM pg_catalog.pg_largeobject_metadata;'
RESTORE_LOCK=1836085875 # the advisory lock of a load (one number: the app's own locks are pairs, another kind)
RESTORE_FENCE=""        # mp_restore_<random>: the fence of the load in hand
RESTORE_WAIT=60         # seconds the question waits for the lock of a load that is still there

# The fence, after any that an earlier restore left behind when it was killed (./mp backup
# leaves these schemas out, so one never travels).
restore_fence() {
  dc exec -T -e FENCE="$RESTORE_FENCE" postgres sh -c 'psql -X -q -v ON_ERROR_STOP=1 -v fence="$FENCE" -U "$POSTGRES_USER" -d "$POSTGRES_DB" > /dev/null' << 'SQL'
SET client_min_messages = warning;
DO $$
DECLARE left_behind text;
BEGIN
  FOR left_behind IN SELECT nspname FROM pg_catalog.pg_namespace WHERE pg_catalog.starts_with(nspname::text, 'mp_restore_') LOOP
    EXECUTE pg_catalog.format('DROP SCHEMA IF EXISTS %I', left_behind);
  END LOOP;
END $$;
CREATE SCHEMA :"fence";
SQL
}

restore_stream() {
  local open="BEGIN; SET LOCAL client_min_messages = warning; SELECT pg_catalog.pg_advisory_xact_lock($RESTORE_LOCK); DROP SCHEMA \"$RESTORE_FENCE\"; $RESTORE_EMPTY"
  tar -xzOf "$1" "$BACKUP_META/db.dump" | dc exec -T -e RESTORE_OPEN="$open" postgres sh -c '
    set -eu
    set -o pipefail
    {
      printf "%s\n" "$RESTORE_OPEN"
      pg_restore --single-transaction -f - | awk "!begun && \$0 == \"BEGIN;\" { begun = 1; next } { print }"
    } | psql -X -q -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" > /dev/null'
}

# Ends the sessions that hold the lock of a load: what a client that failed left running. A load
# that has committed by then has let the lock go, and stays committed.
restore_end() {
  dc exec -T -e LOCK="$RESTORE_LOCK" postgres sh -c 'psql -X -q -At -v ON_ERROR_STOP=1 -v lock="$LOCK" -U "$POSTGRES_USER" -d "$POSTGRES_DB" > /dev/null' << 'SQL'
SELECT pg_catalog.pg_terminate_backend(held.pid)
FROM pg_catalog.pg_locks held
JOIN pg_catalog.pg_database db ON db.oid = held.database AND db.datname = pg_catalog.current_database()
WHERE held.locktype = 'advisory' AND held.classid = 0 AND held.objid = :lock AND held.objsubid = 1
  AND held.granted AND held.pid <> pg_catalog.pg_backend_pid();
SQL
}

# Prints yes when the load behind RESTORE_FENCE was committed and no when it was not, which it
# then never will be; fails when the database does not answer, or when the lock of a load is
# still held after RESTORE_WAIT seconds.
restore_verdict() {
  local fences=""
  dc exec -T -e FENCE="$RESTORE_FENCE" -e LOCK="$RESTORE_LOCK" -e WAIT="$RESTORE_WAIT" postgres sh -c 'psql -X -q -At -v ON_ERROR_STOP=1 -v fence="$FENCE" -v lock="$LOCK" -v wait="${WAIT}s" -U "$POSTGRES_USER" -d "$POSTGRES_DB"' > "$RESTORE_TMP/fences" << 'SQL'
BEGIN;
SET LOCAL client_min_messages = warning;
SET LOCAL lock_timeout = :'wait';
\o /dev/null
SELECT pg_catalog.pg_advisory_xact_lock(:lock);
\o
SELECT count(*) FROM pg_catalog.pg_namespace WHERE nspname = :'fence';
DROP SCHEMA IF EXISTS :"fence";
COMMIT;
SQL
  IFS= read -r fences < "$RESTORE_TMP/fences" || true
  case "$fences" in
    0) echo yes ;;
    1) echo no ;;
    *) return 1 ;;
  esac
}

# All of it in a row, for unbroken: the fence, the load however it ends (and an end to what a
# failed client left of it), and what the database says of it, written where the caller reads it.
restore_run() {
  rm -f "$RESTORE_TMP/verdict" "$RESTORE_TMP/verdict.part" "$RESTORE_TMP/sent"
  if ! restore_fence; then
    # no fence, no load
    echo no > "$RESTORE_TMP/verdict"
    return 1
  fi
  if restore_stream "$1"; then
    : > "$RESTORE_TMP/sent"
  else
    restore_end || true
  fi
  restore_verdict > "$RESTORE_TMP/verdict.part"
  mv "$RESTORE_TMP/verdict.part" "$RESTORE_TMP/verdict"
}

# The archive's database in place of this stack's. 0: it is in. 1: the database is as it was.
# 2: the database did not say (it holds one or the other, whole). Never cut off by Ctrl-C.
restore_database() {
  local verdict=""
  # a name no other load had, made without a process of its own (see unbroken)
  printf -v RESTORE_FENCE 'mp_restore_%04x%04x%04x%04x' "$RANDOM" "$RANDOM" "$RANDOM" "$RANDOM"
  # no answer of an earlier load is left to be read as this one's
  : > "$RESTORE_TMP/verdict"
  unbroken restore_run "$1"
  if [ -f "$RESTORE_TMP/verdict" ]; then IFS= read -r verdict < "$RESTORE_TMP/verdict" || true; fi
  case "$verdict" in
    yes)
      if [ ! -e "$RESTORE_TMP/sent" ]; then
        echo "the client that sent it was cut off (above), but the database has taken it in all the same, whole"
      fi
      return 0
      ;;
    no) return 1 ;;
  esac
  return 2
}

# The stack's database with nothing in it, as it is before the first migration.
empty_database() {
  printf 'BEGIN; SET LOCAL client_min_messages = warning; %s COMMIT;\n' "$RESTORE_EMPTY" \
    | dc exec -T postgres sh -c 'psql -X -q -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" > /dev/null'
}

# How many tables the stack's database has: 0 means there is nothing in it to lose.
database_tables() {
  dc exec -T postgres sh -c 'psql -X -At -U "$POSTGRES_USER" -d "$POSTGRES_DB"' << 'SQL'
select count(*) from pg_tables where schemaname = 'public';
SQL
}

# The roles' passwords and what they own, as the api/.env and secrets/ now in place have them.
database_roles() { dc exec -T postgres /docker-entrypoint-initdb.d/01-app-role.sh > /dev/null; }

# What a setting will be for a restore into a folder with no install: what the caller's
# environment says (as for setup), else what the backup's mp.env says.
restore_setting() {
  local env="ENV_$1"
  if [ -n "${!env}" ]; then echo "${!env}"; else env_value "$1" "$RESTORE_TMP/mp.env" || true; fi
}

# 0 when <ipv4> is an address of this machine, or when the machine does not say which it has.
address_here() {
  local all
  all="$({ ip -4 -o addr show 2> /dev/null || ifconfig 2> /dev/null || true; } | grep -Eo 'inet (addr:)?[0-9.]+' | grep -Eo '[0-9.]+$' || true)"
  [ -n "$all" ] || return 0
  case $'\n'"$all"$'\n' in *$'\n'"$1"$'\n'*) return 0 ;; esac
  return 1
}

# A backup carries the settings of the machine it was made on. One line for each that cannot
# work on this one (the stack would be built and filled, and then not start); <1> when the
# address, the reverse proxy and the overlays are not taken from the backup anyway (--local).
restore_misfits() {
  local local_only="$1" value item key
  if [ "$local_only" = 0 ]; then
    value="$(restore_setting MP_COMPOSE_FILES)"
    for item in $value; do
      if ! matches "$item" '^compose\.[A-Za-z0-9_-]+\.yaml$' || [ ! -f "$ROOT/$item" ]; then
        echo "MP_COMPOSE_FILES names $item, which is not a file in this folder"
      fi
    done
    value="$(restore_setting MP_PROXY_NETWORK)"
    if [ -n "$value" ]; then
      if ! matches "$value" '^[A-Za-z0-9][A-Za-z0-9_.-]*$' || ! "${DOCKER[@]}" network inspect "$value" > /dev/null 2>&1; then
        echo "MP_PROXY_NETWORK is $value, the reverse proxy's Docker network, and Docker here has no network of that name"
      fi
    fi
    value="$(restore_setting MP_BIND)"
    case "$value" in
      "" | 127.* | 0.0.0.0) ;;
      *) if ! is_ipv4 "$value" || ! address_here "$value"; then echo "MP_BIND is $value, which is not an address of this machine"; fi ;;
    esac
  fi
  for key in MP_HTTP_PORT MP_PREVIEW_PORT; do
    value="$(restore_setting "$key")"
    if is_port "$value" && port_in_use "$value"; then echo "$key is $value, and that port is in use on this machine (another: $key=<port> ./mp restore ...)"; fi
  done
}

# The backup's api/.env and secrets/ in place of this install's, which are kept twice: for good
# in secrets/replaced-<when>/ (private like the rest of secrets/, and part of the next backup),
# and in the work folder, from where a restore that fails puts them straight back. What earlier
# restores kept (secrets/replaced-*) stays beside the new folder, not inside it. Everything that
# can fail is done beside the keys in use; the swap itself is four renames.
keys_swap() {
  local kept entry
  kept="replaced-$(date +%Y%m%d-%H%M%S)"
  (umask 077; mkdir "$RESTORE_TMP/secrets/$kept" "$RESTORE_TMP/secrets/$kept/secrets" "$RESTORE_TMP/before")
  cp -p api/.env "$RESTORE_TMP/secrets/$kept/api.env"
  for entry in secrets/* secrets/.[!.]* secrets/..?*; do
    [ -e "$entry" ] || [ -L "$entry" ] || continue
    case "${entry##*/}" in
      replaced-*) [ -e "$RESTORE_TMP/$entry" ] || cp -Rp "$entry" "$RESTORE_TMP/$entry" ;;
      *) cp -Rp "$entry" "$RESTORE_TMP/secrets/$kept/secrets/" ;;
    esac
  done
  printf '%s\n' "$kept" > "$RESTORE_TMP/kept"
  mv api/.env "$RESTORE_TMP/before/api.env"
  mv secrets "$RESTORE_TMP/before/secrets"
  mv "$RESTORE_TMP/secrets" secrets
  mv "$RESTORE_TMP/api/.env" api/.env
}

# ... and back, from wherever the swap had got to: the files this install had, themselves,
# where they were. Renames only, so it works with no api/.env in place.
keys_back() {
  rm -rf "$RESTORE_TMP/undone"
  (umask 077; mkdir "$RESTORE_TMP/undone")
  if [ -e "$RESTORE_TMP/before/secrets" ]; then
    [ ! -e secrets ] || mv secrets "$RESTORE_TMP/undone/secrets"
    mv "$RESTORE_TMP/before/secrets" secrets
  fi
  if [ -e "$RESTORE_TMP/before/api.env" ]; then
    [ ! -e api/.env ] || mv api/.env "$RESTORE_TMP/undone/api.env"
    mv "$RESTORE_TMP/before/api.env" api/.env
  fi
  rmdir "$RESTORE_TMP/before"
}

# From the moment the backup's database is in: its keys (when asked for), the app started on it
# and brought up to this version, the site answering, and then its files. <archive> <mode>
restore_onto() {
  local file="$1" mode="$2"
  if [ "$mode" = keys ]; then
    step "Keys from the backup"
    keys_swap
    echo "api/.env and secrets/ are the backup's; the ones this install had are kept in secrets/$(cat "$RESTORE_TMP/kept")/"
    # a key that newer code needs and the backup does not have is made, as on any start
    ensure_env
    check_modes
    # containers hold the files and the passwords they were started with: none outlives the old keys
    dc --profile tools --profile smoke down
    dc up -d --wait postgres redis redis-sessions
  fi
  # the roles' passwords and what they own, as the keys now in place have them
  database_roles

  step "Starting the app on the backup"
  # the app and nginx only: the workers wait until the queue of the database that went is gone
  dc up -d --wait app mp-nginx
  # a backup of an older version is brought up to this one
  dc exec -T app sh -c 'umask 027; php artisan migrate --force && php artisan db:seed --force' < /dev/null
  check_site

  # last, when nothing else can fail any more: until here no file of this install was touched
  step "The files (api/storage/app)"
  restore_files "$file"
  echo "put back; a file that is here and not in the backup stays"
}

# Everything in the folder <from> moved into the folder <to>, by renames: a folder <to> does not
# have comes whole, one it has is gone into (also where it has a link to a folder: what is moved
# then lands where the link leads), and a file takes the place of the one of its name.
merge_into() {
  local from="$1" to="$2" entry name
  for entry in "$from"/* "$from"/.[!.]* "$from"/..?*; do
    if [ ! -d "$entry" ] || [ -L "$entry" ]; then continue; fi
    name="${entry##*/}"
    if [ -d "$to/$name" ]; then
      merge_into "$entry" "$to/$name"
    else
      mv "$entry" "$to/$name"
    fi
  done
  find "$from" -mindepth 1 -maxdepth 1 ! -type d -exec sh -c 'to="$1"; shift; mv -f "$@" "$to"/' sh "$to" {} +
}

# The archive's api/storage/app over this folder's. It is unpacked in the work folder first,
# whole, and only then moved in: an archive that ends half-way or a disk that fills leaves the
# files that are here as they are, with nothing of the backup's among them.
restore_files() {
  local staged="$RESTORE_TMP/app"
  rm -rf "$staged"
  (umask 077; mkdir "$staged")
  tar -xpzf "$1" -C "$staged" api/storage/app
  : > "$RESTORE_TMP/files"
  merge_into "$staged/api/storage/app" "$ROOT/api/storage/app"
  rm -rf "$staged"
}

# What the app's Redis holds belongs to the database that went: the cache, the queued jobs and
# the locks of the jobs that waited (a lock left behind keeps its activity from being queued
# again for up to an hour). All of it goes, then the workers start; the sessions live in the
# other Redis and stay.
restore_workers() {
  dc exec -T redis redis-cli flushall > /dev/null < /dev/null
  dc up -d --wait
}

# An install put back as it was before a restore began to replace it: its keys first (every
# compose call reads api/.env), then its database out of the copy made before (<copy>; none when
# it had no tables), and the stack running. Its files were not touched unless the very last
# step, moving the backup's in, stopped half-way: then the copy's are moved in over them. Its
# queue was not touched: Redis is emptied only when a restore has gone through.
restore_undo() {
  local copy="$1"
  if [ -e "$RESTORE_TMP/before" ]; then
    keys_back
    dc --profile tools --profile smoke down
    dc up -d --wait postgres redis redis-sessions
  else
    dc stop app queue scheduler
  fi
  if [ -n "$copy" ]; then
    restore_database "$copy"
  else
    empty_database
  fi
  : > "$RESTORE_TMP/database-back"
  [ -z "$copy" ] || [ ! -e "$RESTORE_TMP/files" ] || restore_files "$copy"
  database_roles
  dc up -d --wait
}

# backup_write for a caller that goes on afterwards: in attempt's shell, with its own clearing up.
backup_guarded() {
  trap backup_cleanup EXIT
  backup_write "$@"
}

# The end of a restore that has replaced nothing: <mode> <what failed> <how to go on in a fresh
# clone>. An install is started again first, as it was running when the restore came.
restore_untouched() {
  local mode="$1" what="$2" again="$3"
  if [ "$mode" = new ]; then
    die "restore: $what. This folder has the backup's settings and keys, and its database is as it was before this run. $again"
  fi
  attempt dc up -d --wait
  if [ "$ATTEMPT" != 0 ]; then
    die "restore: ${what/(above)/(further above)}, so nothing was replaced: the database, the files and the keys are as they were. The app did not start again, though (above): ./mp up"
  fi
  die "restore: $what, so nothing was replaced: the database, the files and the keys are as they were, and the app is running again."
}

restore() {
  local file="" yes=0 keys=0 local_only=0 mode=same line key format="" created="" from="" mine="" theirs="" answer=""
  local unknown="" count=0 misfits="" port="" value="" copy="" kept="" again="" made="" landed=0 state=""
  local tables="" stamp=""
  while [ "$#" -gt 0 ]; do
    case "$1" in
      --yes | -y) yes=1 ;;
      --keys) keys=1 ;;
      --local) local_only=1 ;;
      -*) die "restore: unknown option $1 (./mp help)" ;;
      *) [ -z "$file" ] || die "restore: one archive at a time"; file="$(abs_path "$1")" ;;
    esac
    shift
  done
  not_root restore
  [ -n "$file" ] || die "restore: which archive? ./mp restore FILE (one that ./mp backup wrote)"
  [ -f "$file" ] || die "restore: $file is not a file"
  command -v tar > /dev/null 2>&1 || die "restore: there is no tar on this machine"
  trap restore_cleanup EXIT
  lock_now "$RESTORE_ALONE" x \
    || die "restore: nothing was touched. Another ./mp restore, a ./mp backup or a ./mp strava is running in this folder (it holds .cache/restore.lock): let it finish, then run this again."
  archive_check "$file"

  # the notes, the settings and the keys, where only this user reads them
  RESTORE_TMP="$ROOT/.cache/restore.$$"
  rm -rf "$RESTORE_TMP"
  (umask 077; mkdir -p "$RESTORE_TMP")
  tar -xpzf "$file" -C "$RESTORE_TMP" "$BACKUP_META/info" "$BACKUP_META/migrations" mp.env api/.env secrets 2> /dev/null \
    || die "restore: $file has no settings and keys in it, so it is not an archive ./mp backup made"
  while IFS= read -r line || [ -n "$line" ]; do
    case "$line" in
      format=*) format="${line#format=}" ;;
      created=*) created="${line#created=}" ;;
      stack=*) from="${line#stack=}" ;;
      commit=*) made="${line#commit=}" ;;
    esac
  done < "$RESTORE_TMP/$BACKUP_META/info"
  [ "$format" = "$BACKUP_FORMAT" ] \
    || die "restore: $file is a backup in another format than this ./mp reads ($BACKUP_FORMAT): bring it back with the version of the app that made it, or a newer one"
  matches "$created" '^[0-9TZ:-]{1,25}$' || created="at an unknown time"
  matches "$from" '^[a-z][a-z0-9-]{0,30}$' || from="?"
  theirs="$(env_value APP_KEY "$RESTORE_TMP/api/.env")" || theirs=""
  [ -n "$theirs" ] || die "restore: the api/.env in $file has no APP_KEY, the key its database is encrypted with"

  # A backup whose database ran a migration this folder has no file for has tables this code
  # does not know, and nothing later would say so (`migrate` passes over the rows it has no file
  # for). That is a backup made by newer code, or this folder is on code that no longer has the
  # migration. The names are the ones ./mp backup read out of the dump.
  while IFS= read -r line || [ -n "$line" ]; do
    [ -n "$line" ] || continue
    if matches "$line" '^[A-Za-z0-9_]{1,200}$'; then
      [ ! -f "$ROOT/api/database/migrations/$line.php" ] || continue
      [ -n "$unknown" ] || unknown="$line"
    fi
    count=$((count + 1))
  done < "$RESTORE_TMP/$BACKUP_META/migrations"
  if [ "$count" != 0 ]; then
    matches "$made" '^[0-9a-f]{4,40}$' || made=""
    die "restore: nothing was changed. The backup's database has run $count migration(s) that api/database/migrations in this folder does not have${unknown:+ (the first: $unknown)}. Either the backup was made by a newer version of the app than this code (update it: git pull), or this code no longer has a migration it once had (check out the version the backup was made with${made:+, commit $made}). Then run this again."
  fi

  # A folder with no install (a fresh clone) takes everything from the archive. One that has an
  # install keeps its own settings and keys, and its key has to be the archive's: a database
  # next to another APP_KEY cannot read its own Strava tokens, Claude credential or push
  # subscriptions.
  if [ ! -e mp.env ] && [ ! -e api/.env ] && [ ! -e secrets ]; then
    mode=new
    # Before anything is written: the settings are those of the machine the backup was made
    # on, and a stack that cannot start with them here would be built and filled first.
    MP_DOCKER="$ENV_MP_DOCKER"
    find_docker
    port="$(restore_setting MP_HTTP_PORT)"
    is_port "${port:=8095}" || die "restore: nothing was written. The backup's mp.env has '$port' for MP_HTTP_PORT, which is not a port: MP_HTTP_PORT=<port> ./mp restore ..."
    misfits="$(restore_misfits "$local_only")"
    if [ -n "$misfits" ]; then
      {
        echo "mp: restore: nothing was written. The backup brings the settings (mp.env) of the machine it was"
        echo "    made on, and this machine cannot run the stack with them:"
        printf '%s\n' "$misfits" | sed 's/^/    - /'
        if [ "$local_only" = 0 ]; then
          echo "    Either make this machine fit them (the reverse proxy and its network first, on a server),"
          echo "    or restore with --local: the app then listens on this machine alone, at"
          echo "    http://localhost:$port, with no reverse proxy and no compose overlay. The name and the"
          echo "    ports stay the backup's, and ./mp setup --url ... changes the address later."
        fi
      } >&2
      exit 1
    fi
  elif [ ! -f mp.env ] || [ ! -f api/.env ] || [ ! -d secrets ]; then
    die "restore: this folder is half set up (one of mp.env, api/.env and secrets/ is missing): finish it with ./mp setup, or use a fresh clone"
  else
    [ "$local_only" = 0 ] || die "restore: --local is for a folder that has no install yet. This one keeps its own mp.env, whatever the backup's says (./mp setup --url ... changes its address)."
    stack
    guard
    mine="$(env_value APP_KEY)" || mine=""
    if [ "$keys" = 1 ]; then
      mode=keys
    elif [ "$mine" != "$theirs" ]; then
      cat >&2 << EOF
mp: restore: this install and the backup have different encryption keys (APP_KEY in api/.env).
    What the backup's database holds encrypted (the Strava tokens, the Claude credential, the
    push subscriptions) can be read only with the key it was written with, so it is not
    restored next to this install's key. Nothing was changed.
    - To bring the backup back whole, with its api/.env and secrets/ in place of this
      install's (which are kept, in secrets/replaced-<date>-<time>/): ./mp restore --keys <file>
    - mp.env (this machine's name, address and ports) stays as it is either way.
EOF
      exit 1
    fi
  fi

  step "The backup"
  echo "$file"
  echo "made $created from the stack \"$from\""
  case "$mode" in
    new)
      echo "This folder has no install yet: the backup's settings, keys, database and files are put here and the stack is set up around them."
      if [ "$local_only" = 1 ]; then
        echo "--local: it will answer at http://localhost:$port, on this machine alone. Of the backup's mp.env the name and the ports are kept; its address, reverse proxy and overlays are not."
      else
        value="$(restore_setting MP_BIND)"
        echo "It will answer where the backup's mp.env says, as on the machine it was made on: $(restore_setting MP_URL), listening on ${value:-127.0.0.1}:$port (--local instead: http://localhost:$port, on this machine alone)."
      fi
      ;;
    same)
      echo "The whole database of the stack \"$MP_NAME\" is replaced by the backup's, and the backup's files are put back under api/storage/app. This install's settings and keys stay: they are the backup's."
      ;;
    keys)
      echo "The whole database of the stack \"$MP_NAME\" is replaced by the backup's, its files are put back under api/storage/app, and this install's api/.env and secrets/ make way for the backup's (they are kept, in secrets/replaced-<date>-<time>/). The stack is stopped for a moment."
      ;;
  esac
  [ "$mode" = new ] || echo "First, what this install holds now is written to a backup of its own, at the top of this folder."
  if [ "$yes" = 0 ]; then
    [ -t 0 ] || die "restore: nothing was changed. It asks before it replaces anything, and there is no terminal to ask on: --yes goes on without asking"
    printf 'Go on? Type yes: ' >&2
    IFS= read -r answer || true
    [ "$answer" = yes ] || die "restore: nothing was changed"
  fi
  # From here on a step that is cut off (Ctrl-C) is a step that failed, and is answered as one:
  # the script goes on to say, or to put back, what is true.
  on_interrupt 'echo "mp: interrupted" >&2'

  if [ "$mode" = new ]; then
    step "Settings and keys from the backup"
    # mp.env without what belongs to the machine it was written on: the user the containers
    # run as, the docker command, the AI worker's networks and its share of the CPUs, and
    # whether web/ is built with this machine's own Node are settled again by setup
    while IFS= read -r line || [ -n "$line" ]; do
      key="${line%%=*}"
      case "$line" in
        '' | '#'*) ;;
        *)
          is_setting "$key" || continue
          case "$key" in MP_UID | MP_GID | MP_SUBNET | MP_DOCKER | MP_AGENT_CPUS | MP_NODE) line="$key=" ;; esac
          if [ "$local_only" = 1 ]; then
            case "$key" in
              MP_BIND | MP_PROXY_NETWORK | MP_TRUSTED_PROXY | MP_COMPOSE_FILES | MP_PREVIEW_PEERS) line="$key=" ;;
              MP_HTTP_PORT) line="$key=$port" ;;
              MP_URL) line="$key=http://localhost:$port" ;;
            esac
          fi
          ;;
      esac
      printf '%s\n' "$line"
    done < "$RESTORE_TMP/mp.env" > mp.env
    if [ "$local_only" = 1 ]; then
      echo "mp.env is the backup's in name and ports; its address is http://localhost:$port, on this machine alone"
      again=" (without --local: mp.env is written)"
    else
      echo "mp.env is the backup's (name, address, ports, reverse proxy)"
    fi
    cp -p "$RESTORE_TMP/api/.env" api/.env
    cp -Rp "$RESTORE_TMP/secrets" secrets
    echo "api/.env and secrets/ are the backup's"
    again="When what failed is put right, run ./mp restore with the same archive again$again."
  fi

  # Build as on any install. Of the stack, setup starts only the database and Redis, and stops:
  # it touches nothing an install holds, and runs on the keys the install has.
  RESTORING=1
  STACK_READY=0
  attempt setup --yes
  if [ "$ATTEMPT" != 0 ]; then
    if [ "$mode" = new ]; then
      die "restore: setting the stack up did not go through (above). This folder has the backup's settings and keys now, and no database yet. $again"
    fi
    die "restore: setting the stack up did not go through (above), before anything of this install was replaced: its database, its files and its keys are as they were."
  fi
  # setup ran in a shell of its own: what it settled is read here again
  STACK_READY=0
  stack

  # What is here is kept before it is replaced, whatever was answered above. The app and its
  # workers stop first: the copy is then exactly what the install held when it stopped, and
  # nothing writes while the database is replaced.
  attempt database_tables > "$RESTORE_TMP/tables"
  [ "$ATTEMPT" = 0 ] || die "restore: the database did not answer (above), so nothing was replaced: the database, the files and the keys are as they were."
  IFS= read -r tables < "$RESTORE_TMP/tables" || true
  # Read now: once the app is stopped, no command runs outside an attempt (or the step that is
  # never cut off) until the app is started again or the restore has gone through. One that
  # Ctrl-C cut off there would end this script where it stands, with the app stopped and nothing
  # said.
  stamp="$(date +%Y%m%d-%H%M%S)"
  [ "$mode" = new ] || step "Stopping the app and its workers"
  attempt dc stop app queue scheduler
  [ "$ATTEMPT" = 0 ] || restore_untouched "$mode" "the app could not be stopped (above)" "$again"
  if [ "$tables" != 0 ]; then
    step "First, a backup of what is here now"
    copy="$ROOT/mp-backup-$MP_NAME-$stamp-before-restore.tar.gz"
    attempt backup_guarded "$copy"
    if [ "$ATTEMPT" != 0 ]; then
      # the name it held, should it have been cut off before it could clear up itself
      [ -s "$copy" ] || rm -f "$copy" || true
      restore_untouched "$mode" "what is here now could not be written to a backup (above)" "$again"
    fi
    echo "written: $copy"
    echo "(private, like every backup. It is the way back, and yours to delete once the restored install is what you wanted.)"
  fi

  step "The backup's database in place of this one (whole, or not at all)"
  echo "(the one step Ctrl-C does not cut off: the database takes all of it or none, and says which)"
  restore_database "$file" || landed=$?
  case "$landed" in
    0) ;;
    1) restore_untouched "$mode" "the backup's database could not be read in (above)" "$again" ;;
    *)
      if [ "$mode" = new ]; then
        die "restore: the database did not say whether it took the backup's in (above): it stopped answering, or something in it still held the load up after $RESTORE_WAIT seconds. It holds either all of it or nothing of it. $again"
      fi
      die "restore: the database did not say whether it took the backup's in (above): it stopped answering, or something in it still held the load up after $RESTORE_WAIT seconds. It holds one of the two whole, the backup's or the one from before; the files and the keys are as they were, and the app is stopped. Run this restore again (it starts the database itself)${copy:+, or to stay with what was here: ./mp restore --keys $copy}. Do not start the app (./mp up) before one of them has gone through."
      ;;
  esac
  echo "the database is the backup's"

  attempt restore_onto "$file" "$mode"
  if [ "$ATTEMPT" != 0 ]; then
    if [ "$mode" = new ]; then
      die "restore: the backup's settings, keys and database are in this folder, but the app did not come up on them (above). $again"
    fi
    step "Putting this install back as it was"
    attempt restore_undo "$copy"
    if [ "$ATTEMPT" != 0 ]; then
      # what stands now, where the two halves no longer belong together
      if [ "$mode" = keys ] && [ ! -e "$RESTORE_TMP/before" ] && [ ! -e "$RESTORE_TMP/database-back" ]; then
        state=" As it stands, api/.env and secrets/ are this install's own again while the database is still the backup's, and the two do not belong together: do not start the app (./mp up) until the database is back as well."
      fi
      if [ -n "$copy" ]; then
        die "restore: the app did not come up on the backup (further above), and putting this install back as it was did not go through either (above).$state All of it as it was (database, files, api/.env and secrets/) is in $copy. When the cause is put right: ./mp restore --keys $copy"
      fi
      die "restore: the app did not come up on the backup (further above), and putting this install back as it was did not go through either (above).$state Its database had no tables before this run."
    fi
    if [ -n "$copy" ]; then
      die "restore: the app did not come up on the backup (further above), so this install was put back as it was: its database, its files and its keys are the ones from before, and it is running. (The backup of it that was written first stays: $copy)"
    fi
    die "restore: the app did not come up on the backup (further above), so this install was put back as it was: a database with no tables and its own keys, and it is running."
  fi
  # The swap stands, said before anything else is done: from here on the copy from which the
  # keys would have gone straight back is only something to clear away.
  : > "$RESTORE_TMP/settled"
  if [ -f "$RESTORE_TMP/kept" ]; then IFS= read -r kept < "$RESTORE_TMP/kept" || true; fi
  rm -rf "$RESTORE_TMP/before" || true

  step "The background workers"
  attempt restore_workers
  [ "$ATTEMPT" = 0 ] || die "restore: the backup is in place and the site answers on it, but the background workers did not start (above): ./mp up"
  echo "started, on an empty queue"

  cat << EOF

The backup is back.

  Open     $MP_URL
  Sign in  with the account and the password the backup has.
EOF
  if [ -n "$copy" ]; then
    cat << EOF
  Before   What this install held until now is in
           $copy
           To go back to it, whole (database, files and keys): ./mp restore --keys <that file>
EOF
  fi
  if [ -n "$kept" ]; then
    cat << EOF
  Keys     The api/.env and secrets/ this install had are kept in secrets/$kept/
           (as api.env and secrets/), private like the rest of secrets/.
EOF
  fi
}

# --- Strava -------------------------------------------------------------------------------------
# The app reaches Strava as an API application that whoever runs it creates at strava.com. The
# application's Client ID and Client Secret are two lines of secrets/strava.env, which compose
# mounts into the PHP containers (the secret mp_strava) and App\Domain\Strava\StravaConfig reads.
# ./mp strava asks for the two and writes them, and so does setup when Strava is chosen there:
# nobody edits the file by hand. The secret is read without being shown and handled in the shell
# itself: it is never printed, never an argument of a command, and never in a command's
# environment (a local variable is exported when the caller's environment has one of its name,
# so the ones that hold it are taken out with export -n).
STRAVA_ENV="$ROOT/secrets/strava.env"
STRAVA_TMP="" # the file while it is written
STRAVA_SET=0  # 1 once strava_credentials has put a Client ID and a Client Secret in place

# The variable named <1> without the white space around its value (a pasted one's, a carriage
# return).
trim_var() {
  local text="${!1}"
  text="${text#"${text%%[![:space:]]*}"}"
  text="${text%"${text##*[![:space:]]}"}"
  printf -v "$1" '%s' "$text"
}

# 0 when secrets/strava.env gives both the Client ID and the Client Secret a value, read as the
# app reads it: KEY=value lines, a key's last line counts, and an empty value is none.
strava_configured() {
  local line key value id="" secret=""
  if [ ! -f "$STRAVA_ENV" ] || [ ! -r "$STRAVA_ENV" ]; then return 1; fi
  while IFS= read -r line || [ -n "$line" ]; do
    case "$line" in *=*) ;; *) continue ;; esac
    key="${line%%=*}"
    value="${line#*=}"
    trim_var key
    trim_var value
    case "$value" in '""' | "''") value="" ;; esac
    case "$key" in
      STRAVA_CLIENT_ID) id="$value" ;;
      STRAVA_CLIENT_SECRET) secret="$value" ;;
    esac
  done < "$STRAVA_ENV"
  [ -n "$id" ] && [ -n "$secret" ]
}

# secrets/strava.env with <client id> and <client secret> in it. Each takes the place of the
# first line that sets its key or would without the "#" in front (the lines ./mp made the file
# with), or is added at the end; a later line that sets the key again goes, because the app reads
# the last one. Every other line stays as it is. Written beside the file, for this user alone,
# and moved into place: the app never reads half of it.
strava_write() {
  local id="$1" secret="$2" line key value commented written=""
  export -n id secret line value
  STRAVA_TMP="$(mktemp "$ROOT/secrets/.strava.env.XXXXXX")" \
    || die "strava: nothing was changed. No file can be made in secrets/: run this as the user that owns this folder."
  {
    if [ -f "$STRAVA_ENV" ]; then
      while IFS= read -r line || [ -n "$line" ]; do
        key=""
        commented=0
        case "$line" in *=*) key="${line%%=*}" ;; esac
        trim_var key
        case "$key" in
          '#'*)
            commented=1
            key="${key#\#}"
            trim_var key
            ;;
        esac
        case "$key" in
          STRAVA_CLIENT_ID) value="$id" ;;
          STRAVA_CLIENT_SECRET) value="$secret" ;;
          *)
            printf '%s\n' "$line"
            continue
            ;;
        esac
        case " $written " in
          *" $key "*) [ "$commented" = 0 ] || printf '%s\n' "$line" ;;
          *)
            printf '%s=%s\n' "$key" "$value"
            written="$written $key"
            ;;
        esac
      done < "$STRAVA_ENV"
    fi
    case " $written " in *" STRAVA_CLIENT_ID "*) ;; *) printf 'STRAVA_CLIENT_ID=%s\n' "$id" ;; esac
    case " $written " in *" STRAVA_CLIENT_SECRET "*) ;; *) printf 'STRAVA_CLIENT_SECRET=%s\n' "$secret" ;; esac
  } > "$STRAVA_TMP"
  chmod 600 "$STRAVA_TMP"
  # as root (a setup told --uid): for the user the PHP containers run as, who reads it through
  # the mount
  if [ "$(id -u)" = 0 ]; then chown "$MP_UID:$MP_GID" "$STRAVA_TMP"; fi
  mv -f "$STRAVA_TMP" "$STRAVA_ENV"
  STRAVA_TMP=""
}

strava_cleanup() {
  [ -z "$STRAVA_TMP" ] || rm -f "$STRAVA_TMP"
  lock_release
}

# Of the services that mount the file (compose.yaml: app, queue, scheduler), the ones that are
# running, space separated; 1 when docker does not say.
strava_readers() {
  local all service found=""
  all="$("${DOCKER[@]}" ps --filter "label=com.docker.compose.project=$MP_NAME" --filter label=com.docker.compose.oneoff=False \
    --filter status=running --format '{{.Label "com.docker.compose.service"}}')" || return 1
  for service in app queue scheduler; do
    case $'\n'"$all"$'\n' in *$'\n'"$service"$'\n'*) found="$found $service" ;; esac
  done
  echo "${found# }"
}

# Asks for the application's Client ID and Client Secret, writes them, and restarts what reads
# them. On a terminal it says first where the application is made, and Enter instead of either
# answer leaves everything as it is (STRAVA_SET stays 0). Without a terminal the two are the
# first two lines of standard input. The Client ID is a number: what else was given for it is
# never repeated, because it may be the secret, given first. Always called as a plain command:
# after `if`, `&&` or `||` bash would not stop at a step in it that fails.
strava_credentials() {
  local id="" secret="" was=0 enter="to leave this for later" readers
  export -n id secret
  STRAVA_SET=0
  if [ -e "$STRAVA_ENV" ] && { [ ! -f "$STRAVA_ENV" ] || [ ! -r "$STRAVA_ENV" ]; }; then
    die "strava: secrets/strava.env is not a file this user can read: run this as the user that owns this folder"
  fi
  (umask 077; mkdir -p "$ROOT/secrets")
  if strava_configured; then was=1; fi
  if [ -t 0 ]; then
    cat << EOF
Create an API application at https://www.strava.com/settings/api, and give it this as its
Authorization Callback Domain: $URL_NAME
Its page then shows the Client ID and the Client Secret that are asked for here.
EOF
    if [ "$was" = 1 ]; then
      echo "secrets/strava.env has a Client ID and a Client Secret already: what you give here replaces them."
      enter="to keep those"
    fi
    while :; do
      printf 'Client ID (or just Enter, %s): ' "$enter" >&2
      IFS= read -r id || true
      trim_var id
      if [ -z "$id" ] || matches "$id" '^[0-9]+$'; then break; fi
      echo "The Client ID is a number, the one on the application's page; again." >&2
    done
    if [ -n "$id" ]; then
      printf 'Client Secret (it is not shown): ' >&2
      IFS= read -r -s secret || true
      echo >&2
      trim_var secret
    fi
    if [ -z "$id" ] || [ -z "$secret" ]; then
      echo "Nothing was changed. ./mp strava asks again whenever you want."
      return 0
    fi
  else
    IFS= read -r id || true
    IFS= read -r secret || true
    trim_var id
    trim_var secret
    if ! matches "$id" '^[0-9]+$' || [ -z "$secret" ]; then
      die "strava: nothing was changed. Without a terminal, standard input gives the application's Client ID (a number) on its first line and its Client Secret on the second: printf '%s\n%s\n' ID SECRET | ./mp strava"
    fi
  fi

  # not beside a restore, which swaps secrets/ and has the app stopped; held until what reads the
  # file has been restarted
  trap strava_cleanup EXIT
  lock_now "$RESTORE_ALONE" s \
    || die "strava: nothing was changed. A ./mp restore is running in this folder (it holds .cache/restore.lock): let it finish, then run ./mp strava again."
  strava_write "$id" "$secret"
  if [ "$was" = 1 ]; then
    echo "secrets/strava.env: the Client ID and the Client Secret were replaced; its other lines are as they were."
  else
    echo "secrets/strava.env has the Client ID and the Client Secret now; its other lines are as they were."
  fi
  # a container sees the file it was started with
  readers="$(strava_readers)" \
    || die "strava: both are in secrets/strava.env, but docker did not say what is running (above). A running stack reads them after: ./mp compose restart app queue scheduler"
  if [ -n "$readers" ]; then
    # shellcheck disable=SC2086
    dc restart $readers \
      || die "strava: both are in secrets/strava.env, but the restart did not go through (above), and until it does the app does not read them: ./mp compose restart $readers"
    echo "restarted ${readers// /, }: each reads the file when it starts"
    # php-fpm is back within seconds; said only if it is not
    case " $readers " in *" app "*) check_site 30 > /dev/null ;; esac
  else
    echo "The stack is not running: it reads them when it starts (./mp up)."
  fi
  lock_release
  trap - EXIT
  STRAVA_SET=1
}

strava() {
  [ "$#" -eq 0 ] \
    || die "strava: it takes no arguments (what is on a command line, everybody on this machine can read): it asks for the Client ID and the Client Secret, or reads them from two lines of standard input"
  not_root strava
  stack
  guard
  step "Your Strava API application"
  strava_credentials
  [ "$STRAVA_SET" = 1 ] || return 0
  echo
  echo "Strava is set up. Connect your account at $MP_URL/settings/strava"
}

# --- Setup --------------------------------------------------------------------------------------
setup_help() {
  cat << 'EOF'
./mp setup [options]     build, start and fill a stack in this folder, then say where to sign in

Run it in a terminal and it asks what it needs; every answer can also be given as an option or
in the environment, and --yes takes the defaults for the rest. Running it again changes only
what you pass and does only what is still missing.

  --port N             port of the site on this machine           MP_HTTP_PORT     8095
  --url URL            the address people open the app at         MP_URL           http://localhost:<port>
  --email ADDRESS      your account, made if there is none yet    MP_SETUP_EMAIL
  --password-file F    its password, first line of that file      MP_SETUP_PASSWORD_FILE
                       (asked for in a terminal; otherwise one is
                       made and left in secrets/first-password.txt)
  --locale sr|en       the language that account starts in        MP_SETUP_LOCALE  en, or sr on a
                                                                                   Serbian machine
  --timezone ZONE      the time zone its days are counted in,     MP_SETUP_TIMEZONE  this machine's
                       by name (Europe/Paris, America/New_York)                    (UTC if unknown)
                       Both are changed later in the app, under Settings (Podešavanja).
  --yes, -y            ask nothing
  --adopt              use the volumes of a stack of that name that this folder never started

For a second copy on one machine, or when a default does not fit:
  --name NAME          the stack's name: prefix of its containers,     MP_NAME          mp
                       networks, images and volumes
  --preview-port N     port of ./mp web-preview on this machine        MP_PREVIEW_PORT  8096
  --bind ADDRESS       where the site's port listens; 0.0.0.0 lets     MP_BIND          127.0.0.1
                       other machines on your network in
  --uid N --gid N      the user the PHP containers run as              MP_UID MP_GID    you
  --subnet A.B.C       first of three /24 networks in a row for the    MP_SUBNET        10.0.250
                       AI worker                                                        (or the next free)
  --node container|host   build web/ in a container, or with the       MP_NODE          container
                       Node on this machine

Behind a reverse proxy that ends TLS (docker/reverse-proxy.example.conf), with --url https://...:
  --proxy-network NET  the proxy's Docker network, which the stack's   MP_PROXY_NETWORK
                       nginx joins (compose.proxy.yaml)
  --trusted-proxy IP   the proxy's address on it (or its network, a    MP_TRUSTED_PROXY
                       /16 at most): whose X-Forwarded-For is believed

  --no-foods           do not download the USDA food catalogue (7 MB) now

Strava or Garmin: a terminal is asked on the run that makes the account. Otherwise, or later:
./mp strava sets Strava up (a script gives it two lines on standard input); Garmin needs only
its key, pasted in the app.
EOF
}

INTERACTIVE=0

# ask <question> <default> -> the answer on stdout (the default when not interactive or empty)
ask() {
  local answer=""
  if [ "$INTERACTIVE" = 1 ]; then
    printf '%s [%s]: ' "$1" "$2" >&2
    IFS= read -r answer || true
  fi
  echo "${answer:-$2}"
}

# pick <KEY> <option value> <fallback>: the option, else the environment, else mp.env, else the fallback
pick() {
  local env="ENV_$1"
  if [ -n "$2" ]; then echo "$2"; elif [ -n "${!env}" ]; then echo "${!env}"; elif [ -n "${!1}" ]; then echo "${!1}"; else echo "$3"; fi
}

port_in_use() { (exec 9<> "/dev/tcp/127.0.0.1/$1") 2> /dev/null; }

# "a.b.c.d/len" -> first and last address as integers (CIDR_LO, CIDR_HI)
cidr_range() {
  local ip="${1%/*}" len="${1#*/}" a b c d
  IFS=. read -r a b c d << EOF
$ip
EOF
  CIDR_LO=$(((a << 24) + (b << 16) + (c << 8) + d))
  CIDR_HI=$((CIDR_LO + (1 << (32 - len)) - 1))
}

# 0 when none of the three /24s from <a.b.c> overlaps a Docker network of another stack.
subnet_free() {
  local base="$1" taken="$2" a b c i net lo hi
  IFS=. read -r a b c << EOF
$base
EOF
  [ "$c" -le 253 ] || return 1
  for i in 0 1 2; do
    cidr_range "$a.$b.$((c + i)).0/24"
    lo="$CIDR_LO"; hi="$CIDR_HI"
    for net in $taken; do
      cidr_range "$net"
      if [ "$lo" -le "$CIDR_HI" ] && [ "$CIDR_LO" -le "$hi" ]; then return 1; fi
    done
  done
}

# The IPv4 subnets of every Docker network that is not this stack's own.
foreign_subnets() {
  local ids
  ids="$("${DOCKER[@]}" network ls -q --filter driver=bridge)"
  [ -n "$ids" ] || return 0
  # shellcheck disable=SC2086
  "${DOCKER[@]}" network inspect $ids --format '{{.Name}} {{range .IPAM.Config}}{{.Subnet}} {{end}}' \
    | awk -v name="$MP_NAME" '$1 != name && index($1, name "-") != 1 { for (i = 2; i <= NF; i++) if ($i ~ /^[0-9.]+\/[0-9]+$/) print $i }'
}

# mp.env: mp.env.example (the comments that explain each setting) with this stack's values.
write_settings() {
  local tmp="$SETTINGS.$$" line key
  [ -f "$ROOT/mp.env.example" ] || die "mp.env.example is missing from this folder: mp.env is written from it"
  while IFS= read -r line || [ -n "$line" ]; do
    key="${line%%=*}"
    if is_setting "$key"; then line="$key=${!key}"; fi
    printf '%s\n' "$line"
  done < "$ROOT/mp.env.example" > "$tmp"
  for key in $SETTING_KEYS; do
    grep -q "^$key=" "$tmp" || { rm -f "$tmp"; die "mp.env.example has no $key= line"; }
  done
  mv -f "$tmp" "$SETTINGS"
}

# How many real accounts there are. The browser checks' throwaways do not count: the same shape
# as E2eUserCommand::THROWAWAY.
account_count() {
  dc exec -T postgres sh -c 'psql -X -At -U "$POSTGRES_USER" -d "$POSTGRES_DB"' << 'SQL'
select count(*) from users where email !~ '^e2e-[a-z0-9][a-z0-9.-]{0,120}@example\.com$';
SQL
}

# The account of whoever runs this stack: <email> <file holding its password> <language> <time
# zone>. The password travels on standard input, never as an argument. (The app has one account;
# mp:user-create refuses a second.)
create_account() {
  local out
  # the command's own words fit a password typed at its prompt; when it refuses, they say why
  if out="$(dc exec -T app php artisan mp:user-create "$1" --locale="$3" --timezone="$4" --password-stdin < "$2" 2>&1)"; then
    echo "Created the account $1 (language $3, time zone $4)."
  else
    echo "$out" >&2
    return 1
  fi
}

# A time zone's name as it is written: Area/City, a third part at most, or one word (UTC).
zone_shape() { matches "$1" '^[A-Za-z][A-Za-z0-9_+-]*(/[A-Za-z0-9_+-]+){0,2}$'; }

# Whether PHP knows a time zone by that name: the list the app holds an account's zone to
# (User::TIMEZONE_RULE), older spellings included.
timezone_known() {
  zone_shape "$1" || return 1
  dc exec -T app php -r 'exit(in_array($argv[1], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) ? 0 : 1);' -- "$1" < /dev/null
}

# This machine's time zone by name, or UTC when it does not say: TZ, then /etc/timezone, then
# where /etc/localtime points (Linux and macOS both keep it under a folder called zoneinfo).
machine_timezone() {
  local zone="${TZ:-}"
  zone="${zone#:}"
  if ! zone_shape "$zone" && [ -r /etc/timezone ]; then IFS= read -r zone < /etc/timezone || true; fi
  if ! zone_shape "$zone" && [ -L /etc/localtime ]; then
    zone="$(readlink /etc/localtime 2> /dev/null || true)"
    case "$zone" in *zoneinfo/*) zone="${zone##*zoneinfo/}" ;; *) zone="" ;; esac
    zone="${zone#posix/}"
    zone="${zone#right/}"
  fi
  zone_shape "$zone" || zone=UTC
  case "$zone" in Etc/UTC | Etc/UCT | Etc/Universal | Etc/Zulu | UCT | Universal | Zulu) zone=UTC ;; esac
  echo "$zone"
}

# The app speaks Serbian and English: sr on a machine set to Serbian, en everywhere else.
machine_locale() {
  case "$(lower "${LC_ALL:-${LC_MESSAGES:-${LANG:-}}}")" in sr*) echo sr ;; *) echo en ;; esac
}

# Asks for a password twice, hidden; prints it. Empty: the caller makes one.
ask_password() {
  local first second
  while :; do
    printf 'Choose a password (or just Enter, and one is made for you): ' >&2
    IFS= read -r -s first || true
    echo >&2
    [ -n "$first" ] || return 0
    printf 'Once more: ' >&2
    IFS= read -r -s second || true
    echo >&2
    if [ "$first" = "$second" ]; then printf '%s\n' "$first"; return 0; fi
    echo "They differ; again." >&2
  done
}

# <email> <password file> <language> <time zone>: each as it was given, or empty. The language and
# the time zone the account starts with are this machine's unless given, and asked in a terminal.
setup_account() {
  local email="$1" password_file="$2" locale="$3" zone="$4" answer
  if [ "$(account_count)" != 0 ]; then
    echo "An account exists already: nothing to create."
    [ -z "$locale$zone" ] || echo "Its language and time zone are changed in the app, under Settings (Podešavanja): --locale and --timezone are for a new account."
    ACCOUNT_NOTE="the account you already have"
    return 0
  fi
  if [ -z "$email" ] && [ "$INTERACTIVE" = 1 ]; then email="$(ask "Your e-mail address (the sign-in name)" "")"; fi
  if [ -z "$email" ]; then
    echo "No e-mail address given: no account was created."
    ACCOUNT_NOTE="no account yet: ./mp setup --email you@example.com"
    return 0
  fi
  if [ -z "$locale" ]; then
    locale="$(machine_locale)"
    while [ "$INTERACTIVE" = 1 ]; do
      answer="$(ask "Language of the app: sr (srpski) or en (English)" "$locale")"
      case "$answer" in sr | en) locale="$answer"; break ;; esac
      echo "sr or en; again." >&2
    done
  fi
  if [ -n "$zone" ]; then
    timezone_known "$zone" || die "setup: --timezone '$zone' is not a time zone the app knows; give its name, such as Europe/Paris, America/New_York or UTC"
  else
    zone="$(machine_timezone)"
    timezone_known "$zone" || zone=UTC
    while [ "$INTERACTIVE" = 1 ]; do
      answer="$(ask "Your time zone (your days begin at its midnight)" "$zone")"
      if timezone_known "$answer"; then zone="$answer"; break; fi
      echo "The app knows no time zone called '$answer'; a name such as Europe/Paris, America/New_York or UTC. Again." >&2
    done
  fi
  if [ -n "$password_file" ]; then
    password_file="$(abs_path "$password_file")"
    [ -f "$password_file" ] || die "setup: --password-file $password_file is not a file"
    create_account "$email" "$password_file" "$locale" "$zone"
    ACCOUNT_NOTE="$email, with the password in the file you gave"
    ACCOUNT_STARTS="$locale $zone"
    return 0
  fi
  # a password typed here lives in a folder of its own until the account exists; one made here
  # stays, in secrets/first-password.txt (yours alone, never printed)
  local dir="$ROOT/.cache/account.$$" typed=""
  rm -rf "$dir"
  (umask 077; mkdir -p "$dir")
  # shellcheck disable=SC2064
  trap "rm -rf '$dir'" EXIT
  while :; do
    if [ "$INTERACTIVE" = 1 ]; then typed="$(ask_password)"; fi
    if [ -n "$typed" ]; then
      (umask 077; printf '%s\n' "$typed" > "$dir/password")
    else
      # one line and nothing after it
      (umask 077; printf '%s\n' "$(rand_hex 12)" > "$dir/password")
    fi
    if create_account "$email" "$dir/password" "$locale" "$zone"; then break; fi
    # the command said why (a password the app finds too weak, an address it cannot take)
    [ -n "$typed" ] || { rm -rf "$dir"; return 1; }
    echo "Not created; again." >&2
  done
  if [ -n "$typed" ]; then
    ACCOUNT_NOTE="$email, with the password you chose"
  else
    mv -f "$dir/password" secrets/first-password.txt
    ACCOUNT_NOTE="$email, with the password in secrets/first-password.txt (made for you: change it
           under Settings (Podešavanja), then delete the file)"
  fi
  ACCOUNT_STARTS="$locale $zone"
  rm -rf "$dir"
  trap - EXIT
}

# The site answers on this machine: its own health route, through the stack's nginx. Asked once,
# or for up to <seconds> when php-fpm has just been restarted.
check_site() {
  local code="" address="$MP_BIND" left="${1:-0}"
  if [ "$address" = 0.0.0.0 ]; then address=127.0.0.1; fi
  while :; do
    code="$(http_status "$address" "$MP_HTTP_PORT" "$URL_HOST" /api/v1/health 2> /dev/null || true)"
    if [ "$code" = 200 ] || [ "$left" -le 0 ]; then break; fi
    left=$((left - 1))
    sleep 1
  done
  [ "$code" = 200 ] || die "the stack is up, but http://$address:$MP_HTTP_PORT/api/v1/health answers '${code:-nothing}': ./mp logs"
  echo "http://$address:$MP_HTTP_PORT/api/v1/health answers 200"
}

# Which start of Horizon's container is running ("<id> <when it started>"); nothing when none is.
workers_started() {
  "${DOCKER[@]}" inspect --format '{{if .State.Running}}{{.Id}} {{.State.StartedAt}}{{end}}' "${MP_NAME}-queue" 2> /dev/null || true
}

# Horizon keeps the code it started with, so after an update it is told to finish and exit
# (horizon:terminate) and Docker starts its container again (restart: unless-stopped). A job in
# hand is finished first, however long it takes (a sync may run for minutes), and the jobs that
# wait stay in Redis for the new workers: nothing is cut off, which a plain restart, killed after
# compose's 60 seconds, cannot promise. The scheduler starts a new PHP process every minute and
# php-fpm rereads a changed file, so neither needs this.
restart_workers() {
  local before="$1" now="" i
  if ! dc exec -T queue php artisan horizon:terminate > /dev/null < /dev/null; then
    echo "Horizon did not take the request; restart them yourself: ./mp compose restart queue"
    return 0
  fi
  for i in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20; do
    sleep 1
    now="$(workers_started)"
    if [ -n "$now" ] && [ "$now" != "$before" ]; then
      echo "restarted: they run the code that is here now, and no queued job was lost"
      return 0
    fi
  done
  echo "told to restart: they are finishing the job in hand first and load the new code when it is done"
}

# 1 while ./mp restore runs setup for its first half: built, the database and Redis started, nothing more
RESTORING=0

setup() {
  local o_name="" o_url="" o_port="" o_preview="" o_bind="" o_uid="" o_gid="" o_subnet="" o_node=""
  local o_proxy_net="" o_trusted="" o_email="${MP_SETUP_EMAIL:-}" o_password_file="${MP_SETUP_PASSWORD_FILE:-}" yes=0 foods=1
  local o_locale="${MP_SETUP_LOCALE:-}" o_zone="${MP_SETUP_TIMEZONE:-}"
  while [ "$#" -gt 0 ]; do
    case "$1" in
      --name) o_name="${2:-}"; shift ;;
      --url) o_url="${2:-}"; shift ;;
      --port) o_port="${2:-}"; shift ;;
      --preview-port) o_preview="${2:-}"; shift ;;
      --bind) o_bind="${2:-}"; shift ;;
      --uid) o_uid="${2:-}"; shift ;;
      --gid) o_gid="${2:-}"; shift ;;
      --subnet) o_subnet="${2:-}"; shift ;;
      --node) o_node="${2:-}"; shift ;;
      --proxy-network) o_proxy_net="${2:-}"; shift ;;
      --trusted-proxy) o_trusted="${2:-}"; shift ;;
      --email) o_email="${2:-}"; shift ;;
      --password-file) o_password_file="${2:-}"; shift ;;
      --locale) o_locale="${2:-}"; shift ;;
      --timezone) o_zone="${2:-}"; shift ;;
      --no-foods) foods=0 ;;
      --adopt) ADOPT=1 ;;
      --yes | -y) yes=1 ;;
      --help | -h) setup_help; return 0 ;;
      *) die "setup: unknown option $1 (./mp setup --help)" ;;
    esac
    shift
  done
  if [ "$yes" = 0 ] && [ -t 0 ]; then INTERACTIVE=1; fi
  # now, not after the build: which zones exist is asked of the app's PHP once it is there
  case "$o_locale" in "" | sr | en) ;; *) die "setup: --locale is sr (Serbian) or en (English), got '$o_locale'" ;; esac
  [ -z "$o_zone" ] || zone_shape "$o_zone" || die "setup: --timezone is a time zone by its name, such as Europe/Paris, America/New_York or UTC (got '$o_zone')"

  step "Checking this machine"
  [ "$(id -u)" != 0 ] || [ -n "$o_uid$ENV_MP_UID" ] || die "run ./mp setup as the user that owns this folder, not as root (the containers run as that user)"
  # not beside a restore, which has stopped the app and sets the stack up itself (looked at, not
  # held: restore runs this very function)
  if [ "$RESTORING" = 0 ]; then
    lock_now "$RESTORE_ALONE" s \
      || die "setup: nothing was changed. A ./mp restore is running in this folder (it holds .cache/restore.lock) and sets the stack up itself: let it finish."
    lock_release
  fi
  local had_settings=1
  read_settings || had_settings=0
  MP_DOCKER="$(pick MP_DOCKER "" "")"
  find_docker
  [ "$had_settings" = 1 ] || no_settings
  echo "docker: ${DOCKER[*]} ($("${DOCKER[@]}" version --format '{{.Server.Version}}'), compose $("${DOCKER[@]}" compose version --short))"

  step "Settings (mp.env)"
  MP_NAME="$(pick MP_NAME "$o_name" mp)"
  local old_port="$MP_HTTP_PORT"
  MP_HTTP_PORT="$(pick MP_HTTP_PORT "$o_port" "")"
  if [ -z "$MP_HTTP_PORT" ]; then MP_HTTP_PORT="$(ask "Port for the site on this machine" 8095)"; fi
  # an address that was only "this machine, that port" follows the port when the port changes
  if [ "$MP_URL" = "http://localhost:$old_port" ] && [ "$MP_HTTP_PORT" != "$old_port" ]; then MP_URL=""; fi
  MP_URL="$(pick MP_URL "$o_url" "")"
  if [ -z "$MP_URL" ]; then
    # an api/.env that was here before mp.env knows the address, unless it is the example's own
    local known="http://localhost:$MP_HTTP_PORT" app_url=""
    if [ -f api/.env ] && app_url="$(env_value APP_URL)"; then
      case "$app_url" in "" | http://localhost | http://localhost:* | http://127.0.0.1 | http://127.0.0.1:*) ;; *) known="$app_url" ;; esac
    fi
    MP_URL="$(ask "Address you will open the app at" "$known")"
  fi
  MP_PREVIEW_PORT="$(pick MP_PREVIEW_PORT "$o_preview" "")"
  if [ -z "$MP_PREVIEW_PORT" ]; then
    MP_PREVIEW_PORT=8096
    if [ "$MP_PREVIEW_PORT" = "$MP_HTTP_PORT" ]; then MP_PREVIEW_PORT=8097; fi
  fi
  MP_BIND="$(pick MP_BIND "$o_bind" 127.0.0.1)"
  MP_UID="$(pick MP_UID "$o_uid" "$(id -u)")"
  MP_GID="$(pick MP_GID "$o_gid" "$(id -g)")"
  MP_NODE="$(pick MP_NODE "$o_node" container)"
  MP_PROXY_NETWORK="$(pick MP_PROXY_NETWORK "$o_proxy_net" "")"
  MP_TRUSTED_PROXY="$(pick MP_TRUSTED_PROXY "$o_trusted" "")"
  MP_COMPOSE_FILES="$(pick MP_COMPOSE_FILES "" "")"
  if [ -n "$MP_PROXY_NETWORK" ]; then
    case " $MP_COMPOSE_FILES " in *" compose.proxy.yaml "*) ;; *) MP_COMPOSE_FILES="${MP_COMPOSE_FILES:+$MP_COMPOSE_FILES }compose.proxy.yaml" ;; esac
  fi
  MP_PREVIEW_PEERS="$(pick MP_PREVIEW_PEERS "" "")"
  MP_AGENT_CPUS="$(pick MP_AGENT_CPUS "" "")"
  if [ -z "$MP_AGENT_CPUS" ]; then
    MP_AGENT_CPUS=2
    [ "$("${DOCKER[@]}" info --format '{{.NCPU}}')" -ge 2 ] || MP_AGENT_CPUS=1
  fi
  matches "$MP_NAME" '^[a-z][a-z0-9-]{0,30}$' || die "the name: lower-case letters, digits and dashes, starting with a letter (got '$MP_NAME')"
  guard
  MP_SUBNET="$(pick MP_SUBNET "$o_subnet" "")"
  local taken candidate
  taken="$(foreign_subnets)"
  if [ -z "$MP_SUBNET" ]; then
    for candidate in 250 246 242 238 234 230 226 222; do
      if subnet_free "10.0.$candidate" "$taken"; then MP_SUBNET="10.0.$candidate"; break; fi
    done
    [ -n "$MP_SUBNET" ] || die "no free 10.0.x.0/24 networks found for the AI worker: choose three in a row yourself with --subnet A.B.C"
  fi
  check_settings
  subnet_free "$MP_SUBNET" "$taken" || die "the networks $MP_SUBNET.0/24 and the two after it overlap a Docker network on this machine: choose others with --subnet A.B.C"
  local running=""
  running="$("${DOCKER[@]}" ps -q --filter "name=^${MP_NAME}-nginx\$")"
  if [ -z "$running" ]; then
    local port
    for port in "$MP_HTTP_PORT" "$MP_PREVIEW_PORT"; do
      ! port_in_use "$port" || die "port $port is in use on this machine: choose another (--port, --preview-port)"
    done
  fi
  if [ "$URL_SCHEME" = https ] && [ -z "$MP_PROXY_NETWORK" ]; then
    echo "note: $MP_URL is https, and the stack itself speaks plain http on 127.0.0.1:$MP_HTTP_PORT: a reverse"
    echo "      proxy must end TLS in front of it (docker/reverse-proxy.example.conf, --proxy-network)."
  fi
  write_settings
  write_stack_env
  STACK_READY=0
  stack
  claim
  if [ "$had_settings" = 1 ]; then echo "mp.env kept, with what you passed:"; else echo "mp.env written:"; fi
  echo "  name $MP_NAME   address $MP_URL   site $MP_BIND:$MP_HTTP_PORT   previews 127.0.0.1:$MP_PREVIEW_PORT"
  echo "  user $MP_UID:$MP_GID   AI networks $MP_SUBNET.0/24 and the next two   web build: $MP_NODE"

  step "Secrets and api/.env"
  ensure_env
  check_modes
  nginx_check
  echo "ready (existing files are never replaced); nginx's configuration passes its test"

  step "Building the images (the first time takes a few minutes)"
  dc build

  # every time: it also writes the class map again, which a pull that removed classes needs
  step "PHP packages (composer install)"
  dc --profile tools run --rm -T composer install --no-interaction --prefer-dist --no-progress

  step "The web app (npm ci, vite build)"
  local built=""
  if command -v git > /dev/null 2>&1 && git rev-parse HEAD > /dev/null 2>&1 && [ -z "$(git status --porcelain -- web theme 2> /dev/null)" ]; then
    built="$(git rev-parse HEAD:web HEAD:theme 2> /dev/null | tr '\n' ' ')"
  fi
  if [ -n "$built" ] && [ -f web/dist/index.html ] && [ "$built" = "$(cat .cache/web-build 2> /dev/null || true)" ]; then
    echo "up to date"
  else
    rm -f .cache/web-build
    web_deps
    web_run npx vite build --logLevel warn
    if [ -n "$built" ]; then echo "$built" > .cache/web-build; fi
  fi

  # ./mp restore goes on from here. The database in this stack is about to be replaced whole: it
  # is not migrated first (one that no longer migrates is a reason to restore), and the app and
  # its workers start only once the backup's is in place.
  if [ "$RESTORING" = 1 ]; then
    step "Starting the database"
    redis_volumes always
    dc up -d --wait postgres redis redis-sessions
    dc exec -T postgres /docker-entrypoint-initdb.d/01-app-role.sh
    return 0
  fi

  step "Starting the stack"
  local workers
  workers="$(workers_started)"
  redis_volumes always
  dc up -d --wait

  step "The database (roles, migrations, the exercise catalogue)"
  dc exec -T postgres /docker-entrypoint-initdb.d/01-app-role.sh
  dc exec -T app sh -c 'umask 027; php artisan migrate --force && php artisan db:seed --force'

  # workers that ran before this setup and were not made anew by it still hold the old code
  if [ -n "$workers" ] && [ "$workers" = "$(workers_started)" ]; then
    step "The background workers"
    restart_workers "$workers"
  fi

  step "The food catalogue"
  if [ "$foods" = 0 ]; then
    echo "skipped (--no-foods). Later: ./mp artisan mp:catalogue-usda --download"
  elif [ -f api/storage/app/catalogue/usda/last-import.json ]; then
    echo "USDA FoodData Central was imported before (again: ./mp artisan mp:catalogue-usda --download)"
  elif dc exec -T app sh -c 'umask 027; php artisan mp:catalogue-usda --download'; then
    :
  else
    echo "The download did not work (no network?); the app runs without it. Later: ./mp artisan mp:catalogue-usda --download"
  fi

  step "Your account"
  ACCOUNT_NOTE=""
  ACCOUNT_STARTS=""
  setup_account "$o_email" "$o_password_file" "$o_locale" "$o_zone"
  local starts=""
  if [ -n "$ACCOUNT_STARTS" ]; then
    case "${ACCOUNT_STARTS%% *}" in sr) starts="Serbian" ;; *) starts="English" ;; esac
    starts="
           The app starts in $starts, in the time zone ${ACCOUNT_STARTS#* }; both are changed
           under Settings (Podešavanja)."
  fi

  # The run that made the account asks, on a terminal, one thing more: where its activities come
  # from. Strava needs its application's credentials here (the same routine as ./mp strava);
  # Garmin needs nothing outside the app. Any other run asks nothing: later is ./mp strava.
  local chosen=later answer
  if [ -n "$ACCOUNT_STARTS" ] && [ "$INTERACTIVE" = 1 ]; then
    step "Your activities"
    while :; do
      answer="$(lower "$(ask "Where they come from: strava, garmin, or later" later)")"
      case "$answer" in
        strava)
          strava_credentials
          if [ "$STRAVA_SET" = 1 ]; then chosen=strava; fi
          break
          ;;
        garmin)
          chosen=garmin
          break
          ;;
        later) break ;;
      esac
      echo "strava, garmin or later; again." >&2
    done
  fi
  # What is said of each source below: the one that was chosen, or both. Strava's line follows
  # what secrets/strava.env holds, whichever run put it there.
  local sources=""
  if [ "$chosen" != garmin ]; then
    if strava_configured; then
      sources="  Strava   Connect your account at $MP_URL/settings/strava"
    else
      sources="  Strava   Run ./mp strava: it says where to create your Strava API application and asks
           for its Client ID and Client Secret. Then connect at $MP_URL/settings/strava"
    fi
    sources="$sources
           New activities arrive within the hour; no webhook is needed."
  fi
  if [ "$chosen" != strava ]; then
    sources="${sources:+$sources
}  Garmin   Experimental: paste your Garmin Personal API key at $MP_URL/settings/garmin
           (the screen links to where you make one)."
    [ "$chosen" = garmin ] || sources="$sources One source is active at a time:
           connecting Garmin disconnects Strava."
  fi

  step "Checking the site"
  check_site

  cat << EOF

MyPerformance is running.

  Open     $MP_URL   (exactly this address: the app knows itself by it)
  Sign in  $ACCOUNT_NOTE$starts
           Two-step verification is off until you turn it on under Settings (Podešavanja).
           Locked out later: ./mp artisan mp:user-reset-password (a temporary password) and
           ./mp artisan mp:user-reset-2fa (two-step verification off) let you back in.

Next, as you need them:
$sources
  Coach    The AI coach runs on your own Claude subscription: run "claude setup-token" on your
           computer and paste the token (or an Anthropic API key) at $MP_URL/settings/ai
  Map      Routes are drawn on a plain ground until you add the map of where you train:
           ./mp basemap --bbox <west,south,east,north>   (degrees, e.g. $BASEMAP_EXAMPLE)
  Foods    Packaged products with barcodes (Open Food Facts, a 1.5 GB download filtered as it
           streams): ./mp artisan mp:catalogue-off --download
  Later    ./mp up, ./mp down, ./mp logs; after "git pull": ./mp setup again. ./mp backup puts
           everything you would miss in one private file. ./mp help lists everything.
EOF
}

cmd="${1:-help}"
shift || true

case "$cmd" in
  setup) setup "$@" ;;
  up) up "$@" ;;
  down) dc --profile tools --profile smoke down "$@" ;; # every service's, so `down -v` leaves no volume
  build) stack; guard; ensure_env; claim; dc build "$@" ;;
  ps) dc ps "$@" ;;
  logs) dc logs --tail=200 "$@" ;;
  compose) dc "$@" ;;
  artisan) artisan "$@" ;;
  composer) stack; guard; ensure_env; claim; dc --profile tools run --rm $(tty_flag) composer "$@" ;;
  test)
    # Without a terminal Pest gets an empty standard input: a command under test that reads it
    # would wait for ever on one that stays open and silent (a CI runner's, an agent's).
    if [ -t 0 ] && [ -t 1 ]; then
      dc exec app ./vendor/bin/pest "$@"
    else
      dc exec -T app ./vendor/bin/pest "$@" < /dev/null
    fi
    ;;
  web-build) web_deps; web_run npm run build ;;
  web-check) web_deps; web_run npm run typecheck ;;
  e2e) e2e "$@" ;;
  sh) svc="${1:-app}"; dc exec $(tty_flag) "$svc" sh ;;
  psql) dc exec $(tty_flag) postgres sh -c 'exec psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" "$@"' sh "$@" ;;
  db-roles) dc exec -T postgres /docker-entrypoint-initdb.d/01-app-role.sh ;;
  backup) backup "$@" ;;
  restore) restore "$@" ;;
  nginx-reload)
    nginx_check
    dc exec -T mp-nginx sh -c '. /docker-entrypoint.d/18-mp/preview-peer.envsh && /docker-entrypoint.d/20-envsubst-on-templates.sh && nginx -t && nginx -s reload'
    ;;
  strava) strava "$@" ;;
  basemap) basemap "$@" ;;
  web-preview) web_preview "$@" ;;
  shots) shots "$@" ;;
  preview-clean) preview_clean "$@" ;;
  ai-smoke)
    host_node ai-smoke
    if [ "${1:-}" = list ]; then
      node agent/test/smoke-run.mjs list
    else
      export_stack
      ensure_env
      smoke_lock x node agent/test/smoke-run.mjs "$@"
    fi
    ;;
  ai-netcheck) host_node ai-netcheck; export_stack; node agent/test/netcheck-run.mjs "$@" ;;
  ai-test)
    if command -v node > /dev/null 2>&1; then
      (cd agent && node --test test/unit/*.test.mjs)
    else
      dc --profile tools run --rm --no-deps -T -w /repo/agent node sh -c 'node --test test/unit/*.test.mjs'
    fi
    ;;
  # for the Node tools: one synthetic season for a throwaway, one at a time
  _demo-seed) demo_seed "$@" ;;
  help | -h | --help) awk 'NR > 1 && /^#/ { print } /^set -euo/ { exit }' "$0" | sed 's/^# \{0,1\}//' ;;
  *) echo "unknown command: $cmd (./mp help)" >&2; exit 2 ;;
esac
