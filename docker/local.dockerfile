# check=skip=InvalidDefaultArgInFrom

ARG PHP_IMAGE
ARG NODE_IMAGE
ARG COMPOSER_IMAGE

FROM ${COMPOSER_IMAGE} AS composer-bin

FROM ${PHP_IMAGE} AS phpcompile
RUN apt-get update \
    && apt-get install -y --no-install-recommends libzip-dev libicu-dev libpq-dev \
    && docker-php-ext-install -j"$(nproc)" bcmath exif pcntl posix mysqli pdo_mysql pdo_pgsql zip intl

FROM ${PHP_IMAGE} AS phpbase
ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /app

RUN apt-get update && apt-get upgrade -y \
    && apt-get install -y --no-install-recommends \
        cron supervisor unzip libzip5 libicu76 libpq5 netcat-openbsd default-mysql-client \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS libc6-dev linux-libc-dev \
    && rm -rf /var/lib/apt/lists/*

COPY --from=phpcompile /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=phpcompile /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
COPY --from=composer-bin /composer /usr/bin/composer

FROM phpbase AS phpdeps

COPY . /app
RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views \
        storage/framework/testing storage/logs storage/app/public \
    && composer install --no-dev --no-interaction --prefer-dist --no-progress

FROM ${NODE_IMAGE} AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund --fetch-retries=5 --fetch-retry-mintimeout=20000 --fetch-retry-maxtimeout=120000
COPY . .
COPY --from=phpdeps /app/vendor /app/vendor
RUN npm run build

FROM phpdeps
COPY --from=assets /app/public/build /app/public/build
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zzz-php-overrides.ini
COPY docker/php/schedule-cron /etc/cron.d/schedule-cron
COPY docker/php/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/php/start-app.sh /start-app.sh
COPY docker/php/sync-env.sh /sync-env.sh
COPY docker/php/start-cron.sh /start-cron.sh
COPY docker/apache/logging.conf /etc/apache2/conf-enabled/cenowiec-logging.conf

RUN rm -rf /var/www/html \
    && ln -s /app/public /var/www/html \
    && a2enmod rewrite \
    && sed -i '/^[[:space:]]*CustomLog[[:space:]]/ s/$/ env=app_http_access/' \
        /etc/apache2/sites-available/000-default.conf /etc/apache2/conf-available/other-vhosts-access-log.conf \
    && chmod 0644 /etc/cron.d/schedule-cron \
    && chmod +x /start-app.sh /start-cron.sh /sync-env.sh \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views \
        storage/framework/testing storage/logs storage/app/public

CMD ["/start-app.sh"]
