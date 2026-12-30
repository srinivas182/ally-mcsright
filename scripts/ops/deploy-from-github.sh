#!/usr/bin/env bash
# Automatic deploys (Dec 2026): GitHub runs this on the server after every merge to main, through an SSH key that can run
# nothing else (the "command=" in authorized_keys; docs/ops/02-auto-deploy.md).
#
# - One deploy at a time: a second merge waits for the first to finish.
# - The full output goes to /var/log/rightally-deploy.log on the server; GitHub only sees a short summary, because the
#   repository's logs may be public.
# - Purges Cloudflare's cache afterwards when CF_PURGE_TOKEN and CF_ZONE_ID are in .env (optional).
# - AUTO_DEPLOY=off in .env pauses automatic deploys (manual deploys still work).
# - 30 Dec 2026: GitHub builds the images and sends, on this connection's input (never on a command line), the commit
#   to deploy and a GitHub login that only lasts while that GitHub job runs. The server pulls the finished images, so
#   no build cache piles up here. The login is removed again when the deploy ends. Without them it builds as before.
set -euo pipefail
cd "$(dirname "$0")/../.."

LOG=/var/log/rightally-deploy.log
env_value() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | tr -d '"' || true; }

# 30 Dec 2026: the daily GitHub job asks for "cleanup" instead of "deploy": it only clears old RightAlly images and
# build cache (scripts/ops/cleanup.sh), also while deploys are paused, waits for any running deploy first, and never restarts anything.
if [ "${SSH_ORIGINAL_COMMAND:-deploy}" = "cleanup" ]; then
    exec 9>/var/lock/rightally-deploy.lock
    flock -w 1800 9 || { echo "A deploy is still running after 30 minutes; the clean-up runs tomorrow." >&2; exit 1; }
    echo "Free space before: $(df -h / | awk 'NR==2 {print $4" free of "$2" ("$5" used)"}')"
    bash scripts/ops/cleanup.sh >>"$LOG" 2>&1 || { echo "The clean-up did not finish; details are on the server in ${LOG}." >&2; exit 1; }
    echo "Free space after: $(df -h / | awk 'NR==2 {print $4" free of "$2" ("$5" used)"}')"
    echo "This app's images kept: $(docker image ls --format '{{.Repository}}:{{.Tag}}' | grep -E '^rightally-(app|web):' | tr '\n' ' ')"
    exit 0
fi

if [ "$(env_value AUTO_DEPLOY)" = "off" ]; then
    echo "Automatic deploys are paused on the server (AUTO_DEPLOY=off in .env). Nothing changed."
    exit 0
fi

COMMIT=""; REG_USER=""; REG_TOKEN=""
if [ ! -t 0 ]; then
    while IFS= read -r -t 10 line; do
        case "${line}" in
            commit\ *) COMMIT="${line#commit }" ;;
            user\ *) REG_USER="${line#user }" ;;
            token\ *) REG_TOKEN="${line#token }" ;;
        esac
    done || true
fi
# Only well-formed values are used; anything else is ignored.
[[ "${COMMIT}" =~ ^[0-9a-f]{40}$ ]] || COMMIT=""
[[ "${REG_USER}" =~ ^[A-Za-z0-9._-]{1,64}(\[bot\])?$ ]] || REG_USER=""
[[ "${REG_TOKEN}" =~ ^[A-Za-z0-9_.-]{20,400}$ ]] || REG_TOKEN=""

exec 9>/var/lock/rightally-deploy.lock
if ! flock -w 1800 9; then
    echo "Another deploy is still running after 30 minutes. Nothing changed." >&2
    exit 1
fi

{ echo; echo "==== $(date -u '+%Y-%m-%d %H:%M:%S UTC') automatic deploy from GitHub ===="; } >>"$LOG"
REGISTRY_HOST=ghcr.io
logged_in=0
if [ -n "${COMMIT}" ] && [ -n "${REG_USER}" ] && [ -n "${REG_TOKEN}" ]; then
    if printf '%s' "${REG_TOKEN}" | docker login "${REGISTRY_HOST}" -u "${REG_USER}" --password-stdin >/dev/null 2>&1; then
        logged_in=1
    else
        echo "Could not sign in to GitHub's image registry; the server builds the image itself this time."
    fi
fi
unset REG_TOKEN
trap '[ "${logged_in}" = 1 ] && docker logout "${REGISTRY_HOST}" >/dev/null 2>&1 || true' EXIT

echo "Free space before: $(df -h / | awk 'NR==2 {print $4" free of "$2" ("$5" used)"}')"
if DEPLOY_COMMIT="$([ "${logged_in}" = 1 ] && echo "${COMMIT}" || true)" bash scripts/ops/deploy.sh main >>"$LOG" 2>&1; then
    echo "Deploy finished: $(git rev-parse --short=8 HEAD) is live."
    echo "Free space after: $(df -h / | awk 'NR==2 {print $4" free of "$2" ("$5" used)"}')"
    echo "This app's images kept: $(docker image ls --format '{{.Repository}}:{{.Tag}}' | grep -E '^rightally-(app|web):' | tr '\n' ' ')"
else
    echo "The deploy did not finish; the previous release was put back if needed. Details are on the server in ${LOG}." >&2
    echo "Free space now: $(df -h / | awk 'NR==2 {print $4" free of "$2" ("$5" used)"}')" >&2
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
