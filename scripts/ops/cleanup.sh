#!/usr/bin/env bash
# RightAlly daily disk clean-up (30 Dec 2026). Run on the server from the RightAlly folder, by the daily GitHub job
# (.github/workflows/server-cleanup.yml through scripts/ops/deploy-from-github.sh), by cron, or by hand:
#
#   scripts/ops/cleanup.sh
#
# Keeps the live release and the one before it (for going back), removes older RightAlly images, RightAlly's unnamed
# leftovers and build cache older than 3 days, and logs the free space before and after. It never stops, restarts or
# changes anything that is running, and never touches other apps' images, containers, volumes or backups.
set -euo pipefail
cd "$(dirname "$0")/../.."

COMPOSE=(docker compose -f compose.prod.yaml)
# shellcheck source=scripts/ops/images.sh
source scripts/ops/images.sh # the RightAlly folder (cd above)

echo "==== $(date -u '+%Y-%m-%d %H:%M:%S UTC') daily clean-up ===="
LIVE="$(live_release)"
space "before"
prune_releases "${LIVE}" 1
prune_leftovers
space "after"
echo "This app's images kept: $(docker image ls --format '{{.Repository}}:{{.Tag}}' | grep -E '^rightally-(app|web):' | tr '\n' ' ')"
