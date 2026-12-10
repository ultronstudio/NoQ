#!/usr/bin/env bash
# Runs ON THE SERVER. Installs a release archive with an atomic switch.
#
#   deploy.sh <deploy-path> <archive.tar.gz>
#   deploy.sh <deploy-path> --rollback
#
# Layout:  <deploy-path>/releases/<timestamp>/    unpacked releases
#          <deploy-path>/shared/{.env,storage,backups}
#          <deploy-path>/current -> releases/...   web document root: current/public
#
# It never seeds or resets data. Environment: SKIP_BACKUP=1, KEEP_RELEASES (5), PHP (php).
set -euo pipefail

BASE="${1:?usage: deploy.sh <deploy-path> <archive|--rollback>}"
SOURCE="${2:?usage: deploy.sh <deploy-path> <archive|--rollback>}"
PHP="${PHP:-php}"
RELEASES="$BASE/releases"
SHARED="$BASE/shared"
CURRENT="$BASE/current"

mkdir -p "$RELEASES" "$SHARED/backups"
chmod 700 "$SHARED/backups"

exec 9> "$BASE/.deploy.lock"
flock -n 9 || { echo "Another deployment is running." >&2; exit 1; }

switch_to() {
    ln -sfn "$1" "$BASE/current.new"
    mv -Tf "$BASE/current.new" "$CURRENT"
}

# Empty on the first deployment: "readlink -f" alone would echo the missing path back.
PREVIOUS=""
[ -L "$CURRENT" ] && PREVIOUS="$(readlink -f "$CURRENT")"

if [ "$SOURCE" = "--rollback" ]; then
    TARGET="$(ls -1d "$RELEASES"/*/ | sed 's:/$::' | sort | grep -B1 -x "$PREVIOUS" | head -n1)"
    [ -n "$TARGET" ] && [ "$TARGET" != "$PREVIOUS" ] || { echo "No earlier release." >&2; exit 1; }
    switch_to "$TARGET"
    cd "$TARGET" && $PHP artisan config:cache && $PHP artisan up
    echo "Rolled back to $TARGET (the database schema is not reverted)."
    exit 0
fi

[ -f "$SHARED/.env" ] || { echo "Create $SHARED/.env first." >&2; exit 1; }

RELEASE="$RELEASES/$(date -u +%Y%m%d%H%M%S)"
mkdir "$RELEASE"
tar -xzf "$SOURCE" -C "$RELEASE"

# First deployment seeds the shared storage skeleton; later ones keep it.
[ -d "$SHARED/storage" ] || cp -r "$RELEASE/storage" "$SHARED/storage"
rm -rf "$RELEASE/storage"
ln -s "$SHARED/storage" "$RELEASE/storage"
ln -s "$SHARED/.env" "$RELEASE/.env"

cd "$RELEASE"

MIGRATING=0
fail() {
    echo "Deployment failed." >&2
    if [ -n "$PREVIOUS" ]; then
        switch_to "$PREVIOUS"
        cd "$PREVIOUS" && $PHP artisan up || true
    fi
    [ "$MIGRATING" = 1 ] && echo "Migrations may have run partially; check them against the backup in $SHARED/backups." >&2
    # A broken release must not become a later rollback target.
    cd "$BASE" && rm -rf "$RELEASE"
    exit 1
}
trap fail ERR

if [ -n "$PREVIOUS" ]; then
    (cd "$PREVIOUS" && $PHP artisan down --retry=30)
    if [ "${SKIP_BACKUP:-0}" != 1 ]; then
        $PHP scripts/backup-database.php "$SHARED/backups"
    fi
fi

MIGRATING=1
$PHP artisan migrate --force --no-interaction
MIGRATING=0
$PHP artisan config:cache
$PHP artisan route:cache
$PHP artisan view:cache

switch_to "$RELEASE"
$PHP artisan up
$PHP artisan queue:restart

# Verify that the site answers and serves this very build.
APP_URL="$($PHP -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo rtrim(config("app.url"), "/");')"
EXPECTED="$($PHP -r 'echo json_decode(file_get_contents("build.json"), true)["commit"];')"
curl -fsS --retry 5 --retry-delay 3 --retry-all-errors "$APP_URL/up" > /dev/null
curl -fsS "$APP_URL/version.json" | grep -q "$EXPECTED"

trap - ERR
ls -1d "$RELEASES"/*/ | sort -r | tail -n +$(( ${KEEP_RELEASES:-5} + 1 )) | xargs -r rm -rf
echo "Deployed $EXPECTED to $APP_URL"
