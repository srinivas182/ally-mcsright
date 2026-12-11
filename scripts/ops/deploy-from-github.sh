#!/usr/bin/env bash
# Automatic deploys (Dec 2026): GitHub runs this on the server after every merge to main, through an SSH key that can run
# nothing else (the "command=" in authorized_keys; docs/ops/02-auto-deploy.md).
#
# - One deploy at a time: a second merge waits for the first to finish.
# - The full output goes to /var/log/rightally-deploy.log on the server; GitHub only sees a short summary, because the
#   repository's logs may be public.
# - Purges Cloudflare's cache afterwards when CF_PURGE_TOKEN and CF_ZONE_ID are in .env (optional).
# - AUTO_DEPLOY=off in .env pauses automatic deploys (manual deploys still work).
set -euo pipefail
cd "$(dirname "$0")/../.."

LOG=/var/log/rightally-deploy.log
env_value() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | tr -d '"' || true; }

if [ "$(env_value AUTO_DEPLOY)" = "off" ]; then
    echo "Automatic deploys are paused on the server (AUTO_DEPLOY=off in .env). Nothing changed."
    exit 0
fi

exec 9>/var/lock/rightally-deploy.lock
if ! flock -w 1800 9; then
    echo "Another deploy is still running after 30 minutes. Nothing changed." >&2
    exit 1
fi

{ echo; echo "==== $(date -u '+%Y-%m-%d %H:%M:%S UTC') automatic deploy from GitHub ===="; } >>"$LOG"
if bash scripts/ops/deploy.sh main >>"$LOG" 2>&1; then
    echo "Deploy finished: $(git rev-parse --short=8 HEAD) is live."
else
    echo "The deploy did not finish; the previous release was put back if needed. Details are on the server in ${LOG}." >&2
    tail -n 5 "$LOG" | sed -E 's/(TOKEN|SECRET|KEY|PASSWORD)=[^ ]*/\1=…/g' >&2
    exit 1
fi

TOKEN="$(env_value CF_PURGE_TOKEN)"
ZONE="$(env_value CF_ZONE_ID)"
if [ -n "${TOKEN}" ] && [ -n "${ZONE}" ]; then
    if curl -fsS -X POST "https://api.cloudflare.com/client/v4/zones/${ZONE}/purge_cache" -H "Authorization: Bearer ${TOKEN}" \
        -H 'Content-Type: application/json' --data '{"purge_everything":true}' >/dev/null 2>>"$LOG"; then
        echo "Cloudflare cache purged."
    else
        echo "Cloudflare cache was not purged (check CF_PURGE_TOKEN and CF_ZONE_ID); purge it by hand."
    fi
else
    echo "Purge Cloudflare's cache by hand (or add CF_PURGE_TOKEN and CF_ZONE_ID to .env to do it automatically)."
fi
