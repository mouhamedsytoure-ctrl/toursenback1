#!/bin/bash
set -e

INI="$(pwd)/php.ini"

php -c "$INI" artisan migrate --force
php -c "$INI" artisan config:cache
php -c "$INI" artisan route:cache
php -c "$INI" artisan view:cache

# planificateur (relances de signature) en arriere-plan dans le meme conteneur
php -c "$INI" artisan schedule:work > /dev/null 2>&1 &

exec php -c "$INI" -S "0.0.0.0:${PORT:-8000}" -t public
