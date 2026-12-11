# Database Backup and Restore Runbook

This runbook covers logical backups for CA-POS MySQL/MariaDB and PostgreSQL deployments. Backups contain tenant personal information and sales records: restrict access, encrypt them at rest and in transit, and follow the retention policy configured for the deployment.

## Before starting

1. Confirm the database engine, host, database name, and the intended backup destination.
2. Use a database account with only the permissions needed for backup or restore.
3. Store client credentials in a protected MySQL option file or PostgreSQL `.pgpass` file outside the repository. Do not put passwords in shell history or backup filenames.
4. For a production restore, announce a maintenance window, stop application writes, and preserve the original database until verification succeeds.
5. Back up uploaded media separately; a logical database dump does not contain the media volume.

## Create a logical backup

Create a restricted backup directory and use a timestamped filename:

```sh
umask 077
export BACKUP_DIR="${BACKUP_DIR:-./backups}"
mkdir -p "$BACKUP_DIR"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
```

### MySQL or MariaDB

Create `/secure/path/mysql-client.cnf` outside the repository with `[client]`, `host`, `user`, and `password` entries, and restrict it to the database operator:

```sh
mysqldump \
  --defaults-extra-file=/secure/path/mysql-client.cnf \
  --single-transaction --routines --triggers --events \
  --databases "$DB_DATABASE" \
  | gzip > "$BACKUP_DIR/capos-${STAMP}.sql.gz"
gzip -t "$BACKUP_DIR/capos-${STAMP}.sql.gz"
```

`--single-transaction` provides a consistent snapshot for transactional tables. Avoid schema changes while the dump is running.

### PostgreSQL

Configure `.pgpass` outside the repository and restrict its permissions:

```sh
chmod 600 "$HOME/.pgpass"
pg_dump --format=custom --no-owner --no-acl \
  --dbname="$DB_URL" \
  | gzip > "$BACKUP_DIR/capos-${STAMP}.dump.gz"
gzip -t "$BACKUP_DIR/capos-${STAMP}.dump.gz"
```

Encrypt and copy the verified archive to the deployment's protected off-site backup storage. Record its checksum and retention expiry in the approved backup inventory; do not put tenant data in source control.

## Restore into a fresh database

Restore into a newly provisioned, empty database first. Do not overwrite the source database during the initial restore test.

### MySQL or MariaDB

Create the destination database using an authorized database administrator, then restore:

```sh
gzip -dc "$BACKUP_FILE" \
  | mysql --defaults-extra-file=/secure/path/mysql-client.cnf "$RESTORE_DATABASE"
```

### PostgreSQL

Create a fresh destination database, then restore the custom-format dump:

```sh
createdb --maintenance-db="$PG_MAINTENANCE_DB" "$RESTORE_DATABASE"
gzip -dc "$BACKUP_FILE" \
  | pg_restore --no-owner --no-acl --dbname="$RESTORE_DATABASE"
```

### Application verification

Point an isolated application instance at the restored database and its corresponding media backup. Set `APP_DEBUG=false` and load credentials from the deployment secret manager. Then run:

```sh
php artisan migrate:status
php artisan migrate --force
php artisan capos:sync-plans
php artisan capos:reconcile-v15
curl --fail --silent --show-error "$APP_URL/api/health"
```

Confirm that the health response reports `status: "ok"` and all app, database, and sodium checks as `"ok"`. Check login, tenant scoping, plan/subscription state, recent sales, inventory, and media access with authorized synthetic test accounts before reopening traffic. Do not run demo seeders on a production restore.

## Production cutover and rollback

1. Keep the original database and its credentials unchanged until the restored instance passes verification.
2. During the announced window, stop writers and capture a final incremental or full backup if the platform supports it.
3. Update the application database secret to the verified restore target and restart the application.
4. Verify `/api/health`, tenant authentication, and a read-only sales/report view before enabling writes.
5. If verification fails, point the application back to the untouched original database, restart it, and confirm health before reopening traffic.
6. Preserve both database copies and logs for the incident review. Remove the failed restore only after confirming it contains no unique post-backup writes and the retention policy permits removal.
