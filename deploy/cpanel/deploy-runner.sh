#!/usr/bin/env bash
# HeartSoul production deploy runner for cPanel shared hosting (no SSH needed).
#
# GitHub Actions uploads files over FTPS into ~/heartsoul/incoming/ and this script, run every minute
# by cPanel cron, picks them up:
#   <app>__<release>.tar.gz   the build                    app = api | admin | portal | web
#   <app>__<name>.ready       what to do, one line:        sha256 <hex>           deploy <name> (the archive's checksum)
#                                                          rollback [release]     go back one release, or to <release>
#                                                          seed                   php artisan db:seed --force (api only)
# For each .ready file it writes incoming/status/<app>__<name>.log, then .result ("ok" or "failed").
# GitHub Actions downloads those to show the outcome in the workflow run.
#
# Usage (cron):  deploy-runner.sh          process pending deploys
#                deploy-runner.sh worker   Laravel scheduler + queue worker (replaces supervisor)
#
# Overrides go in ~/heartsoul/config.sh, e.g.  PHP_BIN=/opt/alt/php84/usr/bin/php
set -uo pipefail
umask 022
export PATH=/usr/local/bin:/usr/bin:/bin

BASE="${HEARTSOUL_BASE:-$HOME/heartsoul}"
KEEP_RELEASES=5
# Domain document roots, as created in cPanel > Domains. Each becomes a link to the app's live release.
DOCROOT_API="$HOME/api.theheartsoul.co.ke"
DOCROOT_ADMIN="$HOME/admin.theheartsoul.co.ke"
DOCROOT_PORTAL="$HOME/portal.theheartsoul.co.ke"
DOCROOT_WEB="$HOME/public_html"
PHP_BIN="${PHP_BIN:-}"
# shellcheck source=/dev/null
[[ -f "$BASE/config.sh" ]] && . "$BASE/config.sh"

INCOMING="$BASE/incoming"
STATUS="$INCOMING/status"
LOGS="$BASE/logs"

log() { printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"; }

find_php() {
  local p
  # composer.lock needs PHP 8.4.1+ (Symfony 8), so 8.3 binaries are no use.
  for p in "$PHP_BIN" /opt/cpanel/ea-php85/root/usr/bin/php /opt/alt/php85/usr/bin/php \
           /opt/cpanel/ea-php84/root/usr/bin/php /opt/alt/php84/usr/bin/php \
           /usr/local/bin/php /usr/bin/php; do
    [[ -n "$p" && -x "$p" ]] || continue
    "$p" -r 'exit(PHP_VERSION_ID >= 80401 ? 0 : 1);' 2>/dev/null && { echo "$p"; return 0; }
  done
  echo "No PHP 8.4.1+ CLI found. Set PHP_BIN in $BASE/config.sh" >&2
  return 1
}

app_dir() { echo "$BASE/$1"; }

docroot_of() {
  case "$1" in
    api) echo "$DOCROOT_API" ;; admin) echo "$DOCROOT_ADMIN" ;;
    portal) echo "$DOCROOT_PORTAL" ;; web) echo "$DOCROOT_WEB" ;;
  esac
}

# Point the domain's document root at the live release. The first time, the folder cPanel created
# is moved to ~/heartsoul/docroot-backups/ and replaced by a link.
link_docroot() {
  local app="$1" docroot target
  docroot="$(docroot_of "$app")"
  if [[ "$app" == api ]]; then target="$(app_dir api)/current/public"; else target="$(app_dir "$app")/current"; fi
  [[ -L "$docroot" && "$(readlink "$docroot")" == "$target" ]] && return 0
  if [[ -e "$docroot" && ! -L "$docroot" ]]; then
    mkdir -p "$BASE/docroot-backups"
    local backup
    backup="$BASE/docroot-backups/$(basename "$docroot")-$(date +%Y%m%d%H%M%S)"
    echo "Moving the old document root $docroot to $backup"
    mv -- "$docroot" "$backup"
  fi
  ln -sfn "$target" "$docroot.tmp"
  mv -Tf "$docroot.tmp" "$docroot"
  echo "Linked $docroot -> $target"
}

switch_current() {
  local dir="$1" release="$2"
  ln -sfn "$dir/releases/$release" "$dir/current.tmp"
  mv -Tf "$dir/current.tmp" "$dir/current"
}

prune_releases() {
  local dir="$1" live old
  live="$(readlink -f "$dir/current")"
  ls -1 "$dir/releases" | sort | head -n "-$KEEP_RELEASES" | while read -r old; do
    [[ "$dir/releases/$old" == "$live" ]] || rm -rf -- "${dir:?}/releases/$old"
  done
}

# Laravel needs this after any change of the live API release.
refresh_api() {
  local php="$1" cur
  cur="$(app_dir api)/current"
  "$php" "$cur/artisan" optimize --no-interaction
  "$php" "$cur/artisan" queue:restart --no-interaction
}

deploy() {
  local app="$1" release="$2" archive="$3" dir rel php
  dir="$(app_dir "$app")"
  rel="$dir/releases/$release"
  [[ -e "$rel" ]] && { echo "Release $release already exists for $app"; return 1; }

  echo "==> Unpacking $app $release"
  mkdir -p "$rel"
  tar -xzf "$archive" -C "$rel"

  if [[ "$app" == api ]]; then
    php="$(find_php)"
    echo "PHP: $php ($("$php" -r 'echo PHP_VERSION;'))"
    local shared="$dir/shared"
    [[ -f "$shared/.env" ]] || { echo "Missing $shared/.env. Create it first (see deploy/cpanel/README.md)."; return 1; }
    mkdir -p "$shared"/storage/{app/public,framework/{cache/data,sessions,views,testing},logs}
    ln -sfn "$shared/.env" "$rel/.env"
    rm -rf "$rel/storage"
    ln -sfn "$shared/storage" "$rel/storage"
    mkdir -p "$rel/bootstrap/cache"

    echo "==> Migrating database"
    (cd "$rel" && "$php" artisan migrate --force --no-interaction)
    echo "==> Caching config, routes, events and views"
    (cd "$rel" && "$php" artisan optimize --no-interaction)
    # Same as "artisan storage:link", which fails on hosts that switch off PHP's symlink().
    ln -sfn "$shared/storage/app/public" "$rel/public/storage"

    echo "==> Switching current -> $release"
    switch_current "$dir" "$release"
    link_docroot api
    "$php" "$dir/current/artisan" queue:restart --no-interaction

    # Keep this runner in step with the repo. mv swaps the file, so the copy running now is not disturbed.
    local new="$rel/deploy/cpanel/deploy-runner.sh"
    if [[ -f "$new" ]] && bash -n "$new"; then
      cp "$new" "$BASE/bin/deploy-runner.sh.tmp" && chmod 700 "$BASE/bin/deploy-runner.sh.tmp" \
        && mv -f "$BASE/bin/deploy-runner.sh.tmp" "$BASE/bin/deploy-runner.sh"
    fi
  else
    [[ -f "$rel/index.html" ]] || { echo "index.html missing from the $app build"; return 1; }
    echo "==> Switching current -> $release"
    switch_current "$dir" "$release"
    link_docroot "$app"
  fi

  prune_releases "$dir"
  echo "==> $app $release is live"
}

rollback() {
  local app="$1" target="${2:-}" dir live
  dir="$(app_dir "$app")"
  live="$(basename "$(readlink -f "$dir/current")")"
  if [[ -z "$target" ]]; then
    target="$(ls -1 "$dir/releases" | sort | grep -B1 -x -- "$live" | head -n1)"
    [[ -n "$target" && "$target" != "$live" ]] || { echo "No release older than $live to roll back to."; return 1; }
  fi
  [[ -d "$dir/releases/$target" ]] || { echo "Release $target not found. Available:"; ls -1 "$dir/releases"; return 1; }
  echo "==> Rolling $app back: $live -> $target"
  switch_current "$dir" "$target"
  [[ "$app" == api ]] && refresh_api "$(find_php)"
  echo "==> $app is now on $target (database migrations are NOT undone)"
}

seed() {
  local php
  php="$(find_php)"
  echo "==> php artisan db:seed --force"
  (cd "$(app_dir api)/current" && "$php" artisan db:seed --force --no-interaction)
}

process() {
  local ready="$1" name app kind arg rc
  name="$(basename "$ready" .ready)"
  app="${name%%__*}"

  if [[ ! "$name" =~ ^(api|admin|portal|web)__[A-Za-z0-9-]+$ ]]; then
    log "Ignoring $name: bad file name"; rm -f -- "$ready"; return
  fi
  read -r kind arg _ < "$ready" || true

  log "Starting $name ($kind)"
  (
    set -euo pipefail
    echo "$(date '+%Y-%m-%d %H:%M:%S') $name: $kind ${arg:-}"
    case "$kind" in
      sha256)
        release="${name#*__}"
        archive="$INCOMING/$name.tar.gz"
        [[ "$release" =~ ^[0-9]{14}-[0-9a-f]{7}$ ]] || { echo "Bad release name $release"; exit 1; }
        [[ -f "$archive" ]] || { echo "Archive $name.tar.gz was not uploaded"; exit 1; }
        echo "$arg  $archive" | sha256sum -c --quiet - || { echo "Checksum mismatch: the upload is incomplete or damaged"; exit 1; }
        deploy "$app" "$release" "$archive"
        ;;
      rollback)
        [[ -z "${arg:-}" || "$arg" =~ ^[0-9]{14}-[0-9a-f]{7}$ ]] || { echo "Bad release name $arg"; exit 1; }
        rollback "$app" "${arg:-}"
        ;;
      seed)
        [[ "$app" == api ]] || { echo "seed is only for api"; exit 1; }
        seed
        ;;
      *) echo "Unknown request '$kind'"; exit 1 ;;
    esac
  ) > "$STATUS/$name.log" 2>&1
  rc=$?  # not "|| rc=$?": that would switch off set -e inside the block above

  rm -f -- "$ready" "$INCOMING/$name.tar.gz"
  if [[ $rc -eq 0 ]]; then echo ok > "$STATUS/$name.result"; else echo failed > "$STATUS/$name.result"; fi
  cat "$STATUS/$name.log"
  log "Finished $name: $(cat "$STATUS/$name.result")"
}

run_deploys() {
  exec 9>"$BASE/.deploy.lock"
  flock -n 9 || exit 0

  shopt -s nullglob
  local ready
  for ready in "$INCOMING"/*.ready; do  # globs come sorted, so older releases go first
    process "$ready"
  done

  # Housekeeping: old status files, and archives whose .ready never arrived.
  find "$STATUS" -maxdepth 1 -type f -mtime +14 -delete 2>/dev/null
  find "$INCOMING" -maxdepth 1 -type f -name '*.tar.gz' -mmin +180 -delete 2>/dev/null
}

run_worker() {
  local cur php
  cur="$(app_dir api)/current"
  [[ -f "$cur/artisan" ]] || exit 0
  php="$(find_php)" || exit 1
  "$php" "$cur/artisan" schedule:run --no-interaction
  # One worker at a time; it stops when the queue is empty or after 50 s, and cron starts the next one.
  exec 8>"$BASE/.worker.lock"
  flock -n 8 || exit 0
  "$php" "$cur/artisan" queue:work --stop-when-empty --max-time=50 --tries=3 --no-interaction
}

mkdir -p "$STATUS" "$LOGS" "$BASE/bin" "$BASE"/{api,admin,portal,web}/releases "$BASE/api/shared"
# The web server (another user) may pass through to the releases but not list them; drop folder, logs and
# scripts stay private.
chmod 711 "$BASE" "$BASE"/{api,admin,portal,web} "$BASE"/{api,admin,portal,web}/releases "$BASE/api/shared" 2>/dev/null
chmod 700 "$INCOMING" "$LOGS" "$BASE/bin" 2>/dev/null
[[ -f "$BASE/api/shared/.env" ]] && chmod 600 "$BASE/api/shared/.env"

case "${1:-deploy}" in
  deploy) run_deploys ;;
  worker) run_worker ;;
  *) echo "Usage: $0 [deploy|worker]" >&2; exit 1 ;;
esac
