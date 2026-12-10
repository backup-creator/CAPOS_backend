#!/usr/bin/env bash
set -euo pipefail

if [ "${CONFIRM_RESTORE:-}" != "YES" ]; then
    echo "Set CONFIRM_RESTORE=YES to replace the configured database." >&2
    exit 2
fi

backup_file="${1:-}"
if [ -z "$backup_file" ] || [ ! -f "$backup_file" ]; then
    echo "Provide an existing .sql or .sql.gz backup file." >&2
    exit 2
fi

case "$backup_file" in
    *.gz)
        gzip -dc "$backup_file" |
            docker compose exec -T db sh -lc \
                'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u"$MYSQL_USER" "$MYSQL_DATABASE"'
        ;;
    *)
        docker compose exec -T db sh -lc \
            'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u"$MYSQL_USER" "$MYSQL_DATABASE"' < "$backup_file"
        ;;
esac

echo "Restore completed. Verify the application and audit records before reopening traffic."
