#!/usr/bin/env bash
# Requires Docker, PostgreSQL clients >= 18, PHP with pdo_pgsql and Node.
set -euo pipefail
cd "$(dirname "$0")/.."
umask 077

for client in pg_dump psql; do
    if ! "$client" --version | grep -Eq 'PostgreSQL\) (1[89]|[2-9][0-9])\.'; then
        echo "Put PostgreSQL 18 or newer $client on PATH" >&2
        exit 1
    fi
done

tmp=$(mktemp -d)
container=''
cleanup() {
    if [[ -n $container ]]; then docker rm -fv "$container" >/dev/null || true; fi
    rm -rf "$tmp"
}
trap cleanup EXIT
trap 'exit 1' INT TERM

image=$(awk '/image: pgvector\/pgvector:pg18@sha256:/ {print $2}' docker-compose.yml)
DB_DATABASE="ll_restore_$(php -r 'echo bin2hex(random_bytes(8));')"
POSTGRES_PASSWORD=$(php -r 'echo bin2hex(random_bytes(32));')
export POSTGRES_PASSWORD
container=$(docker run --rm -d --tmpfs /var/lib/postgresql:rw -p 127.0.0.1::5432 \
    -e POSTGRES_PASSWORD -e POSTGRES_USER=restore -e POSTGRES_DB="$DB_DATABASE" "$image")
DB_PORT=$(docker port "$container" 5432/tcp | awk -F: '{print $NF}')
for ((i = 0; i < 60; i++)); do
    if docker exec "$container" pg_isready -q -h 127.0.0.1 -U restore -d "$DB_DATABASE"; then break; fi
    sleep 1
done
docker exec "$container" createdb -U restore "${DB_DATABASE}_restored"

export APP_ENV=testing APP_CONFIG_CACHE="$tmp/config.php" LARAVEL_STORAGE_PATH="$tmp/storage"
mkdir -p "$LARAVEL_STORAGE_PATH"/{app/private,logs,framework/{testing,views,cache/data,sessions}}
export DB_CONNECTION=pgsql DB_URL='' DB_HOST=127.0.0.1 DB_PORT DB_DATABASE DB_USERNAME=restore DB_PASSWORD="$POSTGRES_PASSWORD"
export SESSION_DRIVER=array CACHE_STORE=array FILES_DISK=local MAIL_MAILER=array QUEUE_CONNECTION=sync
vendor/bin/phpunit --do-not-cache-result tests/Integration/EncryptedPostgresRestoreTest.php
