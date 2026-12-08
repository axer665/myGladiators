#!/bin/sh
set -e

cd /var/www/backend

if [ ! -f vendor/autoload.php ]; then
    composer install --no-interaction --prefer-dist
fi

php database/migrate.php

exec docker-php-entrypoint "$@"
