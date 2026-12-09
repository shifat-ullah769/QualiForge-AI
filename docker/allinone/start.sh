#!/bin/sh
# Boot script for the all-in-one (Hugging Face Space) container.
set -e
cd /var/www/html

DATA=/data
mkdir -p "$DATA/app/private" "$DATA/app/public" "$DATA/logs"

# Uploads live under /data (and are mirrored into MySQL, see below).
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
# Database: MySQL only. Either one URL
#   DATABASE_URL=mysql://USER:PASSWORD@HOST:PORT/DATABASE
# or separate settings (lets the password live in its own secret)
#   DB_HOST, DB_PORT (3306), DB_DATABASE, DB_USERNAME, DB_PASSWORD
# e.g. a free MySQL-compatible TiDB Cloud Starter instance, a managed MySQL
# service, or your own MySQL 8 server. TLS is used by default with the
# system CA bundle; set MYSQL_ATTR_SSL_CA="" to connect without TLS.
if [ -n "$DATABASE_URL" ]; then
    case "$DATABASE_URL" in
        mysql://*) ;;
        *) echo "FATAL: DATABASE_URL must be a mysql:// URL (QualiForge-AI uses MySQL only)" >&2; exit 1 ;;
    esac
    export DB_URL="$DATABASE_URL"
else
    # Pasted secrets often carry an invisible trailing newline or spaces.
    # Strip whitespace at both ends of each setting (never inside it).
    for var in DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD; do
        eval "val=\${$var:-}"
        val=$(printf '%s' "$val" | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' | tr -d '\r')
        export "$var=$val"
    done
fi
if [ -n "$DATABASE_URL" ]; then
    :
elif [ -n "$DB_HOST" ] && [ -n "$DB_USERNAME" ] && [ -n "$DB_PASSWORD" ] && [ -n "$DB_DATABASE" ]; then
    export DB_PORT="${DB_PORT:-3306}"
else
    echo "FATAL: no MySQL database configured. Set DATABASE_URL, or DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME and DB_PASSWORD." >&2
    exit 1
fi
export DB_CONNECTION=mysql
export MYSQL_ATTR_SSL_CA="${MYSQL_ATTR_SSL_CA-/etc/ssl/certs/ca-certificates.crt}"
# This host's disk is not persistent: keep uploaded files in MySQL too.
export FILES_IN_DATABASE="${FILES_IN_DATABASE:-true}"
export QUEUE_CONNECTION=database DB_QUEUE_RETRY_AFTER=700
export SESSION_DRIVER=database SESSION_SECURE_COOKIE=true SESSION_ENCRYPT=true
export CACHE_STORE=database FILESYSTEM_DISK=local
export PREDICTION_MODE=ai AI_SERVICE_URL=http://127.0.0.1:8000
export MODEL_DIR=/var/www/html/ai-service/models/1.0.0
export MAIL_MAILER="${MAIL_MAILER:-log}"

# Serverless MySQL may need a few seconds to wake up.
i=0
until php artisan db:show >/dev/null 2>&1; do
    i=$((i + 1))
    if [ "$i" -ge 30 ]; then
        echo "FATAL: cannot connect to MySQL. Diagnostics (the password itself is never printed):" >&2
        php /var/www/html/docker/allinone/db-diagnose.php >&2 || true
        exit 1
    fi
    sleep 2
done
php artisan migrate --force --no-interaction
php artisan qualiforge:files restore --no-interaction
php artisan qualiforge:create-admin --no-interaction || true
php artisan config:cache
php artisan route:cache
php artisan view:cache

exec /usr/bin/supervisord -c /etc/supervisor/supervisord.conf
