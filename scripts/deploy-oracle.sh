#!/usr/bin/env bash
# WhatsGateway Oracle deploy (runs ON the Oracle server, invoked by the
# GitHub Actions "Deploy to Oracle" workflow over SSH).
#
# Usage: deploy-oracle.sh <target-sha>
# Deploys exactly that commit of private-deploy: fast-forward only, docker
# compose build/up, DB migrations in the app container, health check, and
# rollback to the previous commit on build/migration/health failure.
# Migrations are idempotent, so this is a no-op when a commit has none.
set -u

TARGET_SHA="${1:-}"
APP_DIR="${WG_APP_DIR:-$HOME/whatsgateway-oracle}"
STATE_DIR="${WG_STATE_DIR:-$HOME/whatsgateway-autodeploy}"
BRANCH="private-deploy"
HEALTH_URL="${WG_HEALTH_URL:-http://127.0.0.1:3600/}"
APP_CONTAINER="${WG_APP_CONTAINER:-whatsgateway-oracle-app}"
COMPOSE_FILE="${WG_COMPOSE_FILE:-docker-compose.oracle.yml}"

if [ -z "$TARGET_SHA" ]; then
    echo "ERROR usage: deploy-oracle.sh <target-sha>" >&2
    exit 2
fi

mkdir -p "$STATE_DIR"
LOG_FILE="$STATE_DIR/deploy.log"
STATE_FILE="$STATE_DIR/state"

log() {
    printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S %Z')" "$*" >> "$LOG_FILE"
    printf '%s\n' "$*"
}

# One deploy at a time; shares the lock with the legacy polling script so
# the two can never deploy over each other during the transition.
exec 9>"$STATE_DIR/deploy.lock"
if ! flock -w 600 9; then
    log "ERROR could not acquire deploy lock"
    exit 1
fi

cd "$APP_DIR" || { log "ERROR app dir missing: $APP_DIR"; exit 1; }

current_branch="$(git rev-parse --abbrev-ref HEAD 2>/dev/null || echo unknown)"
if [ "$current_branch" != "$BRANCH" ]; then
    log "ERROR refusing: checkout is on '$current_branch', expected '$BRANCH'"
    exit 1
fi

# Never overwrite local tracked changes on the server.
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    log "ERROR refusing: tracked files modified on server"
    exit 1
fi

if ! git fetch --quiet origin "$BRANCH" >>"$LOG_FILE" 2>&1; then
    log "ERROR git fetch failed"
    exit 1
fi

local_sha="$(git rev-parse HEAD)"
target_sha="$(git rev-parse "$TARGET_SHA^{commit}" 2>/dev/null || echo invalid)"
if [ "$target_sha" = "invalid" ]; then
    log "ERROR target commit $TARGET_SHA not found after fetch"
    exit 1
fi

if [ "$local_sha" = "$target_sha" ]; then
    log "OK already at $target_sha, nothing to deploy"
    exit 0
fi

# Do not retry a commit whose deploy already failed and was rolled back.
failed_sha="$(cat "$STATE_FILE" 2>/dev/null || true)"
if [ "$failed_sha" = "$target_sha" ]; then
    log "SKIP $target_sha already failed once; waiting for a newer commit"
    exit 0
fi

# Only fast-forward deploys; divergence needs a human.
if ! git merge-base --is-ancestor "$local_sha" "$target_sha"; then
    log "ERROR refusing: $target_sha is not a fast-forward from $local_sha"
    exit 1
fi

log "DEPLOY $local_sha -> $target_sha (GitHub Actions)"

health_ok() {
    local i code
    for i in $(seq 1 30); do
        code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "$HEALTH_URL" || echo 000)"
        case "$code" in
            200|301|302|303|307|308) return 0 ;;
        esac
        sleep 3
    done
    return 1
}

deploy_current_checkout() {
    docker compose -f "$COMPOSE_FILE" up -d --build app >>"$LOG_FILE" 2>&1
}

# Run pending DB migrations inside the freshly built app container.
# scripts/migrate.php is idempotent (schema_migrations + advisory lock) and
# waits for DB readiness itself, so this is a no-op when a commit carries
# no new migration. Runs on every deploy, before the final health check.
run_migrations() {
    local i state=false
    for i in $(seq 1 30); do
        state="$(docker inspect -f '{{.State.Running}}' "$APP_CONTAINER" 2>/dev/null || echo false)"
        [ "$state" = "true" ] && break
        sleep 2
    done
    if [ "$state" != "true" ]; then
        log "ERROR migration skipped: container $APP_CONTAINER not running"
        return 1
    fi
    log "MIGRATE running php scripts/migrate.php in $APP_CONTAINER"
    if timeout 300 docker exec "$APP_CONTAINER" php scripts/migrate.php >>"$LOG_FILE" 2>&1; then
        log "MIGRATE ok (schema up to date)"
        return 0
    fi
    log "ERROR migration failed for $target_sha; treating as deploy failure"
    return 1
}

if ! git merge --ff-only --quiet "$target_sha" >>"$LOG_FILE" 2>&1; then
    log "ERROR fast-forward to $target_sha failed"
    exit 1
fi

if deploy_current_checkout && run_migrations && health_ok; then
    rm -f "$STATE_FILE"
    log "OK deployed $target_sha, migrations applied, health check passed"
    exit 0
fi

log "ERROR deploy of $target_sha failed build/migration/health; rolling back code to $local_sha (DB migrations are not auto-reversed; check MIGRATE log lines above)"
printf '%s\n' "$target_sha" > "$STATE_FILE"
git reset --hard --quiet "$local_sha" >>"$LOG_FILE" 2>&1
if deploy_current_checkout && health_ok; then
    log "OK rolled back to $local_sha, health check passed"
else
    log "CRITICAL rollback to $local_sha also failed health check; manual attention needed"
fi
exit 1
