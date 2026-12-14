# Self-contained multi-architecture build; never inherit a local ARM development tag.
FROM composer:2@sha256:b6dcd72ca98fa19d0e5b8476de179859704891fad06dd9e0b96833d4c430a5fc AS composer
FROM php:8.4-fpm-alpine@sha256:a49524d3cec4a77d1807d0878e5bb38146116ae5489ec60c367aee53bb9b0699 AS build
ARG SOURCE_SHA=unverified
ARG SOURCE_DATE_EPOCH
LABEL org.opencontainers.image.revision=$SOURCE_SHA
RUN apk add --no-cache icu-libs icu-data-full libpq libzip libpng libjpeg-turbo libwebp freetype nodejs npm git unzip \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev postgresql-dev libzip-dev libpng-dev libjpeg-turbo-dev libwebp-dev freetype-dev linux-headers \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j2 pdo_pgsql intl zip pcntl bcmath gd \
    && apk del .build-deps
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY docker/php/platform.ini /usr/local/etc/php/conf.d/platform.ini
WORKDIR /var/www/html
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MAX_PARALLEL_HTTP=4 VITE_APP_NAME="aiBlue Platform" NODE_OPTIONS="--max-old-space-size=384"
COPY . /var/www/html
RUN php scripts/community-boundary.php && mkdir -p storage/app/installer storage/app/private storage/app/parser storage/app/parser-word storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && composer install --no-interaction --prefer-dist \
    && npm ci && npm run build \
    && php scripts/inventory.php && php scripts/release-inventory.php \
    && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

FROM php:8.4-fpm-alpine@sha256:a49524d3cec4a77d1807d0878e5bb38146116ae5489ec60c367aee53bb9b0699 AS runtime
ARG SOURCE_SHA=unverified
ARG SOURCE_DATE_EPOCH
LABEL org.opencontainers.image.revision=$SOURCE_SHA
RUN apk add --no-cache icu-libs icu-data-full libpq libzip libpng libjpeg-turbo libwebp freetype && rm -f /var/log/apk.log
COPY --from=build /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=build /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
WORKDIR /var/www/html
COPY --from=build /var/www/html/LICENSE /var/www/html/NOTICE /usr/share/licenses/aiblue-community/
COPY --from=build /var/www/html/docs/licensing/SCOPE.md /var/www/html/docs/provenance/NOTICE.md /usr/share/licenses/aiblue-community/
COPY --from=build --chown=root:root /var/www/html/app ./app
COPY --from=build --chown=root:root /var/www/html/bootstrap ./bootstrap
COPY --from=build --chown=root:root /var/www/html/config ./config
# Runtime installation ships migrations only; test factories/seeders are build inputs, not operational accounts.
COPY --from=build --chown=root:root /var/www/html/database/migrations ./database/migrations
COPY --from=build --chown=root:root /var/www/html/lang ./lang
COPY --from=build --chown=root:root /var/www/html/routes ./routes
COPY --from=build --chown=root:root /var/www/html/resources ./resources
COPY --from=build --chown=root:root /var/www/html/public ./public
COPY --from=build --chown=root:root /var/www/html/vendor ./vendor
COPY --from=build --chown=root:root /var/www/html/docs/provenance ./provenance
COPY --from=build --chown=root:root /var/www/html/artisan ./artisan
COPY --from=build --chown=root:root /var/www/html/scripts/backup-crypt.php ./scripts/backup-crypt.php
COPY --from=build --chown=root:root /var/www/html/composer.json ./composer.json
COPY --from=build --chown=root:root /var/www/html/composer.lock ./composer.lock
RUN mkdir -p storage/app/installer storage/app/private storage/app/parser storage/app/parser-word storage/framework/cache storage/framework/sessions storage/framework/views storage/logs \
    && chmod -R a+rX /var/www/html \
    && chown -R www-data:www-data storage bootstrap/cache
COPY docker/production/pool.conf /usr/local/etc/php-fpm.d/zz-pilot.conf
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr
USER www-data
CMD ["php-fpm", "-F"]

FROM nginx:stable-alpine@sha256:47928bf67eb62a1863cb08d9ecb52d3e704304ba614eaee17884204677702951 AS web
ARG SOURCE_SHA=unverified
ARG SOURCE_DATE_EPOCH
LABEL org.opencontainers.image.revision=$SOURCE_SHA
COPY --from=build /var/www/html/LICENSE /var/www/html/NOTICE /usr/share/licenses/aiblue-community/
COPY --from=build /var/www/html/docs/licensing/SCOPE.md /var/www/html/docs/provenance/NOTICE.md /usr/share/licenses/aiblue-community/
COPY --from=build /var/www/html/public /var/www/html/public
COPY docker/production/nginx.conf /etc/nginx/conf.d/default.conf
