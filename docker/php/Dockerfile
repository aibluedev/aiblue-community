FROM composer:2@sha256:b6dcd72ca98fa19d0e5b8476de179859704891fad06dd9e0b96833d4c430a5fc AS composer
FROM php:8.4-fpm-alpine@sha256:a49524d3cec4a77d1807d0878e5bb38146116ae5489ec60c367aee53bb9b0699
RUN apk add --no-cache icu-libs icu-data-full libpq libzip libpng libjpeg-turbo libwebp freetype nodejs npm git unzip \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev postgresql-dev libzip-dev libpng-dev libjpeg-turbo-dev libwebp-dev freetype-dev linux-headers \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j2 pdo_pgsql intl zip pcntl bcmath gd \
    && apk del .build-deps
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY platform.ini /usr/local/etc/php/conf.d/platform.ini
WORKDIR /var/www/html
ENV COMPOSER_ALLOW_SUPERUSER=1
CMD ["php-fpm"]
