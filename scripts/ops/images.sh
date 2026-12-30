#!/usr/bin/env bash
# Disk space helpers for RightAlly's Docker images (30 Dec 2026, the shared server's disk filled up). Sourced by
# scripts/ops/deploy.sh (before and after every deploy) and scripts/ops/cleanup.sh (every day). They only ever touch
# this app's two images (rightally-app, rightally-web) and leftovers labelled as RightAlly's; never another app's
# images, a running container, volumes or backups. Needs COMPOSE set by the caller.

APP_IMAGES=(rightally-app rightally-web)
REGISTRY="${RIGHTALLY_IMAGE_REPO:-ghcr.io/srinivas182/ally-mcsright}"

space() { echo "Free space on / ${1}:"; df -h / | sed 's/^/  /'; }

# The release that is live now: what the app container runs, else what the last good deploy wrote down (else the old
# "current" tag from before 30 Dec 2026).
live_release() {
    local id img
    id="$("${COMPOSE[@]}" ps -q app 2>/dev/null | head -n 1 || true)"
    if [ -n "${id}" ]; then
        img="$(docker inspect -f '{{.Config.Image}}' "${id}" 2>/dev/null || true)"
        case "${img}" in rightally-app:?*) echo "${img#rightally-app:}"; return 0 ;; esac
    fi
    if [ -s .live-release ]; then head -n 1 .live-release; return 0; fi
    docker image inspect rightally-app:current --format '{{ index .Config.Labels "rightally.release" }}' 2>/dev/null || true
}

# The release before the live one, as the last good deploy wrote it down (line 2 of .live-release), when line 1 is the
# live release. Empty when unknown (then prune_releases falls back to image dates).
previous_release() {
    local live="$1"
    [ -s .live-release ] && [ "$(head -n 1 .live-release)" = "${live}" ] && sed -n 2p .live-release || true
}

# keep_two <live release>: the live release and the one before it stay; every other release of this app goes.
keep_two() {
    local live="$1" prev
    prev="$(previous_release "${live}")"
    if [ -n "${prev}" ]; then prune_releases "${live} ${prev}" 0; else prune_releases "${live}" 1; fi
}

# prune_releases "<releases to keep>" <how many other releases to keep as well>
# The others kept are the newest ones OLDER than the first release named (the ones you can go back to; a newer one is
# a release that failed). Removes every other tag of rightally-app and rightally-web (and the old "current" alias). An image a running
# container uses is never deleted: its tag is only removed when the image has another tag to keep it.
prune_releases() {
    local keep=" $1 " extra="${2:-0}" first="${1%% *}" used repo tag id ntags kept since created
    used=" $(docker ps -q | xargs -r docker inspect -f '{{.Image}}' 2>/dev/null | tr '\n' ' ') "
    for repo in "${APP_IMAGES[@]}"; do
        kept=0
        since="$([ -n "${first}" ] && docker image inspect -f '{{.Created}}' "${repo}:${first}" 2>/dev/null || true)"
        # Newest first (docker's own order).
        for tag in $(docker image ls "${repo}" --format '{{.Tag}}' | grep -vx '<none>' || true); do
            [[ "${keep}" == *" ${tag} "* ]] && continue
            if [ "${tag}" != current ] && [ "${kept}" -lt "${extra}" ]; then
                created="$(docker image inspect -f '{{.Created}}' "${repo}:${tag}" 2>/dev/null || true)"
                if [ -z "${since}" ] || [[ "${created}" < "${since}" ]]; then kept=$((kept + 1)); continue; fi
            fi
            id="$(docker image inspect -f '{{.Id}}' "${repo}:${tag}" 2>/dev/null || true)"
            [ -n "${id}" ] || continue
            if [[ "${used}" == *" ${id} "* ]]; then
                ntags="$(docker image inspect -f '{{len .RepoTags}}' "${id}" 2>/dev/null || echo 1)"
                [ "${ntags}" -gt 1 ] || { echo "  Kept ${repo}:${tag} (a running container uses it)."; continue; }
            fi
            docker image rm "${repo}:${tag}" >/dev/null 2>&1 && echo "  Removed ${repo}:${tag}" || true
        done
    done
    # Names the images had in GitHub's registry; the local names above are what is kept.
    for ref in $(docker image ls --format '{{.Repository}}:{{.Tag}}' | grep -F "${REGISTRY}/" || true); do
        docker image rm "${ref}" >/dev/null 2>&1 || true
    done
}

# Unnamed leftovers of THIS app's images, and build cache older than 3 days.
prune_leftovers() {
    docker image prune -f --filter label=rightally.app >/dev/null 2>&1 || true
    docker image prune -f --filter label=rightally.release >/dev/null 2>&1 || true
    docker builder prune -af --filter until=72h >/dev/null 2>&1 || true
}

