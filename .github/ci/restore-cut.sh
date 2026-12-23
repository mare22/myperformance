#!/usr/bin/env bash
# restore-cut.sh <archive> <log> late|early [restore options...]
#   ./mp restore --yes <archive> with the client that sends the dump to the database killed
#   while the database has the load in hand, as a lost connection to Docker would end it: the
#   psql in the container goes on without it.
#     late    when everything has been sent: the load is committed behind the client's back
#     early   with most of the dump still to come: the load ends without a commit
#   The moment is held, not timed. A session of this script holds the advisory lock every load
#   waits for at its start, and the client is killed while the load waits there. The restore
#   then ends what holds that lock itself, as it ends what a failed client leaves behind: here
#   this script's session, after which the load goes on to its end.
#   While the moment is held, a second restore, a backup and a setup in the folder must be
#   turned away, and the script itself is sent a kill, which it must answer with its "wait"
#   line and outlive.
#   Prints restore's exit status; what restore said is in <log>. Run in the stack's folder.
set -Eeuo pipefail
archive="$1" log="$2" when="$3"
shift 3
case "$when" in late | early) ;; *) echo "usage: restore-cut.sh <archive> <log> late|early [restore options...]" >&2; exit 2 ;; esac

lock="$(sed -n 's/^RESTORE_LOCK=\([0-9][0-9]*\).*/\1/p' mp)"
[ -n "$lock" ]
postgres="$(sed -n 's/^MP_NAME=//p' mp.env)-postgres"
# docker itself, not ./mp: a second ./mp beside the restore would write the stack's env file under it
sql() { docker exec "$postgres" sh -c 'psql -X -At -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "$1"' sh "$1"; }
let_go() { sql "select pg_terminate_backend(pid) from pg_stat_activity where application_name = 'ci-hold'" > /dev/null 2>&1 || true; }
trap let_go EXIT
trap 'cat "$log" "$log.beside" >&2 2> /dev/null || true' ERR

docker exec -e PGAPPNAME=ci-hold "$postgres" sh -c 'psql -X -q -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "select pg_advisory_lock($1)" -c "select pg_sleep(3600)"' sh "$lock" > /dev/null 2>&1 &
holder=$!
held=0
for _ in $(seq 1 30); do
  if [ "$(sql "select count(*) from pg_stat_activity where application_name = 'ci-hold' and query like '%pg_sleep%'")" = 1 ]; then held=1; break; fi
  sleep 1
done
[ "$held" = 1 ]

./mp restore --yes "$@" "$archive" > "$log" 2>&1 &
restore=$!

# pg_restore reads the dump to its end before it ends: once it is gone, everything was sent
reading() { docker exec "$postgres" sh -c 'for comm in /proc/[0-9]*/comm; do read -r name < "$comm" 2> /dev/null || continue; [ "$name" != pg_restore ] || exit 0; done; exit 1'; }
waits="select count(*) from pg_stat_activity where wait_event_type = 'Lock' and wait_event = 'advisory' and query like '%pg_advisory_xact_lock($lock)%'"
caught=0
for _ in $(seq 1 900); do
  kill -0 "$restore" 2> /dev/null || break
  if [ "$(sql "$waits" 2> /dev/null || echo 0)" = 1 ]; then
    if [ "$when" = early ]; then
      # most of the dump is still on this side: it does not fit in what lies between
      reading
      caught=1
      break
    elif ! reading; then
      caught=1
      break
    fi
  fi
  sleep 1
done
if [ "$caught" = 0 ]; then
  echo "restore-cut: the load never waited for the lock" >&2
  false
fi

# Beside a restore that is running, another restore, a backup and a setup are turned away before
# they read or write anything of the stack.
turned_away() {
  local status=0
  ./mp "$@" > "$log.beside" 2>&1 || status=$?
  [ "$status" != 0 ] && grep -q 'running in this folder (it holds .cache/restore.lock)' "$log.beside"
}
turned_away restore --yes "$archive"
turned_away backup
turned_away setup --yes
rm -f "$log.beside"

# A kill of the script itself, while the database has the load, is answered with one line and
# not obeyed (Ctrl-C is the same line; a background job like this one cannot be sent it).
kill -TERM "$restore"
told=0
for _ in $(seq 1 30); do
  if grep -q 'never left half-way: wait' "$log"; then told=1; break; fi
  sleep 1
done
[ "$told" = 1 ]
kill -0 "$restore"

# the client alone: the docker command that carries the load's first statements in its arguments
pkill -KILL -f 'compose.* exec .*RESTORE_OPEN='
# The session that holds the lock is ended by the restore, not by this script (which lets go
# only when it ends, whatever happened).
ended=0
for _ in $(seq 1 60); do
  if [ "$(sql "select count(*) from pg_stat_activity where application_name = 'ci-hold'" 2> /dev/null || echo 1)" = 0 ]; then ended=1; break; fi
  sleep 1
done
[ "$ended" = 1 ]
wait "$holder" 2> /dev/null || true
status=0
wait "$restore" || status=$?
echo "$status"
