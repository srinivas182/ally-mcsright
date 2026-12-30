#!/usr/bin/env bash
# RightAlly backup (DP1). Run nightly from the server's cron, and by deploy.sh before every change:
#
#   15 3 * * * cd /opt/rightally && scripts/ops/backup.sh >> /var/log/rightally-backup.log 2>&1
#
# Saves the database (a consistent snapshot, without locking anyone out) and the uploaded files into BACKUP_DIR
# (default /var/backups/rightally), keeps only the newest 5 on the server (30 Dec 2026, the shared server's disk filled
# up; BACKUP_KEEP in .env changes it), and, when BACKUP_REMOTE is set in .env (an rclone remote such as
# "r2:rightally-backups"), copies them off the server too, where the long-term copies live. A backup only on the same
# server is not a backup. Only RightAlly's own backup folder is ever touched.
set -euo pipefail
cd "$(dirname "$0")/../.."

COMPOSE=(docker compose -f compose.prod.yaml)
env_value() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }
DIR="$(env_value BACKUP_DIR || true)"; DIR="${DIR:-/var/backups/rightally}"
KEEP="$(env_value BACKUP_KEEP || true)"; KEEP="${KEEP:-5}"
[[ "${KEEP}" =~ ^[0-9]+$ ]] && [ "${KEEP}" -ge 1 ] || KEEP=5
REMOTE="$(env_value BACKUP_REMOTE || true)"
DB="$(env_value DB_DATABASE)"; DB="${DB:-rightally}"
STAMP="$(date -u +%Y%m%d-%H%M%S)"

mkdir -p "${DIR}"
chmod 700 "${DIR}"

# keep_newest N: keeps the newest N backups (each is a db-STAMP.sql.gz with its files-STAMP.tar.gz) and deletes the rest.
keep_newest() {
    local n="$1" stamp
    for stamp in $(find "${DIR}" -maxdepth 1 -name 'db-*.sql.gz' -printf '%f\n' | sed -E 's/^db-(.*)\.sql\.gz$/\1/' | sort -r | tail -n +"$((n + 1))"); do
        rm -f "${DIR}/db-${stamp}.sql.gz" "${DIR}/files-${stamp}.tar.gz"
        echo "  Removed the older backup ${stamp}"
    done
    # A files archive whose database dump is gone is not a usable backup.
    while IFS= read -r f; do
        stamp="${f#files-}"; stamp="${stamp%.tar.gz}"
        [ -f "${DIR}/db-${stamp}.sql.gz" ] || { rm -f "${DIR:?}/${f}"; echo "  Removed ${f} (no database dump with it)"; }
    done < <(find "${DIR}" -maxdepth 1 -name 'files-*.tar.gz' -printf '%f\n')
}
# Room first: the new backup makes it ${KEEP} again.
keep_newest "$((KEEP - 1 > 0 ? KEEP - 1 : 1))"

echo "Database → ${DIR}/db-${STAMP}.sql.gz"
"${COMPOSE[@]}" exec -T mysql sh -c 'exec mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --quick --routines --triggers --events --hex-blob "$0"' "${DB}" \
    | gzip -9 > "${DIR}/db-${STAMP}.sql.gz"
gzip -t "${DIR}/db-${STAMP}.sql.gz"

echo "Files → ${DIR}/files-${STAMP}.tar.gz"
"${COMPOSE[@]}" exec -T app tar -C /var/www/html/storage -czf - app > "${DIR}/files-${STAMP}.tar.gz"

chmod 600 "${DIR}"/*-"${STAMP}".*
keep_newest "${KEEP}"
echo "Backups on this server: $(find "${DIR}" -maxdepth 1 -name 'db-*.sql.gz' | wc -l) (newest ${KEEP} kept)"

if [ -n "${REMOTE}" ]; then
    if command -v rclone >/dev/null; then
        rclone copy "${DIR}" "${REMOTE}" --include "*-${STAMP}.*" && echo "Copied off the server to ${REMOTE}."
    else
        echo "BACKUP_REMOTE is set but rclone is not installed: the backup is only on this server." >&2
    fi
else
    echo "Note: BACKUP_REMOTE is not set, so this backup is only on this server."
fi
echo "Backup ${STAMP} done."
