#!/bin/sh
# Boot script for the all-in-one (Hugging Face Space) container.
set -e
cd /var/www/html

DATA=/data
mkdir -p "$DATA/app/private" "$DATA/app/public" "$DATA/logs"

# Persist uploads (datasets, evidence, photos) under /data.
if [ ! -L storage/app ]; then
    rm -rf storage/app
    ln -s "$DATA/app" storage/app
fi

# APP_KEY: use the Space secret if provided, otherwise a key persisted in /data.
if [ -z "$APP_KEY" ]; then
    if [ ! -s "$DATA/app_key" ]; then
        php -r 'echo "base64:".base64_encode(random_bytes(32));' > "$DATA/app_key"
        chmod 600 "$DATA/app_key"
    fi
    APP_KEY=$(cat "$DATA/app_key")
fi

# Internal service token: random per boot, shared only inside this container.
AI_SERVICE_TOKEN=$(php -r 'echo bin2hex(random_bytes(32));')

# Public URL from the hosting platform when available.
if [ -n "$RENDER_EXTERNAL_URL" ]; then
    APP_URL="$RENDER_EXTERNAL_URL"
elif [ -n "$RAILWAY_PUBLIC_DOMAIN" ]; then
    APP_URL="https://${RAILWAY_PUBLIC_DOMAIN}"
elif [ -n "$SPACE_HOST" ]; then
    APP_URL="https://${SPACE_HOST}"
fi

# Listen port (platforms inject $PORT).
PORT="${PORT:-7860}"
sed "s/listen 7860;/listen ${PORT};/" /var/www/html/docker/allinone/nginx.conf > /tmp/nginx.conf

export APP_KEY AI_SERVICE_TOKEN
export APP_URL="${APP_URL:-http://localhost:7860}"
export APP_NAME="${APP_NAME:-QualiForge AI}"
export APP_ENV=production APP_DEBUG=false
export LOG_CHANNEL=stderr LOG_LEVEL="${LOG_LEVEL:-warning}"
# Database: an external database via DATABASE_URL (e.g. free Neon Postgres,
# survives restarts), otherwise SQLite on /data (wiped on hosts without a disk).
if [ -n "$DATABASE_URL" ]; then
    case "$DATABASE_URL" in
        postgres://*|postgresql://*|pgsql://*) export DB_CONNECTION=pgsql ;;
        mysql://*|mariadb://*) export DB_CONNECTION=mysql ;;
        *) echo "FATAL: unsupported DATABASE_URL scheme" >&2; exit 1 ;;
    esac
    export DB_URL="$DATABASE_URL"
    # Keep uploaded files in the database too, unless told otherwise.
    export FILES_IN_DATABASE="${FILES_IN_DATABASE:-true}"
    USING_SQLITE=false
else
    export DB_CONNECTION=sqlite DB_DATABASE="$DATA/qualiforge.sqlite"
    export FILES_IN_DATABASE="${FILES_IN_DATABASE:-false}"
    USING_SQLITE=true
fi
export QUEUE_CONNECTION=database DB_QUEUE_RETRY_AFTER=700
export SESSION_DRIVER=database SESSION_SECURE_COOKIE=true SESSION_ENCRYPT=true
export CACHE_STORE=database FILESYSTEM_DISK=local
export PREDICTION_MODE=ai AI_SERVICE_URL=http://127.0.0.1:8000
export MODEL_DIR=/var/www/html/ai-service/models/1.0.0
export MAIL_MAILER="${MAIL_MAILER:-log}"

if [ "$USING_SQLITE" = "true" ]; then
    touch "$DB_DATABASE"
    echo "WARNING: using SQLite on local disk; data is lost when this host restarts. Set DATABASE_URL to persist." >&2
fi
php artisan migrate --force --no-interaction
php artisan qualiforge:files restore --no-interaction
php artisan qualiforge:create-admin --no-interaction || true
php artisan config:cache
php artisan route:cache
php artisan view:cache

exec /usr/bin/supervisord -c /etc/supervisor/supervisord.conf
