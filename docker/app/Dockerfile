# QualiForge-AI Laravel image. Build context: repository root.
#   target "app"  -> PHP-FPM (also used for queue worker and scheduler)
#   target "web"  -> Caddy reverse proxy with automatic HTTPS + static assets

ARG PHP_VERSION=8.4

# ---------------------------------------------------------------- php base
FROM php:${PHP_VERSION}-fpm-bookworm AS php-base

RUN apt-get update && apt-get install -y --no-install-recommends \
        libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libicu-dev libpq-dev unzip git \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql pdo_pgsql zip gd intl bcmath opcache pcntl \
    && apt-get purge -y --auto-remove libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libicu-dev libpq-dev \
    && apt-get install -y --no-install-recommends libzip4 libpng16-16 libjpeg62-turbo libfreetype6 libicu72 libpq5 \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/app/php.ini /usr/local/etc/php/conf.d/zz-qualiforge.ini
COPY docker/app/www.conf /usr/local/etc/php-fpm.d/zz-qualiforge.conf

WORKDIR /var/www/html

# ------------------------------------------------------------ composer deps
FROM php-base AS vendor
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist

# ------------------------------------------------------------- front-end
FROM node:22-bookworm-slim AS assets
WORKDIR /build
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY vite.config.js tailwind.config.js postcss.config.js ./
COPY resources ./resources
RUN npm run build

# ------------------------------------------------------------------- app
FROM php-base AS app

COPY --from=vendor /var/www/html/vendor ./vendor
COPY . .
COPY --from=assets /build/public/build ./public/build

RUN rm -rf ai-service docker tests node_modules .git \
        sample_manufacturing_data.csv invalid_test.csv routes-audit.json database/database.sqlite \
    && composer dump-autoload --no-dev --optimize --classmap-authoritative \
    && mkdir -p storage/framework/{cache,sessions,views} storage/logs storage/app/private bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

COPY docker/app/entrypoint.sh /usr/local/bin/qualiforge-entrypoint
RUN chmod +x /usr/local/bin/qualiforge-entrypoint

USER www-data
ENTRYPOINT ["qualiforge-entrypoint"]
CMD ["php-fpm"]

# ------------------------------------------------------------------- web
FROM caddy:2-alpine AS web
COPY --from=app /var/www/html/public /var/www/html/public
COPY docker/web/Caddyfile /etc/caddy/Caddyfile
