#!/usr/bin/env bash
# Runs ON THE SERVER, as the environment's own user. Installs a release archive
# with an atomic switch, and puts the previous release back when anything fails.
#
#   deploy.sh <deploy-path> <archive.tar.gz>
#   deploy.sh <deploy-path> --rollback
#
# Layout:  <deploy-path>/releases/<timestamp>/    unpacked releases
#          <deploy-path>/shared/{.env,storage,backups}
#          <deploy-path>/current -> releases/...   web document root: current/public
#
# Permissions: the web server may traverse to current/public and read it, and
# nothing else. PHP-FPM and cron run as the owner of the files.
#
# It never seeds, resets or restores data. Environment:
#   PHP (php)           PHP binary
#   KEEP_RELEASES (5)   releases kept on disk
#   SKIP_BACKUP=1       do not dump the database before migrating
#   HEALTH_URL          base URL to verify (default: APP_URL)
#   HEALTH_ATTEMPTS (50), HEALTH_DELAY (3)   how long the new build may take to appear
#   RESTORE_ATTEMPTS (50)   how long to wait for the previous release after a failure;
#                           keep it above PHP's realpath_cache_ttl (120 s)
#   SETTLE_SECONDS (125)    wait after a stale answer, also above realpath_cache_ttl
#   JOB_WAIT (300)      seconds to wait for running scheduled commands
set -Eeuo pipefail
umask 077

BASE="${1:?usage: deploy.sh <deploy-path> <archive|--rollback>}"
SOURCE="${2:?usage: deploy.sh <deploy-path> <archive|--rollback>}"
PHP="${PHP:-php}"

die() { echo "deploy: $1" >&2; exit 1; }

[ -d "$BASE" ] || die "$BASE does not exist."
BASE="$(cd "$BASE" && pwd -P)"
RELEASES="$BASE/releases"
SHARED="$BASE/shared"
CURRENT="$BASE/current"

if [ "$SOURCE" != "--rollback" ]; then
    [ -f "$SOURCE" ] || die "archive $SOURCE does not exist."
    SOURCE="$(readlink -f "$SOURCE")"
    [ -f "$SHARED/.env" ] || die "create $SHARED/.env first."
fi

# Modes of existing directories are the administrator's; only new ones are set.
# 0711: the web server can pass through releases/ but not list it.
[ -d "$RELEASES" ] || { mkdir "$RELEASES"; chmod 711 "$RELEASES"; }
[ -d "$SHARED" ] || { mkdir "$SHARED"; chmod 700 "$SHARED"; }
[ -d "$SHARED/backups" ] || { mkdir "$SHARED/backups"; chmod 700 "$SHARED/backups"; }

exec 9> "$BASE/.deploy.lock"
flock -n 9 || die "another deployment is running."

# A placeholder directory would silently swallow the new symlink.
if [ -e "$CURRENT" ] && [ ! -L "$CURRENT" ]; then
    rmdir "$CURRENT" 2> /dev/null || die "$CURRENT is not a symlink; refusing to replace it."
fi

complete() {
    [ -f "$1/artisan" ] && [ -f "$1/public/index.php" ] && [ -f "$1/vendor/autoload.php" ] && [ -f "$1/build.json" ]
}

# Releases that once passed the health check, oldest first.
deployed_releases() {
    local dir
    for dir in "$RELEASES"/*; do
        if [ -f "$dir/.deployed" ] && complete "$dir"; then
            echo "$dir"
        fi
    done | sort
}

switch_to() {
    ln -sfn "$1" "$BASE/current.new"
    mv -Tf "$BASE/current.new" "$CURRENT"
}

app_url() {
    (cd "$1" && $PHP -r 'require "vendor/autoload.php"; $a = require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo rtrim(config("app.url"), "/");')
}

serves() {
    curl -fsS --max-time 10 "$1/up" > /dev/null 2>&1 && curl -fsS --max-time 10 "$1/version.json" 2> /dev/null | grep -qF "\"$2\""
}

# The site answers and serves exactly this build, repeatedly.
#
# When the web server hands PHP the path through the "current" symlink, OPcache
# keeps serving the release it saw first for as long as that file is unchanged,
# and every PHP-FPM worker caches the symlink's target for up to two minutes.
# So once a stale answer is seen: touch the front controller of the release being
# left (the second argument) to make OPcache look again, and do not trust good
# answers until every worker's cache has expired. With Nginx's $realpath_root no
# stale answer ever appears and the switch is immediate.
health_check() {
    local release="$1" stale="${2:-}" attempts="${3:-${HEALTH_ATTEMPTS:-50}}"
    local url expected attempt good=0 seen_stale=0 started=$SECONDS
    local needed=$((attempts < 3 ? attempts : 3))
    url="${HEALTH_URL:-$(app_url "$release")}"
    expected="$(cd "$release" && $PHP -r 'echo json_decode(file_get_contents("build.json"), true)["commit"];')"

    for ((attempt = 1; attempt <= attempts; attempt++)); do
        if [ "$seen_stale" = 1 ] && [ -n "$stale" ] && [ "$stale" != "$release" ] && [ -f "$stale/public/index.php" ]; then
            touch "$stale/public/index.php"
        fi

        if serves "$url" "$expected"; then
            good=$((good + 1))
        else
            good=0
            seen_stale=1
        fi

        if [ "$good" -ge "$needed" ] && { [ "$seen_stale" = 0 ] || [ $((SECONDS - started)) -ge "${SETTLE_SECONDS:-125}" ]; }; then
            return 0
        fi
        sleep "${HEALTH_DELAY:-3}"
    done

    echo "deploy: health check failed: $url does not reliably serve commit $expected." >&2
    return 1
}

# Commands started by cron before maintenance mode must finish before the schema
# changes under them. Ones started later are skipped by Laravel itself.
wait_for_scheduled_commands() {
    local second
    command -v pgrep > /dev/null || return 0

    for ((second = 0; second < ${JOB_WAIT:-300}; second++)); do
        pgrep -u "$(id -u)" -f 'artisan (schedule:run|schedule:finish|noq:)' > /dev/null || return 0
        sleep 1
    done

    echo "deploy: a scheduled command is still running; not migrating underneath it." >&2
    return 1
}

CURRENT_TARGET=""
if [ -L "$CURRENT" ]; then
    CURRENT_TARGET="$(readlink -f "$CURRENT" || true)"
fi

# What to return to. A dangling or half-written "current" falls back to the last good release.
PREVIOUS=""
if [ -n "$CURRENT_TARGET" ] && complete "$CURRENT_TARGET"; then
    PREVIOUS="$CURRENT_TARGET"
else
    [ -L "$CURRENT" ] && echo "deploy: warning: current does not point to a complete release." >&2
    PREVIOUS="$(deployed_releases | tail -n 1)"
fi

# ------------------------------------------------------------------ rollback ---

if [ "$SOURCE" = "--rollback" ]; then
    TARGET=""
    while IFS= read -r dir; do
        # With a working current release: the newest one older than it.
        if [ -z "$CURRENT_TARGET" ] || ! complete "$CURRENT_TARGET" || [[ "$dir" < "$CURRENT_TARGET" ]]; then
            TARGET="$dir"
        fi
    done < <(deployed_releases)

    [ -n "$TARGET" ] || die "no earlier release to return to."

    switch_to "$TARGET"
    if ! (cd "$TARGET" && $PHP artisan config:cache && $PHP artisan up) || ! health_check "$TARGET" "$CURRENT_TARGET"; then
        if [ -n "$CURRENT_TARGET" ] && complete "$CURRENT_TARGET"; then
            switch_to "$CURRENT_TARGET"
            health_check "$CURRENT_TARGET" "$TARGET" "${RESTORE_ATTEMPTS:-50}" || true
            die "rollback to $TARGET failed; current is $CURRENT_TARGET again."
        fi
        die "rolled back to $TARGET, but it is not healthy."
    fi

    echo "Rolled back to $TARGET (the database schema is not reverted)."
    exit 0
fi

# ---------------------------------------------------------------- deployment ---

RELEASE=""
SWITCHED=0
DOWN=0
MIGRATING=0
MIGRATED=0
DONE=0

on_exit() {
    local status=$?
    [ "$DONE" = 1 ] && return 0
    trap - EXIT
    trap '' HUP INT TERM
    set +e

    echo "deploy: deployment failed." >&2

    if [ "$SWITCHED" = 1 ]; then
        if [ -n "$PREVIOUS" ]; then
            switch_to "$PREVIOUS"
            echo "deploy: current is $PREVIOUS again." >&2
        else
            # Nothing to return to: no link is better than a link to a broken release.
            rm -f "$CURRENT"
        fi
    fi

    if [ "$DOWN" = 1 ] && [ -n "$PREVIOUS" ]; then
        (cd "$PREVIOUS" && $PHP artisan up) || echo "deploy: still in maintenance mode, run 'php artisan up' in $PREVIOUS." >&2
    fi

    # Only remove the failed release once the previous one is really being served again.
    if [ "$SWITCHED" = 1 ] && [ -n "$PREVIOUS" ]; then
        health_check "$PREVIOUS" "$RELEASE" "${RESTORE_ATTEMPTS:-50}" || echo "deploy: the previous release is not answering yet; check the site." >&2
    fi

    if [ "$MIGRATING" = 1 ] || [ "$MIGRATED" = 1 ]; then
        echo "deploy: the database may be partly or fully migrated. It is NOT restored automatically;" >&2
        echo "deploy: compare 'php artisan migrate:status' with the newest dump in $SHARED/backups." >&2
    fi

    # A failed release must not become a later rollback target.
    cd "$BASE" && [ -n "$RELEASE" ] && rm -rf -- "$RELEASE"

    exit "$((status == 0 ? 1 : status))"
}
trap on_exit EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM
# A dropped SSH connection must not kill the clean-up half way through its messages.
trap '' PIPE

candidate="$RELEASES/$(date -u +%Y%m%d%H%M%S)"
mkdir "$candidate"
RELEASE="$candidate"
tar -xzf "$SOURCE" -C "$RELEASE" --no-same-owner --no-same-permissions
complete "$RELEASE" || die "the archive is not a complete NoQ release."
[ -z "$(find "$RELEASE/public" -type l -print -quit)" ] || die "the archive has a symlink in public/."

# First deployment seeds the shared storage skeleton; later ones keep it.
[ -d "$SHARED/storage" ] || cp -r "$RELEASE/storage" "$SHARED/storage"
rm -rf -- "$RELEASE/storage"

# Everything private to the owner, then public/ opened to the web server.
# (The archive carries the modes of the build machine, which are not to be trusted.)
chmod -R u=rwX,go= "$RELEASE"
chmod 711 "$RELEASE"
find "$RELEASE/public" -type d -exec chmod 755 {} +
find "$RELEASE/public" -type f -exec chmod 644 {} +

ln -s "$SHARED/storage" "$RELEASE/storage"
ln -s "$SHARED/.env" "$RELEASE/.env"

cd "$RELEASE"

# Boots with this server's PHP and .env before anything is taken down.
$PHP artisan --version > /dev/null

if grep -qE '^APP_URL=https://' "$SHARED/.env" && ! grep -qE '^NOQ_TRUSTED_PROXIES=.+' "$SHARED/.env"; then
    echo "deploy: warning: NOQ_TRUSTED_PROXIES is empty. Behind a reverse proxy every visitor then has the proxy's address." >&2
fi

if [ -n "$PREVIOUS" ]; then
    DOWN=1
    (cd "$PREVIOUS" && $PHP artisan down --retry=30)
fi

wait_for_scheduled_commands

# Anything that was ever migrated is dumped first, even without a previous release.
if [ "${SKIP_BACKUP:-0}" != 1 ] && $PHP artisan migrate:status > /dev/null 2>&1; then
    $PHP scripts/backup-database.php "$SHARED/backups"
fi

MIGRATING=1
$PHP artisan migrate --force --no-interaction
MIGRATING=0
MIGRATED=1
$PHP artisan config:cache
$PHP artisan route:cache
$PHP artisan view:cache

switch_to "$RELEASE"
SWITCHED=1
$PHP artisan up
$PHP artisan queue:restart

health_check "$RELEASE" "$PREVIOUS"

touch "$RELEASE/.deployed"
DONE=1

# Keep the newest releases; never the one now serving.
find "$RELEASES" -mindepth 1 -maxdepth 1 -type d | sort -r | tail -n +"$((${KEEP_RELEASES:-5} + 1))" | while IFS= read -r old; do
    [ "$old" = "$RELEASE" ] || rm -rf -- "$old"
done

echo "Deployed $(basename "$RELEASE") to $BASE."
