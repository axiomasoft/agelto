# syntax=docker/dockerfile:1.19@sha256:b6afd42430b15f2d2a4c5a02b919e98a525b785b1aaff16747d2f623364e39b6

FROM pgsty/silo:RELEASE.2026-12-16T00-00-00Z@sha256:e4c99e238f95c277084ff4ea3d1767cda5cd53739d1405d86f5bb6cfa5022d8f AS mc

FROM serversideup/php:8.6-fpm-nginx@sha256:672d413df0ca56e163a35fa7a9a30b5d70e62ea70f5e03bdbd04318d955f3d40 AS app-base

USER root

# mpdf/mpdf 8.3.x still caps its php constraint at ~8.5.0 (upstream's development branch
# already allows ~8.6.0). `php+` ignores only that upper bound; lower bounds and every
# extension requirement stay enforced. Drop it once a tagged mpdf release allows PHP 8.6.
ENV DEBIAN_FRONTEND=noninteractive \
    COMPOSER_IGNORE_PLATFORM_REQ=php+ \
    PHP_UPLOAD_MAX_FILE_SIZE=260M \
    PHP_POST_MAX_SIZE=260M \
    PHP_MAX_EXECUTION_TIME=300

# The base image ships its Debian and nginx.org apt sources over plain HTTP. Fetch packages over
# HTTPS so transport is encrypted and works behind proxies that reject plain HTTP; signatures are
# still verified by apt as before.
RUN sed -i 's|http://deb.debian.org|https://deb.debian.org|g' /etc/apt/sources.list.d/debian.sources \
    && sed -i 's|http://nginx.org|https://nginx.org|g' /etc/apt/sources.list.d/nginx.list

# `apt-get upgrade` takes Debian security fixes released after the pinned base digest, so
# the Trivy gate only reports vulnerabilities that have no fixed package yet.
# Scheduled and post-screening blob eviction verify archive members in app and
# Horizon too. Even ZIP listing runs under the Python supervisor.
RUN apt-get update && apt-get upgrade -y --no-install-recommends \
    && apt-get install -y --no-install-recommends \
    curl \
    python3 7zip unar libarchive-tools \
    poppler-utils \
    qpdf \
    libicu-dev \
    libpq-dev \
    zstd \
    && docker-php-ext-install -j"$(nproc)" intl pdo_pgsql pgsql bcmath pcntl \
    && apt-mark manual $(apt-cache depends libicu-dev libpq-dev | awk '/Depends:/{print $2}' | grep -E '^lib(icu|pq)[0-9]') \
    && apt-get purge -y --auto-remove libicu-dev libpq-dev \
    && python3 -c 'import ctypes, fcntl, resource, subprocess' \
    && command -v 7z && command -v lsar && command -v unar && command -v bsdtar \
    && if ! php -m | grep -qi '^redis$'; then pecl install redis-6.3.0 && docker-php-ext-enable redis; fi \
    && if ! php -m | grep -qi '^gd$'; then install-php-extensions gd; fi \
    && if ! php -m | grep -qi '^zstd$'; then install-php-extensions zstd; fi \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# S3 client (`mc`) for ILM bucket lifecycle rules (`ai:storage:lifecycle`); the project has no
# S3 SDK. The binary is copied from the pinned object-storage image instead of being downloaded
# from GitHub releases. MinIO's own images were removed from Docker Hub, so the source is the
# maintained MinIO-compatible Silo image; its `mc` is a symlink to `mcli`.
COPY --from=mc /usr/bin/mcli /usr/local/bin/mc

WORKDIR /var/www/html

RUN install -d -m 0755 -o root -g root /var/www/html \
    && install -d -m 0775 -o www-data -g www-data \
        storage \
        storage/app \
        storage/app/private \
        storage/app/private/pipeline-tmp \
        storage/app/private/documents \
        storage/app/private/documents/uploads \
        storage/logs \
        storage/framework \
        storage/framework/sessions \
        storage/framework/views \
        storage/framework/cache \
        bootstrap/cache \
    && install -d -m 0700 -o www-data -g www-data /var/run/agelto-supervisor \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

USER root
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY docker/php/entrypoint.d/10-secrets.sh /etc/entrypoint.d/10-secrets.sh
RUN chmod +x /etc/entrypoint.d/10-secrets.sh \
    && mv /usr/local/bin/docker-php-serversideup-entrypoint /usr/local/bin/docker-php-serversideup-entrypoint.real \
    && printf '%s\n' \
        '#!/bin/sh' \
        'set -eu' \
        'if [ "${AGELTO_SECRETS_LOADED:-0}" != "1" ]; then' \
        '    AGELTO_ENTRYPOINT_PRELOAD=1 exec /etc/entrypoint.d/10-secrets.sh "$@"' \
        'fi' \
        'exec /usr/local/bin/docker-php-serversideup-entrypoint.real "$@"' \
        > /usr/local/bin/docker-php-serversideup-entrypoint \
    && chmod 0755 /usr/local/bin/docker-php-serversideup-entrypoint

# Доверие ЕИС (`config('outbound.http.tls_bundles')`, `SourceTlsTrust`) — узкое, НЕ системный трест:
# бандл собирается из манифеста `config/platforms/eis-ca.json` (Russian Trusted Root CA и Sub CA,
# пиннинг по SHA-256) утилитой `python3 scripts/prepare-eis-trust.py` и версионируется в репозитории.
# `update-ca-certificates` НЕ вызывается — попадание в системный трест расширило бы доверие
# российскому УЦ на весь контейнер, включая исходящий канал к LLM-провайдеру.
COPY docker/php/certs/russian-trusted-ca.pem /etc/ssl/certs/russian-trusted-ca.pem
ENTRYPOINT ["/bin/sh", "-c", "AGELTO_ENTRYPOINT_PRELOAD=1 exec /etc/entrypoint.d/10-secrets.sh \"$@\"", "agelto-entrypoint"]
CMD ["/init"]

# Development keeps its source bind mount. Production copies only the filtered build context;
# Composer/vendor closure and framework readiness remain separate explicit gates.
FROM app-base AS development
# pcov 1.0.12, the latest PECL release, does not compile against PHP 8.6 (INI_* macros were
# removed). The fix is merged upstream but not tagged yet, so build the pinned commit; git
# verifies the content by its SHA. Return to `pecl install pcov` once a release includes it.
ARG PCOV_COMMIT=3795c08561d69ca7f55f693492de59a65a6a182d
RUN apt-get update && apt-get install -y --no-install-recommends git \
    && if ! php -m | grep -qi '^pcov$'; then \
        git init -q /tmp/pcov \
        && git -C /tmp/pcov fetch -q --depth 1 https://github.com/krakjoe/pcov.git "$PCOV_COMMIT" \
        && git -C /tmp/pcov checkout -q FETCH_HEAD \
        && (cd /tmp/pcov && phpize && ./configure --enable-pcov && make -j"$(nproc)" && make install) \
        && rm -rf /tmp/pcov \
        && docker-php-ext-enable pcov; \
    fi \
    # ./:/var/www/html — bind-mount с хоста (uid 1000), процесс www-data — uid 33; git считает
    # это "dubious ownership" и блокирует любые операции, включая движок Tia (требует git).
    # system-level (не global www-data), чтобы пережить --force-recreate без volume на $HOME.
    && git config --system --add safe.directory /var/www/html \
    # Именованный том app_pest_tia:/var/www/.pest — Docker копирует содержимое этого пути
    # из образа при первом создании ПУСТОГО тома, включая владельца; entrypoint.d здесь не
    # годится — serversideup/php выполняет entrypoint.d уже как www-data, не root.
    && mkdir -p /var/www/.pest && chown www-data:www-data /var/www/.pest \
    && chown -R www-data:www-data /var/www/html \
    && apt-get clean && rm -rf /var/lib/apt/lists/*
COPY docker/php/conf.d/pcov.ini /usr/local/etc/php/conf.d/pcov.ini
USER root

FROM development AS development-analysis

FROM development AS development-prepare
RUN --mount=type=bind,source=docker/php/install-prepare-tools.sh,target=/tmp/install-prepare-tools.sh \
    sh /tmp/install-prepare-tools.sh

FROM node:26-trixie@sha256:f8e5d4bb28fa55c74f1345166a082a10b7c68f22304350c1ce0d18358ae94996 AS frontend
WORKDIR /build
COPY package.json pnpm-lock.yaml pnpm-workspace.yaml ./
# Node 25+ no longer bundles Corepack; install the pinned release, which then honours
# package.json#packageManager.
RUN npm install --global corepack@0.36.0 && corepack enable && pnpm install --frozen-lockfile --ignore-scripts
COPY resources ./resources
COPY vite.config.js ./
COPY docs ./docs
COPY scripts/documentation ./scripts/documentation
RUN pnpm build && pnpm documentation:build

FROM app-base AS dependencies
WORKDIR /var/www/html
COPY composer.json composer.lock ./
COPY local/vendors/azguard/packages/core /var/www/html/local/vendors/azguard/packages/core
COPY local/vendors/azguard/packages/filament /var/www/html/local/vendors/azguard/packages/filament
COPY local/vendors/proxyma/packages/core /var/www/html/local/vendors/proxyma/packages/core
COPY local/vendors/proxyma/packages/filament /var/www/html/local/vendors/proxyma/packages/filament
COPY local/vendors/controllm/packages/core /var/www/html/local/vendors/controllm/packages/core
COPY local/vendors/controllm/packages/filament /var/www/html/local/vendors/controllm/packages/filament
COPY local/vendors/controllm/packages/proxyma-bridge /var/www/html/local/vendors/controllm/packages/proxyma-bridge
COPY local/vendors/browsehub/packages/core /var/www/html/local/vendors/browsehub/packages/core
COPY local/vendors/browsehub/packages/filament /var/www/html/local/vendors/browsehub/packages/filament
COPY local/vendors/browsehub/packages/proxyma-bridge /var/www/html/local/vendors/browsehub/packages/proxyma-bridge
COPY local/vendors/packman/packages/core /var/www/html/local/vendors/packman/packages/core
COPY local/vendors/packman/packages/schema /var/www/html/local/vendors/packman/packages/schema
COPY local/vendors/packman/packages/plugins /var/www/html/local/vendors/packman/packages/plugins
COPY local/vendors/packman/packages/panels /var/www/html/local/vendors/packman/packages/panels
COPY local/vendors/packman/packages/filament /var/www/html/local/vendors/packman/packages/filament
RUN --mount=type=cache,id=agelto-composer-cache,target=/tmp/composer-cache \
    COMPOSER_MIRROR_PATH_REPOS=1 COMPOSER_CACHE_DIR=/tmp/composer-cache \
    composer install --no-dev --no-scripts --no-interaction --no-progress --prefer-dist --no-autoloader
COPY --exclude=local/vendors/azguard --exclude=local/vendors/proxyma --exclude=local/vendors/packman --exclude=local/vendors/controllm --exclude=local/vendors/browsehub . /var/www/html
RUN composer dump-autoload --no-dev --classmap-authoritative --no-scripts --no-interaction

FROM app-base AS application
ARG SOURCE_SHA
ARG VENDOR_LOCK_SHA
# serversideup/php ships PHP_OPCACHE_ENABLE=0 for FPM. The application image is immutable
# (read-only code, PHP_OPCACHE_VALIDATE_TIMESTAMPS=0 upstream default), so FPM can cache
# compiled scripts for the life of the container.
ENV APP_RELEASE=${SOURCE_SHA} \
    PHP_OPCACHE_ENABLE=1 \
    PHP_OPCACHE_MEMORY_CONSUMPTION=256 \
    PHP_OPCACHE_INTERNED_STRINGS_BUFFER=32 \
    PHP_OPCACHE_MAX_ACCELERATED_FILES=32531 \
    PHP_OPCACHE_JIT=off \
    PHP_OPCACHE_JIT_BUFFER_SIZE=0
COPY --exclude=local/vendors/azguard --exclude=local/vendors/proxyma --exclude=local/vendors/packman --exclude=local/vendors/controllm --exclude=local/vendors/browsehub . /var/www/html
COPY --from=dependencies /var/www/html/vendor /var/www/html/vendor
COPY --from=frontend /build/public/build /var/www/html/public/build
COPY --from=frontend /build/var/private-documentation /var/private-documentation
RUN rm -f .env \
    && php artisan package:discover --no-interaction && test -s bootstrap/cache/packages.php \
    && php artisan filament:assets --no-interaction \
    && php artisan livewire:publish --assets --no-interaction \
    && mkdir -p storage/app/private/pipeline-tmp storage/app/private/documents/uploads storage/framework/{cache,sessions,views} storage/logs bootstrap/cache \
    && install -d -m 0775 -o www-data -g www-data /var/www/html/storage /var/www/html/storage/app/private/pipeline-tmp /var/www/html/storage/app/private/documents/uploads /var/www/html/bootstrap/cache \
    && install -d -m 0755 /usr/share/agelto \
    && printf '%s\n' "$VENDOR_LOCK_SHA" > /usr/share/agelto/vendor-lock.sha \
    && chown -R root:root app bootstrap/app.php bootstrap/providers.php config database public resources routes vendor artisan \
    && chmod -R a-w app bootstrap/app.php bootstrap/providers.php config database public resources routes vendor artisan /var/private-documentation \
    && install -d -m 0700 -o www-data -g www-data /var/run/agelto-supervisor \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache
LABEL org.opencontainers.image.revision="${SOURCE_SHA}" \
      io.agelto.vendor-lock-sha="${VENDOR_LOCK_SHA}"
USER root

FROM app-base AS prepare-base
RUN --mount=type=bind,source=docker/php/install-prepare-tools.sh,target=/tmp/install-prepare-tools.sh \
    sh /tmp/install-prepare-tools.sh

FROM prepare-base AS worker-prepare
ARG SOURCE_SHA
ARG VENDOR_LOCK_SHA
# serversideup/php ships PHP_OPCACHE_ENABLE=0 for FPM. The application image is immutable
# (read-only code, PHP_OPCACHE_VALIDATE_TIMESTAMPS=0 upstream default), so FPM can cache
# compiled scripts for the life of the container.
ENV APP_RELEASE=${SOURCE_SHA} \
    PHP_OPCACHE_ENABLE=1 \
    PHP_OPCACHE_MEMORY_CONSUMPTION=256 \
    PHP_OPCACHE_INTERNED_STRINGS_BUFFER=32 \
    PHP_OPCACHE_MAX_ACCELERATED_FILES=32531 \
    PHP_OPCACHE_JIT=off \
    PHP_OPCACHE_JIT_BUFFER_SIZE=0
COPY --from=application /var/www/html /var/www/html
COPY --from=application /var/private-documentation /var/private-documentation
COPY --from=application /usr/share/agelto /usr/share/agelto
LABEL org.opencontainers.image.revision="${SOURCE_SHA}" \
      io.agelto.vendor-lock-sha="${VENDOR_LOCK_SHA}"
USER root

FROM app-base AS doctor-dependencies
WORKDIR /var/www/html
COPY composer.json composer.lock ./
COPY local/vendors/azguard/packages/core /var/www/html/local/vendors/azguard/packages/core
COPY local/vendors/azguard/packages/filament /var/www/html/local/vendors/azguard/packages/filament
COPY local/vendors/proxyma/packages/core /var/www/html/local/vendors/proxyma/packages/core
COPY local/vendors/proxyma/packages/filament /var/www/html/local/vendors/proxyma/packages/filament
COPY local/vendors/controllm/packages/core /var/www/html/local/vendors/controllm/packages/core
COPY local/vendors/controllm/packages/filament /var/www/html/local/vendors/controllm/packages/filament
COPY local/vendors/controllm/packages/proxyma-bridge /var/www/html/local/vendors/controllm/packages/proxyma-bridge
COPY local/vendors/browsehub/packages/core /var/www/html/local/vendors/browsehub/packages/core
COPY local/vendors/browsehub/packages/filament /var/www/html/local/vendors/browsehub/packages/filament
COPY local/vendors/browsehub/packages/proxyma-bridge /var/www/html/local/vendors/browsehub/packages/proxyma-bridge
COPY local/vendors/packman/packages/core /var/www/html/local/vendors/packman/packages/core
COPY local/vendors/packman/packages/schema /var/www/html/local/vendors/packman/packages/schema
COPY local/vendors/packman/packages/plugins /var/www/html/local/vendors/packman/packages/plugins
COPY local/vendors/packman/packages/panels /var/www/html/local/vendors/packman/packages/panels
COPY local/vendors/packman/packages/filament /var/www/html/local/vendors/packman/packages/filament
RUN --mount=type=cache,id=agelto-composer-cache,target=/tmp/composer-cache \
    COMPOSER_MIRROR_PATH_REPOS=1 COMPOSER_CACHE_DIR=/tmp/composer-cache \
    composer install --no-scripts --no-interaction --no-progress --prefer-dist --no-autoloader
COPY --exclude=local/vendors/azguard --exclude=local/vendors/proxyma --exclude=local/vendors/packman --exclude=local/vendors/controllm --exclude=local/vendors/browsehub . /var/www/html
RUN composer dump-autoload --dev --classmap-authoritative --no-scripts --no-interaction

FROM app-base AS doctor
ARG SOURCE_SHA
ARG VENDOR_LOCK_SHA
ENV APP_RELEASE=${SOURCE_SHA}
COPY --exclude=local/vendors/azguard --exclude=local/vendors/proxyma --exclude=local/vendors/packman --exclude=local/vendors/controllm --exclude=local/vendors/browsehub . /var/www/html
COPY --from=doctor-dependencies /var/www/html/vendor /var/www/html/vendor
RUN php artisan package:discover --no-interaction && test -s bootstrap/cache/packages.php \
    && install -d -m 0755 /usr/share/agelto \
    && printf '%s\n' "$VENDOR_LOCK_SHA" > /usr/share/agelto/vendor-lock.sha \
    && install -d -m 0775 -o www-data -g www-data /var/www/html/storage /var/www/html/bootstrap/cache \
    && chown -R root:root app bootstrap/app.php bootstrap/providers.php config database public resources routes vendor artisan \
    && chmod -R a-w app bootstrap/app.php bootstrap/providers.php config database public resources routes vendor artisan \
    && install -d -m 0700 -o www-data -g www-data /var/run/agelto-supervisor \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache
LABEL org.opencontainers.image.title="agelto-doctor" \
      org.opencontainers.image.revision="${SOURCE_SHA}" \
      io.agelto.vendor-lock-sha="${VENDOR_LOCK_SHA}"
USER root
