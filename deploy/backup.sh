#!/usr/bin/env bash
# Daily MySQL backup of the HeartSoul database, kept for 30 days (SRS NFR-12).
# Reads the DB_* settings from the shared .env, so the password lives in one place.
# Run by /etc/cron.d/heartsoul as the deploy user.
set -euo pipefail

ENV_FILE="${ENV_FILE:-/home/tito/heartsoul/backend/shared/.env}"
BACKUP_DIR="${BACKUP_DIR:-/home/tito/heartsoul/backups}"
KEEP_DAYS="${KEEP_DAYS:-30}"

env_value() {
  grep -E "^$1=" "$ENV_FILE" | tail -n1 | cut -d= -f2- | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'$/\1/"
}

DB_HOST="$(env_value DB_HOST)"
DB_PORT="$(env_value DB_PORT)"
DB_DATABASE="$(env_value DB_DATABASE)"
DB_USERNAME="$(env_value DB_USERNAME)"
DB_PASSWORD="$(env_value DB_PASSWORD)"

mkdir -p "$BACKUP_DIR"
umask 077

# Pass the password through a temporary option file so it never shows in `ps`.
CNF="$(mktemp)"
trap 'rm -f "$CNF"' EXIT
printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword="%s"\n' \
  "${DB_HOST:-127.0.0.1}" "${DB_PORT:-3306}" "$DB_USERNAME" "$DB_PASSWORD" > "$CNF"

FILE="$BACKUP_DIR/${DB_DATABASE}-$(date +%Y%m%d-%H%M%S).sql.gz"
mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --routines --triggers --no-tablespaces "$DB_DATABASE" | gzip -9 > "$FILE.part"
mv "$FILE.part" "$FILE"

find "$BACKUP_DIR" -name "${DB_DATABASE}-*.sql.gz" -mtime "+$KEEP_DAYS" -delete
echo "Backup written: $FILE"
