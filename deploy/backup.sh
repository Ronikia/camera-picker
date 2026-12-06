#!/usr/bin/env bash
# Резервная копия базы: ~/backups/camera_catalog-ГГГГ-ММ-ДД.dump, хранятся последние 7 дней.
# Запускается по cron (docs/deploy.md, шаг «Бэкап»). Восстановление:
#   pg_restore --clean --if-exists -h 127.0.0.1 -U camera_catalog -d camera_catalog <файл>
set -euo pipefail

cd "$(dirname "$0")/.."

# DB_* из .env проекта
set -a
# shellcheck disable=SC1091
source .env
set +a

backup_dir="$HOME/backups"
mkdir -p "$backup_dir"

PGPASSWORD="$DB_PASSWORD" pg_dump -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -Fc "$DB_NAME" \
    > "$backup_dir/camera_catalog-$(date +%F).dump"

find "$backup_dir" -name 'camera_catalog-*.dump' -mtime +7 -delete
