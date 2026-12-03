ARG PHP_IMAGE
ARG NODE_IMAGE

FROM ${PHP_IMAGE} AS phpdeps
ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /app

RUN apt-get update && apt-get upgrade -y \
    && apt-get install -y --no-install-recommends \
        cron supervisor zip unzip libzip-dev zlib1g-dev libicu-dev \
        libpq-dev netcat-traditional default-mysql-client \
    && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-install exif pcntl posix mysqli pdo pdo_mysql pdo_pgsql zip intl
COPY --from=composer/composer:2-bin /composer /usr/bin/composer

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
    && touch /var/log/cron.log \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views \
        storage/framework/testing storage/logs storage/app/public

CMD ["/start-app.sh"]
