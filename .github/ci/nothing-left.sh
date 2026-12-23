#!/usr/bin/env bash
# nothing-left.sh <stack name>: fails when a container, volume or network of that stack is still
# on this machine (after `./mp down -v` there is none).
set -euo pipefail
name="$1"
left="$(
  docker ps -aq --filter "label=com.docker.compose.project=$name"
  docker volume ls -q --filter "label=com.docker.compose.project=$name"
  docker network ls -q --filter "label=com.docker.compose.project=$name"
)"
if [ -n "$left" ]; then
  echo "left behind after down -v:"
  echo "$left"
  exit 1
fi
echo "nothing of the stack \"$name\" is left: no container, volume or network"
