ARG PHP_VER=8.5.13
ARG FRANKENPHP_VER=1.14.0
ARG COMPOSER_VER=2.10.3
ARG DEBIAN_CODENAME=trixie

FROM dunglas/frankenphp:${FRANKENPHP_VER}-php${PHP_VER}-${DEBIAN_CODENAME} AS php
FROM composer:${COMPOSER_VER} AS composer

# Base
FROM php AS base

WORKDIR /app

RUN apt-get update && apt-get install -y --no-install-recommends \
    curl \
    libicu-dev \
    libpq-dev \
    libzip-dev \
    unzip \
    zip \
    && rm -rf /var/lib/apt/lists/*

RUN install-php-extensions \
    bcmath \
    ctype \
    fileinfo \
    intl \
    mbstring \
    opcache \
    pcntl \
    pdo_pgsql \
    redis \
    sockets

# Dev Builder
FROM base AS dev-builder

RUN install-php-extensions pcov

COPY --from=composer /usr/bin/composer /usr/bin/composer

# Development
FROM dev-builder AS dev

ENV APP_ENV=local
ENV APP_DEBUG=true

CMD ["frankenphp", "php-server", "--listen", ":80", "--root", "/app/public"]

# Test
FROM dev-builder AS test

ENV APP_ENV=testing
ENV APP_DEBUG=false
ENV CACHE_DRIVER=array
ENV SESSION_DRIVER=array
ENV QUEUE_CONNECTION=sync
ENV MAIL_MAILER=log

COPY composer.json composer.lock ./
RUN composer install \
    --no-interaction \
    --prefer-dist \
    --no-scripts

COPY . .

RUN php artisan package:discover --ansi

CMD ["sh", "-c", "php artisan migrate --force && php artisan test"]

# Production Vendor
FROM composer AS vendor

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install \
    --no-dev \
    --no-interaction \
    --prefer-dist \
    --optimize-autoloader \
    --no-scripts

# Production
FROM base AS prod

ENV APP_ENV=production
ENV APP_DEBUG=false

ARG USER=appuser
ARG UID=1010

RUN groupadd -g ${UID} ${USER} && \
    useradd -u ${UID} -g ${USER} -m ${USER};

RUN setcap -r /usr/local/bin/frankenphp; \
    chown -R ${USER}:${USER} /config/caddy /data/caddy

COPY .docker/scripts/entrypoint.sh entrypoint.sh
COPY .docker/scripts/wait-for-it.sh wait-for-it.sh
RUN chmod +x entrypoint.sh wait-for-it.sh

COPY --from=vendor /app/vendor ./vendor

COPY . .

RUN php artisan package:discover --ansi

RUN chown -R ${USER}:${USER} .

USER ${USER}

ENTRYPOINT ["./entrypoint.sh"]

CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
