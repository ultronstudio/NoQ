#!/usr/bin/env bash
# Checks that a release archive is complete, contains nothing private and boots
# with production dependencies only.
set -euo pipefail

ARCHIVE="${1:?usage: verify-release.sh <archive.tar.gz>}"
DIR="$(mktemp -d)"
trap 'rm -rf "$DIR"' EXIT
tar -xzf "$ARCHIVE" -C "$DIR"
cd "$DIR"

fail() { echo "verify-release: $1" >&2; exit 1; }

for required in artisan public/index.php public/.htaccess public/build/manifest.json vendor/autoload.php build.json config/noq.php scripts/deploy.sh; do
    [ -e "$required" ] || fail "missing $required"
done

for forbidden in .env .git tests node_modules public/hot vendor/phpunit; do
    [ ! -e "$forbidden" ] || fail "must not contain $forbidden"
done

[ -z "$(find . -name '*.sqlite' -o -name '*.log' -not -path './vendor/*')" ] || fail "contains a database or log file"

# Boot with a throwaway key: catches references to development-only packages.
export APP_KEY="base64:$(head -c 32 /dev/urandom | base64)" APP_ENV=production NOQ_INSTANCE=staging \
    DB_CONNECTION=sqlite DB_DATABASE="$DIR/verify.sqlite" CACHE_STORE=array SESSION_DRIVER=array BROADCAST_CONNECTION=log
touch verify.sqlite
php artisan migrate --force --no-interaction > /dev/null
php artisan config:cache > /dev/null
php artisan route:cache > /dev/null
php artisan view:cache > /dev/null
php artisan noq:sample-data > /dev/null

echo "verify-release: OK"
