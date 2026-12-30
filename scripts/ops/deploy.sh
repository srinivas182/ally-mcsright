#!/usr/bin/env bash
# RightAlly deploy (DP1, docs/ops/01-vps-whm-deploy.md). Run on the server from the RightAlly folder:
#
#   scripts/ops/deploy.sh            the latest main
#   scripts/ops/deploy.sh v1.0.0     a tagged release (or any branch or commit)
#
# Takes a backup, gets the new image while the old one keeps serving, runs the database updates once, restarts
# everything, checks it answers, and puts the old release back if it does not.
#
# Disk (30 Dec 2026, the shared server filled up): only this app's images are kept, two releases at most (the live one
# and the one before it, for going back). Old ones are removed BEFORE the new image is fetched, so a full disk cannot
# stop the deploy, and again after it. Automatic deploys pull the image GitHub built (no build cache on the server);
# a manual deploy of a tag or branch builds here as before. Free space is logged before and after. Other apps' images,
# any running container, volumes and backups are never touched.
set -euo pipefail
cd "$(dirname "$0")/../.."

REF="${1:-main}"
COMPOSE=(docker compose -f compose.prod.yaml)
PORT="$(grep -E '^RIGHTALLY_PORT=' .env | cut -d= -f2 || true)"; PORT="${PORT:-8100}"
HQ="$(grep -E '^CORE_HQ_HOST=' .env | cut -d= -f2 || true)"; HQ="${HQ:-app.rightally.app}"
say() { printf '\n\033[1m%s\033[0m\n' "$*"; }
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

# Automatic deploys: the image GitHub built for this exact commit (the GitHub job logs in first).
pull_release() {
    local commit="$1" release
    docker pull --quiet "${REGISTRY}/app:${commit}" >/dev/null && docker pull --quiet "${REGISTRY}/web:${commit}" >/dev/null || return 1
    release="$(docker image inspect "${REGISTRY}/app:${commit}" --format '{{ index .Config.Labels "rightally.release" }}' 2>/dev/null || true)"
    [ -n "${release}" ] && export APP_RELEASE="${release}"
    docker tag "${REGISTRY}/app:${commit}" "rightally-app:${APP_RELEASE}"
    docker tag "${REGISTRY}/web:${commit}" "rightally-web:${APP_RELEASE}"
    docker image rm "${REGISTRY}/app:${commit}" "${REGISTRY}/web:${commit}" >/dev/null 2>&1 || true
}

[ -f .env ] || { echo "No .env here. Copy .env.production.example to .env and fill it in first." >&2; exit 1; }
grep -q '=CHANGE_ME' .env && { echo "The .env still has CHANGE_ME values. Fill them in first." >&2; exit 1; }

PREVIOUS="$(live_release)"

say "0. Making room first (keeps ${PREVIOUS:-the live release} and the one before it)"
space "before"
prune_releases "${PREVIOUS}" 1
prune_leftovers
space "after clearing old images"

say "1. Getting ${REF}"
[ "${DEPLOY_SKIP_FETCH:-}" = 1 ] || git fetch --tags --quiet origin
if [ "${REF}" = "main" ] && [ -n "${DEPLOY_COMMIT:-}" ]; then
    # Automatic deploy: exactly the commit GitHub built and tested, which must be on main.
    git merge-base --is-ancestor "${DEPLOY_COMMIT}" origin/main || { echo "${DEPLOY_COMMIT} is not on main. Nothing changed." >&2; exit 1; }
    git checkout --quiet main && git reset --quiet --hard "${DEPLOY_COMMIT}"
elif [ "${REF}" = "main" ]; then
    git checkout --quiet main && git reset --quiet --hard origin/main
else
    git checkout --quiet "${REF}"
fi
export APP_COMMIT="$(git rev-parse HEAD)"
export APP_RELEASE="$(git describe --tags --always 2>/dev/null || echo "${APP_COMMIT:0:12}")"
echo "Release ${APP_RELEASE} (${APP_COMMIT:0:12})"

if "${COMPOSE[@]}" ps --status running --services 2>/dev/null | grep -qx mysql; then
    say "2. Backing up before the change"
    scripts/ops/backup.sh
else
    say "2. First start: nothing to back up yet"
fi

if [ -n "${DEPLOY_COMMIT:-}" ] && say "3. Downloading the image GitHub built (the running release keeps serving meanwhile)" && pull_release "${APP_COMMIT}"; then
    echo "  Got ${APP_RELEASE} from GitHub; nothing was built here."
else
    [ -n "${DEPLOY_COMMIT:-}" ] && echo "  GitHub's image could not be downloaded; building here instead."
    say "3. Building (the running release keeps serving meanwhile)"
    "${COMPOSE[@]}" build --pull --build-arg APP_RELEASE="${APP_RELEASE}" --build-arg APP_COMMIT="${APP_COMMIT}" app web
fi

say "4. Database and Redis"
"${COMPOSE[@]}" up -d --wait mysql redis

say "5. Database updates (run once, before the new code serves anyone)"
"${COMPOSE[@]}" run --rm --no-deps app php artisan migrate --force

say "6. Starting the new release"
# QA 16 Dec (Lakshmi B020): no gap while switching. The new app starts next to the old one; only once it is healthy is
# the old one stopped. The web server then restarts in about a second. Any problem: the plain restart below.
OLD_APPS="$("${COMPOSE[@]}" ps -q app 2>/dev/null || true)"
if [ -n "${OLD_APPS}" ] && [ "$(printf '%s\n' "${OLD_APPS}" | wc -l)" = 1 ]; then
    if "${COMPOSE[@]}" up -d --no-deps --no-recreate --scale app=2 app >/dev/null 2>&1; then
        NEW_APP="$("${COMPOSE[@]}" ps -q app | grep -v "${OLD_APPS}" | head -n 1 || true)"
        healthy=0
        for _ in $(seq 1 40); do
            [ -n "${NEW_APP}" ] && [ "$(docker inspect -f '{{.State.Health.Status}}' "${NEW_APP}" 2>/dev/null)" = healthy ] && { healthy=1; break; }
            sleep 3
        done
        if [ "${healthy}" = 1 ]; then
            docker stop -t 30 "${OLD_APPS}" >/dev/null && docker rm "${OLD_APPS}" >/dev/null || true
            echo "  New app is serving; the old one has stopped."
        else
            echo "  The new app did not get ready alongside the old one; restarting the usual way."
            [ -n "${NEW_APP}" ] && docker rm -f "${NEW_APP}" >/dev/null 2>&1 || true
        fi
    fi
fi
"${COMPOSE[@]}" up -d --wait --remove-orphans --scale app=1 app web
"${COMPOSE[@]}" up -d --remove-orphans queue scheduler
"${COMPOSE[@]}" exec -T app php artisan queue:restart >/dev/null
# TP1: sample homes for websites without a live MLS board (photos download in the background; safe to re-run).
"${COMPOSE[@]}" exec -T app php artisan listings:sample-homes || echo "  Sample homes could not be refreshed; websites keep the ones they have."
# TP2: the website designs' demo photos (downloaded once; safe to re-run).
"${COMPOSE[@]}" exec -T app php artisan sites:demo-photos || echo "  Demo photos could not all be fetched; they show from Pexels until the next deploy."
# DM1: websites at name.<domain> and back offices at name-office.<domain> (only when CORE_OFFICE_SUFFIX is set; once).
"${COMPOSE[@]}" exec -T app php artisan sites:one-domain || echo "  Could not move brokerages to one domain; they keep their current addresses."
# TP4: the demo website used to preview designs at sign-up (created once).
"${COMPOSE[@]}" exec -T app php artisan sites:demo-site || echo "  The design demo website could not be set up; previews use a single page until the next deploy."
"${COMPOSE[@]}" exec -T app php artisan sites:refresh-starter || echo "  Could not refresh starter website content; websites keep their current wording."
# 19 Dec 2026: new pages on RightAlly's own website (feature pages) go live, and the home and For brokers pages get the
# "New in RightAlly" highlights once (existing pages and HQ's edits are left alone).
"${COMPOSE[@]}" exec -T app php artisan marketing:starter --highlights || echo "  Could not add the new website pages; the site keeps its current pages."
# LV1: the Texas and Florida public licence lists, for licence checks at sign-up (then daily at 05:20).
"${COMPOSE[@]}" exec -T app php artisan roster:licence-sync || echo "  Could not download every state licence list; those licences are marked for checking by hand until the next daily run."

say "7. Checking it answers"
ok=0
for _ in $(seq 1 20); do
    if curl -fsS -o /dev/null -H "Host: ${HQ}" "http://127.0.0.1:${PORT}/up"; then ok=1; break; fi
    sleep 3
done

if [ "${ok}" = 1 ]; then
    printf '%s\n' "${APP_RELEASE}" > .live-release
    say "8. Clearing old images (keeps ${APP_RELEASE} and ${PREVIOUS:-the one before it})"
    if [ -n "${PREVIOUS}" ] && [ "${PREVIOUS}" != "${APP_RELEASE}" ]; then
        prune_releases "${APP_RELEASE} ${PREVIOUS}" 0
    else
        prune_releases "${APP_RELEASE}" 1
    fi
    prune_leftovers
    space "after the deploy"
    say "Done: ${APP_RELEASE} is live."
    # AI-11: every bot is tested against its test set (including the red-team cases) after each release, in the
    # background, capped at $3 of AI use. Results: HQ › AI › Quality. CRM_AI_RELEASE_EVALS=false turns it off.
    if [ "${CRM_AI_RELEASE_EVALS:-true}" != "false" ]; then
        "${COMPOSE[@]}" exec -d -T app php artisan ai:eval --budget-cents=300 >/dev/null 2>&1 || echo "  Could not start the AI test run; it runs every Monday anyway."
    fi
    echo "Run '${COMPOSE[*]} exec app php artisan launch:check' to see the launch checklist."
else
    say "The new release did not answer. Putting ${PREVIOUS:-the previous release} back."
    "${COMPOSE[@]}" logs --tail=80 app web || true
    if [ -n "${PREVIOUS}" ]; then
        FAILED="${APP_RELEASE}"
        export APP_RELEASE="${PREVIOUS}"
        "${COMPOSE[@]}" up -d --no-build app web queue scheduler
        echo "Rolled back to ${PREVIOUS}. Database updates are not undone automatically: if the new release added any, check docs/ops/01-vps-whm-deploy.md (Rolling back)."
        # The release that failed is not kept; the live one and the one before it are.
        if [ "${FAILED}" != "${PREVIOUS}" ]; then
            docker image rm "rightally-app:${FAILED}" "rightally-web:${FAILED}" >/dev/null 2>&1 || true
        fi
        prune_releases "${PREVIOUS}" 1
        prune_leftovers
    fi
    space "after the rollback"
    exit 1
fi
