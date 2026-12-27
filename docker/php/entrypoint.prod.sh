#!/bin/sh
set -e

if [ "$(id -u)" = "0" ]; then
  mkdir -p /var/www/html/storage/logs \
    /var/www/html/storage/framework/cache/data \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/views \
    /var/www/html/storage/app/public \
    /var/www/html/bootstrap/cache
  chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache
  chmod 775 /var/www/html/storage/logs
fi

exec "$@"
