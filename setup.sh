#!/usr/bin/env bash
#
# Takes a fresh clone of helpdesk-api to a running, seeded API.
#
#   ./setup.sh           set up, or bring an existing setup up to date
#   ./setup.sh --fresh   the same, but wipe the database and reseed the demo
#
# Safe to run again at any point: every step checks what is already there.
# Needs Docker with Compose v2, mkcert and curl on this machine, and sudo once
# to add the local hostnames to /etc/hosts. Nothing else is installed on the
# host; PHP, Composer and every service run in containers.
#
# Run this before helpdesk-web's own setup.sh, which expects the API to be up.

set -euo pipefail
cd "$(dirname "$0")"

HOSTS="helpdesk.test acme.helpdesk.test globex.helpdesk.test"
CERT_DIR="docker/nginx/certs"
FRESH=false

for arg in "$@"; do
    case "$arg" in
        --fresh) FRESH=true ;;
        -h|--help) sed -n '2,13p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "Unknown option: $arg (try --help)" >&2; exit 1 ;;
    esac
done

step() { printf '\n\033[1;34m==>\033[0m \033[1m%s\033[0m\n' "$*"; }
note() { printf '    %s\n' "$*"; }
fail() { printf '\n\033[1;31mSetup stopped:\033[0m %s\n' "$*" >&2; exit 1; }

# Replaces KEY=... in .env, or appends it. Portable across GNU and BSD sed.
set_env() {
    if grep -q "^$1=" .env; then
        sed -i.bak "s|^$1=.*|$1=$2|" .env && rm -f .env.bak
    else
        printf '%s=%s\n' "$1" "$2" >> .env
    fi
}

# The value of KEY in .env, or nothing when it is absent or commented out.
env_value() { { grep "^$1=" .env || true; } | head -1 | cut -d= -f2-; }

# Polls a command until it succeeds, with a dot every two seconds.
wait_for() {
    local label=$1 timeout=$2; shift 2
    printf '    waiting for %s ' "$label"
    for _ in $(seq 1 $((timeout / 2))); do
        if "$@" >/dev/null 2>&1; then printf ' ready\n'; return 0; fi
        printf '.'; sleep 2
    done
    printf '\n'
    fail "$label did not become ready within ${timeout}s. 'docker compose logs' may say why."
}

# ---------------------------------------------------------------------------
step "Checking this machine"

command -v docker >/dev/null || fail "Docker is not installed: https://docs.docker.com/get-docker/"
docker info >/dev/null 2>&1 || fail "Docker is installed but not reachable. Is it running, and can this user use it?"
docker compose version >/dev/null 2>&1 || fail "Docker Compose v2 ('docker compose') is needed."
command -v curl >/dev/null || fail "curl is needed."
command -v mkcert >/dev/null || fail "mkcert is needed for local HTTPS: https://github.com/FiloSottile/mkcert#installation
    (On Linux, install libnss3-tools too, so browsers trust the certificate.)"
note "Docker, Compose, mkcert and curl found."

# ---------------------------------------------------------------------------
step "Preparing .env"

if [ ! -f .env ]; then
    cp .env.example .env
    note "Created .env from .env.example."
else
    note ".env already exists; keeping it."
fi

# The containers run as this user, so files they write here belong to it.
set_env HOST_UID "$(id -u)"
set_env HOST_GID "$(id -g)"

if [ "$(env_value MAIL_INBOUND_SECRET)" = "generate-a-long-random-string" ] || [ -z "$(env_value MAIL_INBOUND_SECRET)" ]; then
    set_env MAIL_INBOUND_SECRET "$(openssl rand -hex 32 2>/dev/null || LC_ALL=C tr -dc 'a-f0-9' </dev/urandom | head -c 64)"
    note "Generated MAIL_INBOUND_SECRET."
fi

# ---------------------------------------------------------------------------
step "Checking ports"

# Only when the stack is down: once it is up, these ports are held by it.
if [ -z "$(docker compose ps -q 2>/dev/null)" ]; then
    busy=""
    in_use() { (exec 3<>"/dev/tcp/127.0.0.1/$1") 2>/dev/null; }

    if in_use 8443; then
        busy="$busy\n    8443 is in use, and the API needs it: stop whatever holds it."
    fi

    for spec in FORWARD_HTTP_PORT:8080 FORWARD_DB_PORT:3306 FORWARD_REDIS_PORT:6379 \
        FORWARD_RABBITMQ_PORT:5672 FORWARD_RABBITMQ_UI_PORT:15672 \
        FORWARD_MAILPIT_SMTP_PORT:1025 FORWARD_MAILPIT_PORT:8025 \
        FORWARD_MINIO_PORT:9002 FORWARD_MINIO_CONSOLE_PORT:9001 FORWARD_OPENSEARCH_PORT:9200; do
        name=${spec%%:*}
        port=$(env_value "$name")
        port=${port:-${spec##*:}}
        if in_use "$port"; then
            busy="$busy\n    $port is in use: set $name to a free port in .env."
        fi
    done

    [ -z "$busy" ] || fail "some ports this stack publishes are already taken.$(printf "$busy")
    Then run ./setup.sh again."
    note "All ports free."
else
    note "Stack already running; skipping."
fi

# ---------------------------------------------------------------------------
step "Local HTTPS certificate"

# Installs mkcert's local certificate authority into this machine's trust
# stores, so browsers accept the certificate. A no-op if already installed;
# may ask for a password the first time.
mkcert -install
if [ ! -f "$CERT_DIR/helpdesk.test.pem" ]; then
    "$CERT_DIR/generate.sh"
    note "Issued a certificate for helpdesk.test and *.helpdesk.test."
else
    note "Certificate already present."
fi

# ---------------------------------------------------------------------------
step "Hostnames in /etc/hosts"

missing=""
for host in $HOSTS; do
    grep -Eq "^[^#]*[[:space:]]$host([[:space:]]|$)" /etc/hosts || missing="$missing $host"
done

if [ -n "$missing" ]; then
    note "Adding:$missing"
    note "Each tenant is a subdomain, and /etc/hosts has no wildcards, so each"
    note "one needs a line. This needs sudo."
    {
        echo ""
        echo "# helpdesk (added by helpdesk-api/setup.sh)"
        echo "127.0.0.1 $HOSTS"
    } | sudo tee -a /etc/hosts >/dev/null
else
    note "Already there."
fi

# ---------------------------------------------------------------------------
step "Building images"

docker compose build

# ---------------------------------------------------------------------------
step "Starting the backing services"

docker compose up -d mariadb redis rabbitmq mailpit minio minio-init opensearch

# ---------------------------------------------------------------------------
step "Installing PHP dependencies"

# In a one-off container, before the worker and scheduler start: both run
# artisan, and without vendor/ they would only crash and restart until this
# finished.
docker compose run --rm --no-deps app composer install --no-interaction --prefer-dist --no-progress

if [ -z "$(env_value APP_KEY)" ]; then
    docker compose run --rm --no-deps app php artisan key:generate --force --no-interaction
fi

# ---------------------------------------------------------------------------
step "Waiting for the services"

wait_for "MariaDB" 120 docker compose exec -T mariadb healthcheck.sh --connect --innodb_initialized
wait_for "RabbitMQ" 120 docker compose exec -T rabbitmq rabbitmq-diagnostics -q ping
wait_for "OpenSearch" 180 sh -c "docker compose exec -T opensearch curl -sf 'localhost:9200/_cluster/health?wait_for_status=yellow&timeout=1s'"
wait_for "the attachment bucket" 60 sh -c '[ "$(docker inspect -f "{{.State.Status}} {{.State.ExitCode}}" helpdesk-minio-init)" = "exited 0" ]'

# ---------------------------------------------------------------------------
step "Starting the application"

docker compose up -d

# ---------------------------------------------------------------------------
if [ "$FRESH" = true ]; then
    step "Recreating the database and seeding the demo"
    # Emails sent before the reset answer conversations that no longer
    # exist, so Mailpit is emptied too.
    curl -sf -X DELETE "http://localhost:$(env_value FORWARD_MAILPIT_PORT | grep . || echo 8025)/api/v1/messages" >/dev/null || true
    docker compose exec -T app php artisan migrate:fresh --seed --force
else
    step "Migrating and seeding the demo"
    # Both are idempotent: the seeders skip what an earlier run created.
    docker compose exec -T app php artisan migrate --force
    docker compose exec -T app php artisan db:seed --force
fi

# A queue worker keeps the code it started with, so after an update it
# would go on running the old version until restarted.
docker compose restart worker scheduler >/dev/null

# ---------------------------------------------------------------------------
step "Checking the API answers"

wait_for "https://helpdesk.test:8443" 60 \
    curl -sf --cacert "$(mkcert -CAROOT)/rootCA.pem" https://helpdesk.test:8443/up

MAILPIT_PORT=$(env_value FORWARD_MAILPIT_PORT)

cat <<EOF

$(printf '\033[1;32m')The API is up.$(printf '\033[0m')

  API             https://helpdesk.test:8443
  Mailpit         http://localhost:${MAILPIT_PORT:-8025}   (every email the app sends)

Next, run setup.sh in your helpdesk-web clone for the web app.

Once both are up, ./deliver-mail.sh delivers the next of ten held-back
customer emails, so you can watch one arrive. ./setup.sh --fresh resets
everything to the starting demo.
EOF
