#!/usr/bin/env bash
# Run on the VPS as the deploy user to put the previous release back live.
# Usage: rollback.sh <api|admin|portal|web> [release-folder-name]
# Without a release name it goes back one release from the current one.
# Note: for the API this does NOT undo database migrations. Roll those back by hand if a release changed the schema.
set -euo pipefail

APP="${1:?Usage: rollback.sh <api|admin|portal|web> [release]}"
case "$APP" in api|admin|portal|web) ;; *) echo "Unknown app: $APP" >&2; exit 1 ;; esac

BASE="${BASE_DIR:-/home/tito/heartsoul}"
PHP="${PHP_BIN:-php8.4}"
# The API lives in backend/, the three frontends in frontend/<app>/.
if [[ "$APP" == api ]]; then APP_DIR="$BASE/backend"; else APP_DIR="$BASE/frontend/$APP"; fi
CURRENT="$(basename "$(readlink -f "$APP_DIR/current")")"

if [[ -n "${2:-}" ]]; then
  TARGET="$2"
else
  TARGET="$(ls -1 "$APP_DIR/releases" | sort | grep -B1 -x -- "$CURRENT" | head -n1)"
  [[ "$TARGET" != "$CURRENT" ]] || { echo "No release older than $CURRENT to roll back to." >&2; exit 1; }
fi
[[ -d "$APP_DIR/releases/$TARGET" ]] || { echo "Release $TARGET not found." >&2; exit 1; }

echo "Rolling $APP back: $CURRENT -> $TARGET"
ln -sfn "$APP_DIR/releases/$TARGET" "$APP_DIR/current.tmp"
mv -Tf "$APP_DIR/current.tmp" "$APP_DIR/current"

if [[ "$APP" == api ]]; then
  (cd "$APP_DIR/current" && "$PHP" artisan optimize --no-interaction)
  sudo -n /usr/bin/systemctl reload "${PHP_FPM_SERVICE:-php8.4-fpm}"
  "$PHP" "$APP_DIR/current/artisan" queue:restart --no-interaction
fi

echo "Done. $APP is now on $TARGET"
