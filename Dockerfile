# syntax=docker/dockerfile:1

# ---------------------------------------------------------------------------
# base: PHP-FPM, nginx and supervisor. Shared by the build and runtime stages
# so Composer resolves against the same PHP and extensions that run the app.
# phpredis connects to Valkey for the cache, queue, and sessions.
# ---------------------------------------------------------------------------
FROM php:8.4-fpm-alpine AS base

ARG PHPREDIS_VERSION=6.2.0

RUN apk upgrade --no-cache \
    && apk add --no-cache nginx supervisor libpq icu-libs \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS postgresql-dev icu-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql pdo_mysql intl pcntl bcmath opcache \
    && pecl install "redis-${PHPREDIS_VERSION}" \
    && docker-php-ext-enable redis \
    && apk del .build-deps \
    && rm -rf /tmp/* /var/www/html/*

WORKDIR /var/www/html

# ---------------------------------------------------------------------------
# vendor: production PHP dependencies. Composer never reaches the final image.
# ---------------------------------------------------------------------------
FROM base AS vendor

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
RUN apk add --no-cache git unzip

# No lock file is kept, so each build resolves the newest versions that
# composer.json allows.
COPY composer.json ./
RUN composer update --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY . .
RUN composer install --no-dev --classmap-authoritative --no-interaction --no-progress

# ---------------------------------------------------------------------------
# assets: the Vite build. Node never reaches the final image.
# ---------------------------------------------------------------------------
FROM node:26-bookworm-slim AS assets

ARG VITE_APP_NAME=wag.run
ENV VITE_APP_NAME=$VITE_APP_NAME

WORKDIR /app

COPY package.json package-lock.json .npmrc ./
RUN npm ci --no-fund

# The stylesheet imports CSS from vendor/, and Tailwind scans the views.
COPY --from=vendor /var/www/html ./
RUN npm run build

# ---------------------------------------------------------------------------
# plugin-host: isolated-vm for the TypeScript plugin host. Its prebuilt
# binaries cover linux amd64 and arm64 on musl, so no install scripts run
# and no compiler is needed.
# ---------------------------------------------------------------------------
FROM node:24-alpine AS plugin-host

WORKDIR /host
COPY plugins/host/package.json plugins/host/package-lock.json ./
RUN npm ci --omit=dev --ignore-scripts --no-fund --no-audit

# ---------------------------------------------------------------------------
# go-plugin-host: the Go plugin host, a static binary that runs plugins in
# QuickJS on wazero. Steps use it when WAG_PLUGINS_HOST=go.
# ---------------------------------------------------------------------------
FROM golang:1.26-alpine AS go-plugin-host

WORKDIR /src
COPY plugins/host-go ./
RUN CGO_ENABLED=0 go build -trimpath -ldflags='-s -w' -o /wag-plugin-host .

# ---------------------------------------------------------------------------
# runtime
# ---------------------------------------------------------------------------
FROM base AS runtime

ARG VERSION=dev

LABEL org.opencontainers.image.title="wag.run" \
      org.opencontainers.image.description="Self-hosted workflow automation" \
      org.opencontainers.image.source="https://github.com/wag-run/wag-run" \
      org.opencontainers.image.licenses="AGPL-3.0-only" \
      org.opencontainers.image.version="$VERSION"

# Config caches go to /tmp so the application directory can stay read-only.
ENV VERSION=$VERSION \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    BROADCAST_CONNECTION=reverb \
    DB_CONNECTION=sqlite \
    DB_DATABASE=/var/www/html/storage/database/database.sqlite \
    APP_CONFIG_CACHE=/tmp/cache/config.php \
    APP_ROUTES_CACHE=/tmp/cache/routes.php \
    APP_EVENTS_CACHE=/tmp/cache/events.php \
    QUEUE_WORKERS=2 \
    PLUGIN_WORKERS=1 \
    WEB_WORKERS=20

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && sed -i -e '/^user = /d' -e '/^group = /d' /usr/local/etc/php-fpm.d/www.conf

# Node runs plugin steps: the queue worker starts one Node process per step,
# which runs the plugin in an isolated-vm isolate. Only the node binary is
# copied; npm never reaches the image.
COPY --from=node:24-alpine /usr/local/bin/node /usr/local/bin/node
RUN apk add --no-cache libstdc++ libgcc && node --version

COPY docker/php.ini $PHP_INI_DIR/conf.d/zz-app.ini
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zzz-app.conf
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/supervisord.conf /etc/supervisord.conf
COPY --chmod=0555 docker/entrypoint.sh /usr/local/bin/entrypoint

# Code is owned by root and read-only to the app user. Only storage/, which is
# meant to be a volume, is writable.
COPY --from=vendor /var/www/html ./
COPY --from=assets /app/public/build ./public/build
COPY --from=plugin-host /host/node_modules ./plugins/host/node_modules
COPY --from=go-plugin-host /wag-plugin-host ./plugins/host-go/bin/wag-plugin-host

RUN rm -rf docker \
    && ln -s ../storage/app/public public/storage \
    && mkdir -p storage/database \
    && chown -R www-data:www-data storage \
    && chmod -R u=rwX,g=rX,o= storage

# www-data, by number so orchestrators can verify the container is non-root.
USER 82:82

EXPOSE 8080

VOLUME ["/var/www/html/storage"]

STOPSIGNAL SIGTERM

HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
    CMD wget -q -O /dev/null http://127.0.0.1:8080/up || exit 1

ENTRYPOINT ["entrypoint"]
CMD ["supervisord", "-c", "/etc/supervisord.conf"]
