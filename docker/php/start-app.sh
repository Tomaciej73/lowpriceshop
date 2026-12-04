#!/bin/bash

# Web requests, queue workers and scheduled commands share runtime files.
umask 0007

# Setup the environment file if it doesn't exist
if [ ! -f ".env" ] || ! grep -q . ".env" ; then
    cp .env.example .env
fi

bash "$(dirname "$0")/sync-env.sh" || exit 1

if ! grep -Eq '^APP_KEY=base64:[^[:space:]]+' .env; then
    php artisan key:generate --force
fi

# Ensure storage exists
mkdir -p storage/framework/sessions \
    && mkdir -p storage/framework/cache \
    && mkdir -p storage/framework/views \
    && mkdir -p storage/framework/testing \
    && mkdir -p storage/logs \
    && mkdir -p storage/app/public

# Setup storage and clear caches
php artisan storage:link
php artisan config:clear

# Wait for the database to be available
while ! nc -z "${DB_HOST}" "${DB_PORT}"; do
  >&2 echo "Baza danych niedostępna - ponawiam połączenie"
  sleep 1
done

# Run migrations and seed the database if required
php artisan cenowiec:init-db

# Cache it all
php artisan optimize:clear
php artisan cache:clear
php artisan optimize
php artisan icons:cache
php artisan config:cache
php artisan route:cache
php artisan event:cache
php artisan cenowiec:regenerate-price-cache

# Initialization runs as root. Hand its files to the web/worker account and
# preserve the shared group on directories created later by root cron jobs.
chown -R www-data:www-data storage bootstrap/cache
find storage bootstrap/cache -type d -exec chmod 2770 {} +
find storage bootstrap/cache -type f -exec chmod 0660 {} +

# Install xdebug if running in Lando environment
if [ ! -z "${LANDO_INFO}" ]; then
    pecl install xdebug && docker-php-ext-enable xdebug
fi

# Start supervisor that handles cron and apache
export LOG_HTTP_REQUESTS="$(php -r '$config = require "bootstrap/cache/config.php"; echo !empty($config["diagnostics"]["audit_requests"]) ? "1" : "0";')"
supervisord -c /etc/supervisor/conf.d/supervisord.conf
