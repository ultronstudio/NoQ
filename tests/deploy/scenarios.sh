#!/usr/bin/env bash
# Failure scenarios of scripts/deploy.sh with a stand-in "php" and "curl", so
# every step can be made to fail on demand. Needs Linux (flock, GNU mv, pgrep).
#
#   bash tests/deploy/scenarios.sh
#
# The real stack is exercised by tests/deploy/media01.sh.
set -uo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
DEPLOY="$ROOT/scripts/deploy.sh"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

mkdir "$WORK/bin"

# ------------------------------------------------------------------- stubs ---

cat > "$WORK/bin/php" << 'STUB'
#!/usr/bin/env bash
if [ "$1" = "-r" ]; then
    case "$2" in
        *app.url*) printf 'https://noq.test' ;;
        *build.json*) sed -E 's/.*"commit":"([^"]*)".*/\1/' build.json | tr -d '\n' ;;
    esac
    exit 0
fi

step="$*"
step="${step#artisan }"
echo "$step @$(basename "$PWD")" >> "$CALLS"

case "$step" in
    scripts/backup-database.php*) echo dump > "${step#* }/db-$(date +%s%N).sql" ;;
    "migrate --force"*)
        pgrep -u "$(id -u)" -f 'artisan noq:' > /dev/null && echo "OVERLAP" >> "$CALLS"
        [ -n "${SLOW_MIGRATE:-}" ] && sleep "$SLOW_MIGRATE"
        ;;
esac

[ -n "${FAIL_ON:-}" ] && [[ "$step" == $FAIL_ON* ]] && exit 1
exit 0
STUB

cat > "$WORK/bin/curl" << 'STUB'
#!/usr/bin/env bash
url="${@: -1}"
[ "${HEALTH:-ok}" = fail ] && exit 22
case "$url" in
    */version.json)
        file="$(readlink -f "$BASE_UNDER_TEST/current")/build.json"
        # BROKEN names a build whose pages do not work.
        grep -q "\"${BROKEN:-none}\"" "$file" && exit 22
        cat "$file"
        ;;
esac
exit 0
STUB

chmod +x "$WORK/bin/php" "$WORK/bin/curl"
export PATH="$WORK/bin:$PATH" PHP="$WORK/bin/php" HEALTH_ATTEMPTS=4 HEALTH_DELAY=0

# ----------------------------------------------------------------- helpers ---

failures=0
scenario=""

check() {
    if eval "$2"; then
        echo "PASS  $scenario: $1"
    else
        echo "FAIL  $scenario: $1"
        sed 's/^/      | /' "$OUTPUT" | tail -15
        failures=$((failures + 1))
    fi
}

# A release archive; its root is 0700 like the real build directory from mktemp.
archive() {
    local commit="$1" dir
    dir="$(mktemp -d "$WORK/build.XXXX")"
    mkdir -p "$dir"/{app,vendor,scripts,public/build/assets,bootstrap/cache,storage/logs,storage/framework}
    echo '<?php // artisan' > "$dir/artisan"
    echo '<?php // front controller' > "$dir/public/index.php"
    echo 'body{}' > "$dir/public/build/assets/app.css"
    echo '<?php // secret' > "$dir/app/Secret.php"
    echo '<?php' > "$dir/vendor/autoload.php"
    echo '<?php' > "$dir/scripts/backup-database.php"
    echo "{\"commit\":\"$commit\"}" > "$dir/build.json"
    tar -czf "$WORK/$commit.tar.gz" -C "$dir" .
    echo "$WORK/$commit.tar.gz"
}

new_server() {
    scenario="$1"
    BASE="$WORK/server-$RANDOM$RANDOM"
    mkdir -p "$BASE/shared"
    chmod 700 "$BASE/shared"
    printf 'APP_URL=https://noq.test\nNOQ_TRUSTED_PROXIES=127.0.0.1\n' > "$BASE/shared/.env"
    export BASE_UNDER_TEST="$BASE" CALLS="$BASE/calls.log" OUTPUT="$BASE/output.log"
    : > "$CALLS"
}

deploy() {
    sleep 1 # release names have a resolution of one second
    : > "$CALLS"
    bash "$DEPLOY" "$BASE" "$@" > "$OUTPUT" 2>&1
    status=$?
}

serving() { grep -o '"commit":"[^"]*"' "$BASE/current/build.json" 2> /dev/null | cut -d'"' -f4; }
releases() { find "$BASE/releases" -mindepth 1 -maxdepth 1 -type d | wc -l; }
mode() { stat -c %a "$1"; }
called() { grep -q "^$1" "$CALLS"; }

# --------------------------------------------------------------- scenarios ---

new_server "first deployment"
deploy "$(archive c1)"
check "succeeds and serves the build" '[ $status = 0 ] && [ "$(serving)" = c1 ]'
release="$(readlink -f "$BASE/current")"
check "web server can traverse but not list the release" '[ "$(mode "$release")" = 711 ] && [ "$(mode "$BASE/releases")" = 711 ]'
check "public/ is readable" '[ "$(mode "$release/public")" = 755 ] && [ "$(mode "$release/public/build/assets/app.css")" = 644 ] && [ "$(mode "$release/public/index.php")" = 644 ]'
check "application files are private" '[ "$(mode "$release/app")" = 700 ] && [ "$(mode "$release/app/Secret.php")" = 600 ] && [ "$(mode "$release/vendor/autoload.php")" = 600 ] && [ "$(mode "$release/build.json")" = 600 ]'
check "nothing is group or world writable" '[ -z "$(find "$release" ! -type l -perm /022)" ]'
check "shared data is linked and private" '[ -L "$release/storage" ] && [ -L "$release/.env" ] && [ "$(mode "$BASE/shared")" = 700 ] && [ "$(mode "$BASE/shared/backups")" = 700 ]'
check "no maintenance mode without a previous release" '! called down'

new_server "first deployment, health check fails"
HEALTH=fail deploy "$(archive c1)"
check "fails and leaves no dangling link or release" '[ $status != 0 ] && [ ! -L "$BASE/current" ] && [ "$(releases)" = 0 ]'

new_server "first deployment, migration fails"
FAIL_ON=migrate\ --force deploy "$(archive c1)"
check "fails without a link or release" '[ $status != 0 ] && [ ! -e "$BASE/current" ] && [ "$(releases)" = 0 ]'
check "says the database may be migrated" 'grep -q "may be partly or fully migrated" "$OUTPUT"'

new_server "repeated deployment"
deploy "$(archive c1)"
echo keep > "$BASE/shared/storage/logs/laravel.log"
deploy "$(archive c2)"
check "goes down, backs up, migrates, comes up" '[ $status = 0 ] && [ "$(serving)" = c2 ] && called down && called scripts/backup-database.php && called "migrate --force" && called up'
check "the order protects the data" '[ "$(grep -nE "^(down|scripts/backup|migrate --force|up)" "$CALLS" | cut -d: -f2 | awk "{print \$1}" | tr "\n" " ")" = "down scripts/backup-database.php migrate up " ]'

FAIL_ON=migrate\ --force deploy "$(archive c3)"
check "a failed migration keeps the previous release" '[ $status != 0 ] && [ "$(serving)" = c2 ] && called up && [ "$(releases)" = 2 ]'

HEALTH=ok BROKEN=c4 deploy "$(archive c4)"
check "a failed health check switches back" '[ $status != 0 ] && [ "$(serving)" = c2 ] && called up && [ "$(releases)" = 2 ]'

FAIL_ON=scripts/backup deploy "$(archive c5)"
check "without a backup nothing is migrated" '[ $status != 0 ] && ! called "migrate --force" && [ "$(serving)" = c2 ] && called up'

FAIL_ON=down deploy "$(archive c6)"
check "failing to go down changes nothing" '[ $status != 0 ] && ! called "migrate --force" && [ "$(serving)" = c2 ]'
check "shared storage is never lost" '[ "$(cat "$BASE/shared/storage/logs/laravel.log")" = keep ]'

new_server "broken archive"
deploy "$(archive c1)"
echo "not a tarball" > "$WORK/bad.tar.gz"
deploy "$WORK/bad.tar.gz"
check "is refused before any downtime" '[ $status != 0 ] && ! called down && [ "$(serving)" = c1 ] && [ "$(releases)" = 1 ]'
mkdir -p "$WORK/partial/public" && echo x > "$WORK/partial/public/index.php" && tar -czf "$WORK/partial.tar.gz" -C "$WORK/partial" .
deploy "$WORK/partial.tar.gz"
check "an incomplete release is refused" '[ $status != 0 ] && grep -q "not a complete" "$OUTPUT" && [ "$(releases)" = 1 ]'

new_server "dangling current"
deploy "$(archive c1)"
deploy "$(archive c2)"
ln -sfn "$BASE/releases/gone" "$BASE/current"
BROKEN=c3 deploy "$(archive c3)"
check "a failure falls back to the last good release" '[ $status != 0 ] && [ "$(serving)" = c2 ]'
ln -sfn "$BASE/releases/gone" "$BASE/current"
deploy "$(archive c4)"
check "a deployment repairs it" '[ $status = 0 ] && [ "$(serving)" = c4 ]'

new_server "current is a directory"
mkdir "$BASE/current"
deploy "$(archive c1)"
check "an empty placeholder is replaced" '[ $status = 0 ] && [ -L "$BASE/current" ]'
rm "$BASE/current" && mkdir "$BASE/current" && echo precious > "$BASE/current/file"
deploy "$(archive c2)"
check "a directory with content is not touched" '[ $status != 0 ] && [ "$(cat "$BASE/current/file")" = precious ]'

new_server "rollback"
deploy "$(archive c1)"
deploy --rollback
check "needs an earlier release" '[ $status != 0 ] && [ "$(serving)" = c1 ]'
deploy "$(archive c2)"
deploy "$(archive c3)"
deploy --rollback
check "returns one release back" '[ $status = 0 ] && [ "$(serving)" = c2 ] && called up'
deploy --rollback
check "and one more" '[ $status = 0 ] && [ "$(serving)" = c1 ]'
deploy "$(archive c4)"
BROKEN=c3 deploy --rollback
check "an unhealthy target is undone" '[ $status != 0 ] && [ "$(serving)" = c4 ]'
ln -sfn "$BASE/releases/gone" "$BASE/current"
deploy --rollback
check "repairs a dangling link with the newest good release" '[ $status = 0 ] && [ "$(serving)" = c4 ]'

new_server "concurrent deployment"
deploy "$(archive c1)"
exec 8> "$BASE/.deploy.lock"
flock -n 8
deploy "$(archive c2)"
exec 8>&-
check "is refused while another holds the lock" '[ $status != 0 ] && grep -q "another deployment" "$OUTPUT" && [ "$(serving)" = c1 ]'

new_server "scheduled command running"
deploy "$(archive c1)"
bash -c 'exec -a "php artisan noq:demo-reset" sleep 4' &
job=$!
deploy "$(archive c2)"
check "is waited for before migrating" '[ $status = 0 ] && ! grep -q OVERLAP "$CALLS"'
wait $job 2> /dev/null
bash -c 'exec -a "php artisan schedule:run" sleep 15' &
job=$!
JOB_WAIT=2 deploy "$(archive c3)"
check "one that does not finish stops the deployment" '[ $status != 0 ] && ! called "migrate --force" && [ "$(serving)" = c2 ] && called up'
kill $job 2> /dev/null
wait $job 2> /dev/null

new_server "connection lost mid-migration"
deploy "$(archive c1)"
sleep 1
: > "$CALLS"
SLOW_MIGRATE=3 bash "$DEPLOY" "$BASE" "$(archive c2)" > "$OUTPUT" 2>&1 &
pid=$!
for _ in $(seq 1 100); do grep -q "^migrate --force" "$CALLS" && break; sleep 0.1; done
kill -HUP $pid
wait $pid
status=$?
check "restores the previous release and leaves maintenance" '[ $status != 0 ] && [ "$(serving)" = c1 ] && called up && [ "$(releases)" = 1 ]'

new_server "old releases"
for commit in c1 c2 c3 c4; do KEEP_RELEASES=2 deploy "$(archive $commit)"; done
check "are pruned, keeping the newest" '[ "$(releases)" = 2 ] && [ "$(serving)" = c4 ] && [ -d "$BASE/shared/storage" ]'

new_server "missing proxy setting"
printf 'APP_URL=https://noq.test\n' > "$BASE/shared/.env"
deploy "$(archive c1)"
check "is warned about" '[ $status = 0 ] && grep -q "NOQ_TRUSTED_PROXIES is empty" "$OUTPUT"'

echo
[ "$failures" = 0 ] && echo "ALL PASSED" || echo "$failures FAILED"
exit $((failures > 0))
