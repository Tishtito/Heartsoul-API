#!/usr/bin/env bash
# Talks to the production deploy drop folder on cPanel over FTPS (explicit TLS, certificate checked).
# The cron job deploy/cpanel/deploy-runner.sh (in the Heartsoul-API repo) does the work on the server.
# The same file lives in both repos (Heartsoul-API and Heartsoul): keep them in step.
#
# Env: FTP_HOST, FTP_USER, FTP_PASSWORD, and optional FTP_PORT (21), FTP_DIR (/ = the FTP account's home)
#
#   cpanel-ftp.sh send <app> <release> <archive.tar.gz>   upload a build, then ask for it to go live
#   cpanel-ftp.sh request <app> <name> <line>             ask for an action, e.g. "rollback" or "seed"
#   cpanel-ftp.sh wait <app>__<name> [seconds]            wait for the result, print the server log,
#                                                          fail unless it says ok
set -euo pipefail

: "${FTP_HOST:?}" "${FTP_USER:?}" "${FTP_PASSWORD:?}"
URL="ftp://$FTP_HOST:${FTP_PORT:-21}/$(printf '%s' "${FTP_DIR:-/}" | sed 's#^/*##; s#/*$##')"
URL="${URL%/}"

# Credentials go through a netrc file so they never show in the process list or the log.
NETRC="$(mktemp)"
trap 'rm -f "$NETRC"' EXIT
printf 'machine %s login %s password %s\n' "$FTP_HOST" "$FTP_USER" "$FTP_PASSWORD" > "$NETRC"

ftp_once() {
  curl --silent --show-error --fail --ssl-reqd --tlsv1.2 --netrc-file "$NETRC" --connect-timeout 20 "$@"
}
ftp() { ftp_once --retry 3 --retry-delay 5 --retry-all-errors "$@"; }

# Upload under a temporary name, then rename, so the runner never sees half a file.
put_ready() {
  local name="$1" line="$2" tmp
  tmp="$(mktemp)"
  printf '%s\n' "$line" > "$tmp"
  ftp -T "$tmp" -Q "-RNFR $name.ready.part" -Q "-RNTO $name.ready" "$URL/$name.ready.part"
  rm -f "$tmp"
}

case "${1:-}" in
  send)
    app="$2" release="$3" archive="$4"
    name="${app}__${release}"
    sum="$(sha256sum "$archive" | cut -d' ' -f1)"
    echo "Uploading $name.tar.gz ($(du -h "$archive" | cut -f1))"
    ftp -T "$archive" "$URL/$name.tar.gz"
    put_ready "$name" "sha256 $sum"
    echo "Queued $name"
    ;;
  request)
    app="$2" name="${app}__$3" line="$4"
    put_ready "$name" "$line"
    echo "Queued $name: $line"
    ;;
  wait)
    name="$2" timeout="${3:-300}" waited=0
    echo "Waiting for the server to pick up $name (the cron job runs every minute)..."
    until result="$(ftp_once "$URL/status/$name.result" 2>/dev/null)"; do
      if (( waited >= timeout )); then
        echo "::error::No result for $name after ${timeout}s. Is the deploy-runner cron job set up? See deploy/cpanel/README.md in Heartsoul-API."
        exit 1
      fi
      sleep 10; waited=$((waited + 10))
    done
    echo "----- server log: $name -----"
    ftp "$URL/status/$name.log" || true
    echo "-----------------------------"
    if [[ "$(printf '%s' "$result" | tr -d '[:space:]')" == ok ]]; then
      echo "$name: ok"
    else
      echo "::error::$name failed on the server. See the server log above."
      exit 1
    fi
    ;;
  *)
    sed -n '2,15p' "$0"; exit 1 ;;
esac
