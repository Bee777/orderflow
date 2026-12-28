FROM composer:2.11.4@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress

FROM vendor AS vendor-dev
RUN composer install --no-scripts --no-autoloader --no-interaction --no-progress

FROM php:8.5.14-fpm-trixie@sha256:e4a0ce80fc551507e3cd4181d23bb29f6fcc7dd1e03421126abe57a5603320a2 AS base
RUN docker-php-ext-install pdo_mysql
COPY docker/php/orderflow.ini /usr/local/etc/php/conf.d/orderflow.ini
COPY docker/php/pool.conf /usr/local/etc/php-fpm.d/zz-orderflow.conf
COPY --from=vendor /usr/bin/composer /usr/bin/composer
WORKDIR /app

FROM base AS app
COPY --from=vendor /app/vendor vendor
COPY artisan composer.json composer.lock ./
COPY app app
COPY bootstrap bootstrap
COPY config config
COPY database database
COPY public public
COPY routes routes
RUN mkdir -p bootstrap/cache storage/logs storage/framework/views \
    && composer dump-autoload --no-dev --optimize --no-interaction \
    && php artisan package:discover \
    && chown -R www-data:www-data storage bootstrap/cache
USER www-data

FROM app AS tests
USER root
COPY --from=vendor-dev /app/vendor vendor
COPY phpunit.xml phpstan.neon pint.json ./
COPY tests tests
RUN composer dump-autoload --optimize --no-interaction \
    && php artisan package:discover \
    && chmod -R a+rwX storage bootstrap/cache
USER www-data
