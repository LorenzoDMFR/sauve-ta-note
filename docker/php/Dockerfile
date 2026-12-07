# Development image only: PHP 8.4 CLI with the extensions the app needs.
# Nothing is installed on the host machine. Docker runs rootless here,
# so "root" inside the container is the normal user outside.
FROM php:8.4-cli-bookworm

RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip libicu-dev libpq-dev libzip-dev \
 && docker-php-ext-install intl pdo_pgsql zip opcache \
 && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY php.ini /usr/local/etc/php/conf.d/app.ini

ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /app
