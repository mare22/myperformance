#!/usr/bin/env bash
# queue.sh waiting    how many jobs wait on the default queue
# queue.sh locks      the keys of the locks unique jobs hold (one that waits holds its lock until
#                     it starts), one a line
# queue.sh pause      tell Horizon to take no job, and wait until it says it is paused
# Run in the stack's folder.
set -euo pipefail
case "${1:-}" in
  waiting)
    ./mp compose exec -T redis sh -c 'for key in $(redis-cli --scan --pattern "*queues:default"); do redis-cli llen "$key"; done' \
      | awk '{ n += $1 } END { print n + 0 }'
    ;;
  locks)
    # beside the queue, in the same Redis database
    ./mp compose exec -T redis redis-cli --scan --pattern '*laravel_unique_job*'
    ;;
  pause)
    ./mp compose exec -T queue php artisan horizon:pause > /dev/null
    for _ in $(seq 1 20); do
      # horizon:status ends with 1 when paused, which is what is waited for here
      case "$(./mp compose exec -T queue php artisan horizon:status || true)" in *paused*) exit 0 ;; esac
      sleep 1
    done
    echo "Horizon did not pause" >&2
    exit 1
    ;;
  *)
    echo "usage: queue.sh waiting|locks|pause" >&2
    exit 2
    ;;
esac
