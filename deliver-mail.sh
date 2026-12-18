#!/usr/bin/env bash
#
# Delivers the next of the held-back demo emails, as if a customer had just
# sent it, so you can watch it arrive in the app.
#
#   ./deliver-mail.sh      deliver one
#   ./deliver-mail.sh 3    deliver the next three
#
# Some are new conversations; some answer ones already in the demo and bring
# them back from pending or snoozed. ./setup.sh --fresh puts them all back.

set -euo pipefail
cd "$(dirname "$0")"

count=${1:-1}
case "$count" in
    ''|*[!0-9]*) echo "Usage: ./deliver-mail.sh [how many]" >&2; exit 1 ;;
esac

if [ -z "$(docker compose ps -q app 2>/dev/null)" ]; then
    echo "The API is not running. Run ./setup.sh first." >&2
    exit 1
fi

for _ in $(seq 1 "$count"); do
    docker compose exec -T app php artisan demo:deliver
done
