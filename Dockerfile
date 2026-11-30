# Production image for Dokploy. One container runs everything: Nginx + PHP-FPM for the
# web app, plus the queue worker and the scheduler as S6 services (see the end of the file).

ARG PHP_IMAGE=serversideup/php:8.4-fpm-nginx-v5.2.1

############################################
# Base: PHP 8.4 + Nginx, plus the extensions the app needs
############################################
FROM ${PHP_IMAGE} AS base

USER root
RUN install-php-extensions intl bcmath
USER www-data

############################################
# Build: Composer dependencies and Vite assets
# Wayfinder generates route helpers by booting the app during `npm run build`,
# so this stage needs both PHP and Node.
############################################
FROM base AS build

USER root
COPY --from=node:22-bookworm-slim /usr/local/bin/node /usr/local/bin/node
COPY --from=node:22-bookworm-slim /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx
USER www-data

COPY --chown=www-data:www-data composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --prefer-dist

COPY --chown=www-data:www-data package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY --chown=www-data:www-data . .
RUN composer dump-autoload --no-dev --optimize \
    && npm run build

############################################
# Production
############################################
FROM base AS production

ENV PHP_OPCACHE_ENABLE=1 \
    HEALTHCHECK_PATH=/up

COPY --chown=www-data:www-data composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --prefer-dist --no-autoloader

COPY --chown=www-data:www-data . .
COPY --from=build --chown=www-data:www-data /var/www/html/public/build ./public/build

RUN composer dump-autoload --no-dev --optimize --classmap-authoritative

# Run the queue worker and the scheduler in this same container, next to Nginx and
# PHP-FPM, as S6 Overlay services (the image's process supervisor). S6 starts them after
# the entrypoint scripts (Laravel automations), restarts them if they exit, and stops
# them with SIGTERM so the worker finishes its current job first. The run scripts use
# execline, like the image's own php-fpm and nginx services.
USER root
RUN set -eu; \
    add_service() { \
        name="$1"; shift; \
        dir="/etc/s6-overlay/s6-rc.d/$name"; \
        mkdir -p "$dir/dependencies.d"; \
        echo longrun > "$dir/type"; \
        touch "$dir/dependencies.d/base"; \
        printf '#!/command/execlineb -P\nwith-contenv\n%s\n' "$*" > "$dir/run"; \
        chmod 755 "$dir/run" "$dir/type"; \
        touch "/etc/s6-overlay/user-bundles.d/user/contents.d/$name"; \
    }; \
    add_service laravel-queue /usr/local/bin/php /var/www/html/artisan queue:work --tries=1 --timeout=60 --sleep=3; \
    add_service laravel-scheduler /usr/local/bin/php /var/www/html/artisan schedule:work
USER www-data
