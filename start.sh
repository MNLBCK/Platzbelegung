#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")"
root="$(pwd -P)"
mkdir -p "$root/data"
pidfile="$root/data/server.pid"
logfile="$root/data/server.log"
router="$root/backend.php"

# Eine wiederverwendete PID darf keinen fremden Prozess beenden.
if [[ -s "$pidfile" ]]; then
  oldpid="$(cat "$pidfile")"
  if [[ "$oldpid" =~ ^[1-9][0-9]*$ ]] && [[ "$(ps -p "$oldpid" -o command= || true)" == *" -S 0.0.0.0:3210 $router" ]]; then
    kill "$oldpid"
    sleep 1
  fi
fi

nohup php -S 0.0.0.0:3210 "$router" > "$logfile" 2>&1 < /dev/null &
pid=$!
sleep 1
if ! kill -0 "$pid" 2>/dev/null; then
  cat "$logfile" >&2
  exit 1
fi
echo "$pid" > "$pidfile"
echo "Platzbelegung läuft auf http://localhost:3210 (PID $pid)"
