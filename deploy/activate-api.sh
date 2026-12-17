#!/usr/bin/env bash
# Runs on the VPS as the deploy user, called by .github/workflows/deploy.yml.
# Usage: activate-api.sh <release-folder-name>
# Links the shared .env and storage into the new release, migrates, caches, switches "current" and keeps 5 releases.
set -euo pipefail

APP_DIR="${APP_DIR:-/home/tito/heartsoul/backend}"
PHP_FPM_SERVICE="${PHP_FPM_SERVICE:-php8.4-fpm}"
KEEP_RELEASES="${KEEP_RELEASES:-5}"
PHP="${PHP_BIN:-php8.4}"

RELEASE="${1:?Usage: activate-api.sh <release-folder-name>}"
RELEASE_DIR="$APP_DIR/releases/$RELEASE"
SHARED="$APP_DIR/shared"

[[ -d "$RELEASE_DIR" ]] || { echo "Release $RELEASE_DIR not found" >&2; exit 1; }
[[ -f "$SHARED/.env" ]] || { echo "Missing $SHARED/.env (see deploy/README.md)" >&2; exit 1; }

echo "==> Linking shared .env and storage"
mkdir -p "$SHARED"/storage/{app/public,framework/{cache/data,sessions,views,testing},logs}
ln -sfn "$SHARED/.env" "$RELEASE_DIR/.env"
rm -rf "$RELEASE_DIR/storage"
ln -sfn "$SHARED/storage" "$RELEASE_DIR/storage"
mkdir -p "$RELEASE_DIR/bootstrap/cache"

cd "$RELEASE_DIR"

echo "==> Migrating database"
"$PHP" artisan migrate --force --no-interaction

echo "==> Caching config, routes, events and views"
"$PHP" artisan optimize --no-interaction
"$PHP" artisan storage:link --force --no-interaction >/dev/null

echo "==> Switching current -> $RELEASE"
ln -sfn "$RELEASE_DIR" "$APP_DIR/current.tmp"
mv -Tf "$APP_DIR/current.tmp" "$APP_DIR/current"

echo "==> Reloading PHP-FPM and restarting queue workers"
sudo -n /usr/bin/systemctl reload "$PHP_FPM_SERVICE"
"$PHP" "$APP_DIR/current/artisan" queue:restart --no-interaction

echo "==> Removing old releases (keeping $KEEP_RELEASES)"
cd "$APP_DIR/releases"
ls -1d -- */ 2>/dev/null | sed 's#/$##' | sort | head -n "-$KEEP_RELEASES" | while read -r old; do
  [[ "$APP_DIR/releases/$old" == "$(readlink -f "$APP_DIR/current")" ]] && continue
  rm -rf -- "$APP_DIR/releases/$old"
done

echo "==> Release $RELEASE is live"
