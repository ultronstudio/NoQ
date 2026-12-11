#!/usr/bin/env bash
# Builds a self-contained release archive (PHP dependencies and compiled assets
# included), so the server needs neither Composer nor Node.js.
#
#   scripts/build-release.sh            -> dist/noq-<version>.tar.gz
#
# Environment: COMPOSER_BIN (default "composer"), RELEASE_VERSION, RELEASE_COMMIT.
# The working copy is not modified; everything happens in a temporary directory.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"
cd "$ROOT"

COMMIT="${RELEASE_COMMIT:-$(git rev-parse HEAD)}"
VERSION="${RELEASE_VERSION:-$(git describe --tags --always --dirty)}"
BUILD="$(mktemp -d)"
trap 'rm -rf "$BUILD"' EXIT

# Tracked and new files only: ignored ones (.env, databases, logs) never get in.
git ls-files -co --exclude-standard \
    | grep -Ev '^(tests/|\.github/|docs/|\.env)' \
    | while IFS= read -r file; do
        [ -f "$file" ] || continue
        mkdir -p "$BUILD/$(dirname "$file")"
        cp "$file" "$BUILD/$file"
    done

cd "$BUILD"
mkdir -p storage/app/private storage/app/public storage/framework/{cache/data,sessions,views} storage/logs bootstrap/cache

$COMPOSER_BIN install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress

# No .env here, so no VITE_REVERB_* values are baked into the bundle.
npm ci --no-audit --no-fund
npm run build
rm -rf node_modules public/hot

printf '{"version":"%s","commit":"%s","built_at":"%s"}\n' "$VERSION" "$COMMIT" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > build.json

mkdir -p "$ROOT/dist"
ARCHIVE="$ROOT/dist/noq-$VERSION.tar.gz"
# Sensible modes inside the archive; deploy.sh sets the final ones on the server.
chmod -R u=rwX,go=rX .
tar --owner=0 --group=0 --numeric-owner -czf "$ARCHIVE" .
cd "$ROOT"

"$ROOT/scripts/verify-release.sh" "dist/noq-$VERSION.tar.gz"
(cd "$ROOT/dist" && sha256sum "noq-$VERSION.tar.gz" > "noq-$VERSION.tar.gz.sha256")
echo "Release: $ARCHIVE"
