# syntax=docker/dockerfile:1
# QualiForge-AI all-in-one image for Hugging Face Spaces (Docker SDK).
#
# One container: Nginx :7860 -> PHP-FPM (Laravel) + queue worker + AI
# inference service (127.0.0.1 only) + SQLite on /data.
# For a production deployment use docker-compose.yml (MySQL, separate
# containers, automatic HTTPS) instead.
#
# The Space repository only contains this Dockerfile and README.md; the
# application is cloned from GitHub at the ref below.

ARG QF_REPO=https://github.com/Nafis878/quilforge-
ARG QF_REF=main

# ------------------------------------------------------------------ source
FROM alpine/git:latest AS source
ARG QF_REPO
ARG QF_REF
RUN git clone --depth 1 --branch "${QF_REF}" "${QF_REPO}" /src && rm -rf /src/.git

# ------------------------------------------------------------------ assets
FROM node:22-bookworm-slim AS assets
WORKDIR /build
COPY --from=source /src/package.json /src/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY --from=source /src/vite.config.js /src/tailwind.config.js /src/postcss.config.js ./
COPY --from=source /src/resources ./resources
RUN npm run build

# ----------------------------------------------------------------- runtime
FROM php:8.4-fpm-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        nginx supervisor curl libgomp1 unzip \
        libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libicu-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql zip gd intl bcmath opcache pcntl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --from=ghcr.io/astral-sh/uv:latest /uv /usr/local/bin/uv

WORKDIR /var/www/html
COPY --from=source /src /var/www/html
COPY --from=assets /build/public/build /var/www/html/public/build

RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts \
    && composer dump-autoload --no-dev --optimize

# Python 3.12 runtime for the inference service, same pins as training.
ENV UV_PYTHON_INSTALL_DIR=/opt/python UV_CACHE_DIR=/tmp/uv-cache
RUN uv venv --python 3.12 /opt/ai \
    && uv pip install --python /opt/ai/bin/python -r ai-service/requirements.txt \
    && rm -rf /tmp/uv-cache \
    && /opt/ai/bin/python -c "import sys; sys.path.insert(0, 'ai-service'); from qualiforge_ml.bundle import ModelBundle; b = ModelBundle.load('ai-service/models/1.0.0'); print('model ok', b.metadata['model_version'])"

RUN cp docker/space/nginx.conf /etc/nginx/nginx.conf \
    && cp docker/space/supervisord.conf /etc/supervisor/supervisord.conf \
    && cp docker/app/php.ini /usr/local/etc/php/conf.d/zz-qualiforge.ini \
    && printf '[www]\nlisten = 127.0.0.1:9000\nclear_env = no\npm = dynamic\npm.max_children = 10\npm.start_servers = 2\npm.min_spare_servers = 1\npm.max_spare_servers = 4\ncatch_workers_output = yes\ndecorate_workers_output = no\n' > /usr/local/etc/php-fpm.d/zz-qualiforge.conf \
    && sed -i 's/^user = .*/; user ignored (non-root)/; s/^group = .*/; group ignored (non-root)/' /usr/local/etc/php-fpm.d/www.conf \
    && chmod +x docker/space/start.sh \
    && rm -rf tests node_modules sample_manufacturing_data.csv invalid_test.csv routes-audit.json database/database.sqlite \
    && useradd -m -u 1000 user \
    && mkdir -p /data && chown -R user:user /data storage bootstrap/cache

USER user
ENV HOME=/home/user
EXPOSE 7860

HEALTHCHECK --interval=30s --timeout=5s --start-period=90s --retries=3 \
    CMD curl -fsS http://127.0.0.1:7860/up || exit 1

CMD ["/var/www/html/docker/space/start.sh"]
