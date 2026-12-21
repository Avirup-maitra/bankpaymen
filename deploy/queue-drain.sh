#!/bin/bash
# Run once per minute from the deployment user's crontab, independently per queue.
set -eu
umask 0077
case "${1:-}" in
    reconciliation|default) queue=$1 ;;
    *) exit 2 ;;
esac
cd "$(dirname "$0")/.."
state="$HOME/.local/state/pay-transaction"
mkdir -p "$state"
exec 9>"$state/$queue.lock"
flock -n 9 || exit 0
exec >>"$state/$queue.log" 2>&1
umask 0007
/usr/bin/php8.3 artisan queue:work database --queue="$queue" --stop-when-empty --max-time=3600 --tries=3 --timeout=3600
touch "$state/$queue.ok"
