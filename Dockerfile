FROM dunglas/frankenphp:1-php8.5 AS base
RUN install-php-extensions amqp pcntl pdo_pgsql opcache
WORKDIR /app
# Port 8080 needs no special rights, so the service does not run as root.
ENV SERVER_NAME=:8080
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
COPY composer.json composer.lock symfony.lock ./

# With the tools and the tests, for scripts/check.sh.
FROM base AS dev
RUN apt-get update && apt-get install --yes --no-install-recommends unzip && rm -rf /var/lib/apt/lists/*
ENV APP_ENV=dev
RUN composer install --no-interaction --no-progress --no-scripts --no-autoloader
COPY . .
RUN composer dump-autoload --optimize

FROM base AS prod
RUN apt-get update && apt-get install --yes --no-install-recommends unzip && rm -rf /var/lib/apt/lists/*
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
ENV APP_ENV=prod APP_DEBUG=0
RUN composer install --no-interaction --no-progress --no-scripts --no-autoloader --no-dev
COPY bin bin
COPY config config
COPY migrations migrations
COPY public public
COPY src src
RUN composer dump-autoload --no-dev --classmap-authoritative \
    && DATABASE_URL=postgresql://none RABBITMQ_URL=amqp://none OPERATOR_KEY_HASH= php bin/console cache:clear \
    && chown -R www-data:www-data var /data /config
USER www-data
