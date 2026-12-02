#!/bin/sh
set -eu

cd /var/www/html

if [ "$(id -u)" = "0" ]; then
    echo "wag.run does not run as root. Remove any 'user: root' override (the image runs as 82:82)." >&2
    exit 1
fi

# A database server must have a password. SQLite is a file and has none.
if [ "${DB_CONNECTION:-sqlite}" != "sqlite" ] && [ -z "${DB_PASSWORD:-}" ] && [ -z "${DB_URL:-}" ]; then
    echo "DB_PASSWORD is not set. Generate one and add it to your environment:" >&2
    echo "  echo \"DB_PASSWORD=\$(openssl rand -hex 24)\"" >&2
    exit 1
fi

# A new or empty volume needs Laravel's storage layout.
mkdir -p \
    storage/app/private \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    /tmp/cache \
    /tmp/nginx

# Without an APP_KEY in the environment, generate one on first run and keep it
# in the storage volume so later starts reuse it.
KEY_FILE=storage/app.key
if [ -z "${APP_KEY:-}" ]; then
    if [ ! -s "$KEY_FILE" ]; then
        (umask 077 && php -r 'echo "base64:".base64_encode(random_bytes(32));' > "$KEY_FILE")
        echo "Generated an APP_KEY and saved it in the storage volume ($KEY_FILE). Back it up." >&2
    fi
    APP_KEY="$(cat "$KEY_FILE")"
    export APP_KEY
fi

# The keys that sign API and MCP access tokens, kept in the storage volume.
# Changing them signs everyone's tokens out.
if [ -z "${PASSPORT_PRIVATE_KEY:-}" ] && [ ! -s storage/oauth-private.key ]; then
    php artisan passport:keys --no-interaction
    echo "Generated the API token signing keys and saved them in the storage volume. Back them up." >&2
fi

if [ "${DB_CONNECTION:-}" = "sqlite" ] && [ ! -e "$DB_DATABASE" ]; then
    mkdir -p "$(dirname "$DB_DATABASE")"
    touch "$DB_DATABASE"
fi

# Database workers check the jobs table every second. Workers on Valkey block
# inside Valkey until a job arrives (see block_for in config/queue.php), so
# they go straight back to waiting. This mirrors the queue default in
# config/queue.php: Valkey whenever REDIS_HOST is set, unless
# QUEUE_CONNECTION names another queue.
if [ -z "${QUEUE_SLEEP:-}" ]; then
    QUEUE_SLEEP=1
    if [ -n "${REDIS_HOST:-}" ] && { [ -z "${QUEUE_CONNECTION:-}" ] || [ "$QUEUE_CONNECTION" = "redis" ]; }; then
        QUEUE_SLEEP=0
    fi
fi
export QUEUE_SLEEP

# One-off commands, such as `docker compose run --rm app php artisan tinker`,
# skip the migrations and caches below.
if [ "${1:-}" != "supervisord" ]; then
    exec "$@"
fi

echo "Starting wag.run ${VERSION:-dev}"

# Node packages listed in WAG_NODE_PACKAGES go into the storage volume. The
# command reports a failed install, and the app starts with what it had.
php artisan node-packages:install --no-interaction || true

attempts=30
until php artisan migrate --force --no-interaction; do
    attempts=$((attempts - 1))
    if [ "$attempts" -le 0 ]; then
        echo "Migrations still failing after a minute. Is the database reachable?" >&2
        exit 1
    fi
    echo "Database not ready, retrying in 2 seconds..." >&2
    sleep 2
done

php artisan optimize --no-interaction

exec "$@"
