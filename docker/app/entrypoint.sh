#!/bin/sh
# QualiForge-AI container entrypoint.
# Role is chosen by the command: php-fpm (web app), "worker", or "scheduler".
set -e

cd /var/www/html

if [ -z "$APP_KEY" ]; then
    echo "FATAL: APP_KEY is not set. Generate one with: docker compose run --rm app php artisan key:generate --show" >&2
    exit 1
fi

wait_for_db() {
    i=0
    until php artisan db:show >/dev/null 2>&1; do
        i=$((i + 1))
        if [ "$i" -ge 60 ]; then
            echo "FATAL: database not reachable after 120s" >&2
            exit 1
        fi
        sleep 2
    done
}

case "$1" in
    php-fpm)
        wait_for_db
        if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
            php artisan migrate --force --no-interaction
        fi
        php artisan qualiforge:create-admin --no-interaction || true
        php artisan storage:link --force >/dev/null 2>&1 || true
        php artisan config:cache
        php artisan route:cache
        php artisan view:cache
        exec php-fpm
        ;;
    worker)
        wait_for_db
        php artisan config:cache
        exec php artisan queue:work --queue=default --tries=3 --timeout=650 --sleep=3 --max-time=3600
        ;;
    scheduler)
        wait_for_db
        php artisan config:cache
        exec php artisan schedule:work
        ;;
    *)
        exec "$@"
        ;;
esac
