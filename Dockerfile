# syntax=docker/dockerfile:1

FROM php:8.5-apache-bookworm AS php-base

ENV PORT=8080

# hadolint ignore=DL3005
RUN apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get upgrade -y --no-install-recommends \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        curl libicu-dev libzip-dev libgmp-dev \
    && docker-php-ext-install -j2 \
        intl pdo_mysql zip pcntl gmp \
    && rm -rf /var/lib/apt/lists/*

RUN pecl install redis-6.3.0 && docker-php-ext-enable redis

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && a2enmod rewrite headers deflate expires \
    && printf 'ServerName localhost\n' > /etc/apache2/conf-available/server-name.conf \
    && a2enconf server-name \
    && sed -ri 's/^Listen 80$/Listen ${PORT}/' /etc/apache2/ports.conf

COPY docker/php/10-opcache.ini /usr/local/etc/php/conf.d/10-opcache.ini
COPY docker/php/20-uploads.ini /usr/local/etc/php/conf.d/20-uploads.ini
COPY docker/apache/000-default.conf /etc/apache2/sites-available/000-default.conf
COPY docker/apache/mpm_prefork.conf /etc/apache2/mods-available/mpm_prefork.conf

WORKDIR /var/www/html

FROM php-base AS vendor

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2.10 /usr/bin/composer /usr/local/bin/composer
COPY composer.json composer.lock ./

RUN set -eu; \
    for attempt in 1 2 3 4 5; do \
        COMPOSER_ALLOW_SUPERUSER=1 composer install \
            --no-dev --no-scripts --no-plugins --no-autoloader \
            --no-interaction --no-progress --prefer-dist && exit 0; \
        [ "$attempt" -eq 5 ] && exit 1; \
        echo "composer install falhou (tentativa ${attempt}/5); tentando novamente em 5s..." >&2; \
        sleep 5; \
    done

COPY app ./app
COPY bootstrap ./bootstrap
COPY config ./config
COPY database ./database
COPY routes ./routes
COPY artisan ./artisan

RUN COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --no-dev --optimize --no-scripts --no-plugins

# Development-only Composer dependencies stay out of the production runtime.
FROM vendor AS vendor-development
RUN set -eu; \
    for attempt in 1 2 3 4 5; do \
        COMPOSER_ALLOW_SUPERUSER=1 composer install \
            --no-scripts --no-plugins \
            --no-interaction --no-progress --prefer-dist && exit 0; \
        [ "$attempt" -eq 5 ] && exit 1; \
        echo "composer install (dev) falhou (tentativa ${attempt}/5); tentando novamente em 5s..." >&2; \
        sleep 5; \
    done
RUN COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --optimize --no-scripts --no-plugins

FROM node:26-bookworm-slim AS assets

WORKDIR /app
COPY package.json package-lock.json .npmrc ./
RUN npm install --global --ignore-scripts --no-audit --no-fund npm@12.2.2
RUN npm ci --ignore-scripts --no-audit --no-fund
COPY resources ./resources
COPY vite.config.js ./
RUN npm run build

FROM assets AS development-assets

RUN install -d -m 777 /app/dev-hot \
    && install -d -o node -g node -m 755 /app/node_modules/.vite /app/node_modules/.vite-temp
USER node
EXPOSE 5173
CMD ["npm", "run", "dev", "--", "--host", "0.0.0.0"]

FROM php-base AS runtime-base

COPY --chown=www-data:www-data . .
COPY --from=vendor --chown=www-data:www-data /var/www/html/vendor ./vendor
COPY --from=assets --chown=www-data:www-data /app/public/build ./public/build

RUN install -d -m 775 -o www-data -g www-data \
        /var/run/apache2 /var/lock/apache2 /var/log/apache2 \
        storage/app/private storage/app/public storage/framework/cache/data \
        storage/framework/sessions storage/framework/testing storage/framework/views \
        storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

USER www-data

EXPOSE 8080

ENTRYPOINT ["/var/www/html/docker/app/entrypoint.sh"]
CMD ["apache2-foreground"]

# Local development image includes require-dev packages such as Laravel Debugbar.
FROM runtime-base AS runtime-development
USER root
RUN install -d -m 777 /var/www/html/dev-hot
USER www-data
COPY --from=vendor-development --chown=www-data:www-data /var/www/html/vendor ./vendor

# O build sem --target continua produzindo a imagem de produção.
FROM runtime-base AS runtime
RUN php artisan package:discover --no-ansi \
    && php artisan route:cache --no-ansi \
    && php artisan view:cache --no-ansi \
    && php artisan event:cache --no-ansi
