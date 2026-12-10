#!/usr/bin/env bash
set -euo pipefail
umask 077

if ! command -v docker >/dev/null 2>&1; then
    echo "Docker Compose is required to create a database backup." >&2
    exit 1
fi

backup_dir="${BACKUP_DIR:-./backups}"
mkdir -p "$backup_dir"
backup_file="$backup_dir/capos-$(date -u +%Y%m%dT%H%M%SZ).sql.gz"

docker compose exec -T db sh -lc \
    'MYSQL_PWD="$MYSQL_PASSWORD" mysqldump --single-transaction --no-tablespaces --routines --triggers -u"$MYSQL_USER" "$MYSQL_DATABASE"' \
    | gzip -c > "$backup_file"

echo "Database backup created: $backup_file"
