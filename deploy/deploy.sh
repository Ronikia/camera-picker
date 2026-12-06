#!/usr/bin/env bash
# Обновление сайта на сервере: последняя версия из git → зависимости → миграции.
#   cd /var/www/camera-picker && deploy/deploy.sh
set -euo pipefail

cd "$(dirname "$0")/.."

git pull --ff-only
composer install --no-dev --optimize-autoloader --no-interaction
php scripts/migrate.php

# Сбросить кэш OPcache, чтобы PHP подхватил новый код
sudo systemctl reload php8.3-fpm

echo "Deployed: $(git log -1 --format='%h %s')"
