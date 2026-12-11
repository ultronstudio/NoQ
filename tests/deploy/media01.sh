#!/usr/bin/env bash
# Deploys a real release archive the way media-01 runs it:
# Caddy (HTTPS) -> Nginx on 127.0.0.1:8088 (www-data) -> PHP-FPM pool and cron
# of the environment's own user -> MariaDB on 127.0.0.1.
#
# Runs as root inside a THROWAWAY container built from tests/deploy/Dockerfile:
#
#   docker build -t noq-media01 tests/deploy
#   docker run --rm -v "$PWD:/repo:ro" noq-media01 bash /repo/tests/deploy/media01.sh /repo/dist/noq-<v>.tar.gz
#
# SCRIPT_ROOT chooses what Nginx passes as SCRIPT_FILENAME: "$document_root" (default,
# the more fragile choice, PHP may cache the symlink target) or "$realpath_root".
set -uo pipefail

[ -f /.dockerenv ] || { echo "Refusing to run outside a throwaway container." >&2; exit 2; }

REPO="$(cd "$(dirname "$0")/../.." && pwd)"
ARCHIVE="$(readlink -f "${1:?usage: media01.sh <release.tar.gz>}")"
SCRIPT_ROOT="${SCRIPT_ROOT:-\$document_root}"
USER_NAME=noq-staging
BASE=/srv/noq-staging
HOST=staging.noq.test
URL="https://$HOST"
DB_PASSWORD="$(head -c 18 /dev/urandom | base64 | tr -dc 'a-zA-Z0-9')"
ADDRESS="$(hostname -i | awk '{print $1}')"
LOG=/tmp/media01.log

failures=0
check() {
    if eval "$2" > /dev/null 2>&1; then
        echo "PASS  $1"
    else
        echo "FAIL  $1"
        tail -15 "$LOG" | sed 's/^/      | /'
        failures=$((failures + 1))
    fi
}
as_app() { runuser -u "$USER_NAME" -- "$@"; }
as_web() { runuser -u www-data -- "$@"; }
artisan() { (cd "$BASE/current" && as_app /usr/bin/php8.4 artisan "$@"); }
sql() { mariadb -N noq_staging -e "$1"; }

# ----------------------------------------------------------------- the server ---

useradd --system --create-home "$USER_NAME"
mkdir -p "$BASE"/{releases,shared,incoming}
chown -R "$USER_NAME:$USER_NAME" "$BASE"
chown "$USER_NAME:www-data" "$BASE"
chmod 750 "$BASE"
chmod 711 "$BASE/releases"
chmod 700 "$BASE/shared" "$BASE/incoming"

mkdir -p /run/mysqld && chown mysql:mysql /run/mysqld
[ -d /var/lib/mysql/mysql ] || mariadb-install-db --user=mysql > /dev/null
mariadbd --user=mysql --bind-address=127.0.0.1 --skip-name-resolve=0 > /tmp/mariadb.log 2>&1 &
for _ in $(seq 1 60); do mariadb -e 'select 1' > /dev/null 2>&1 && break; sleep 1; done
mariadb -e "CREATE DATABASE noq_staging; CREATE USER 'noq_staging'@'127.0.0.1' IDENTIFIED BY '$DB_PASSWORD'; GRANT ALL ON noq_staging.* TO 'noq_staging'@'127.0.0.1';"

rm /etc/php/8.4/fpm/pool.d/www.conf
cat > /etc/php/8.4/fpm/pool.d/noq-staging.conf << EOF
[noq-staging]
user = $USER_NAME
group = $USER_NAME
listen = /run/php/noq-staging.sock
listen.owner = www-data
listen.group = www-data
pm = static
pm.max_children = 4
EOF
mkdir -p /run/php && php-fpm8.4 -D

cat > /etc/nginx/sites-enabled/default << EOF
server {
    listen 127.0.0.1:8088;
    server_name $HOST;
    root $BASE/current/public;
    index index.php;
    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $SCRIPT_ROOT\$fastcgi_script_name;
        fastcgi_pass unix:/run/php/noq-staging.sock;
    }
    location ~ /\. { return 404; }
}
EOF
nginx

# Clients reach Caddy over the container's network address, not over loopback.
echo "$ADDRESS $HOST" >> /etc/hosts
printf '{\n    admin off\n    skip_install_trust\n}\n%s {\n    tls internal\n    reverse_proxy 127.0.0.1:8088\n}\n' "$HOST" > /tmp/Caddyfile
XDG_DATA_HOME=/tmp/caddy caddy run --config /tmp/Caddyfile --adapter caddyfile > /tmp/caddy.log 2>&1 &
for _ in $(seq 1 60); do [ -f /tmp/caddy/caddy/pki/authorities/local/root.crt ] && break; sleep 1; done
cp /tmp/caddy/caddy/pki/authorities/local/root.crt /tmp/caddy-ca.crt && chmod 644 /tmp/caddy-ca.crt
export CURL_CA_BUNDLE=/tmp/caddy-ca.crt

# The committed template, with only the blanks filled in.
sed -e "s#^APP_URL=.*#APP_URL=$URL#" \
    -e "s#^APP_KEY=.*#APP_KEY=base64:$(head -c 32 /dev/urandom | base64)#" \
    -e "s#^DB_DATABASE=.*#DB_DATABASE=noq_staging#" \
    -e "s#^DB_USERNAME=.*#DB_USERNAME=noq_staging#" \
    -e "s#^DB_PASSWORD=.*#DB_PASSWORD=$DB_PASSWORD#" \
    "$REPO/deploy/env.staging.example" > "$BASE/shared/.env"
chown "$USER_NAME:$USER_NAME" "$BASE/shared/.env" && chmod 600 "$BASE/shared/.env"

upload() {
    install -o "$USER_NAME" -g "$USER_NAME" -m 600 "$1" "$BASE/incoming/$(basename "$1")"
    install -o "$USER_NAME" -g "$USER_NAME" -m 600 "$REPO/scripts/deploy.sh" "$BASE/incoming/deploy.sh"
}
deploy() {
    sleep 1
    as_app env PHP=/usr/bin/php8.4 CURL_CA_BUNDLE=/tmp/caddy-ca.crt ${HEALTH_ATTEMPTS:+HEALTH_ATTEMPTS=$HEALTH_ATTEMPTS} \
        bash "$BASE/incoming/deploy.sh" "$BASE" "$@" > "$LOG" 2>&1
}
served() { curl -fsS "$URL/version.json" | sed -E 's/.*"commit":"([^"]*)".*/\1/'; }

# A variant of the release: new commit id plus whatever the function changes.
variant() {
    local name="$1" change="$2" dir
    dir="$(mktemp -d)"
    tar -xzf "$ARCHIVE" -C "$dir"
    sed -i -E "s/\"commit\":\"[^\"]*\"/\"commit\":\"$name\"/" "$dir/build.json"
    (cd "$dir" && eval "$change")
    tar -czf "/tmp/$name.tar.gz" -C "$dir" .
    rm -rf "$dir"
    upload "/tmp/$name.tar.gz"
}

echo "SCRIPT_FILENAME uses $SCRIPT_ROOT"

# --------------------------------------------------------- first deployment ---

upload "$ARCHIVE"
deploy "$BASE/incoming/$(basename "$ARCHIVE")"
status=$?
check "first deployment succeeds" '[ $status = 0 ]'
check "health endpoint over HTTPS" 'curl -fsS "$URL/up"'
asset="$(find "$BASE/current/public/build/assets" -name '*.css' -printf '%f\n' | head -1)"
check "Nginx serves built assets" 'curl -fsS "$URL/build/assets/$asset"'
check "www-data reads public/" 'as_web head -c1 "$BASE/current/public/index.php"'
check "www-data cannot read application code" '! as_web head -c1 "$BASE/current/app/Models/User.php"'
check "www-data cannot read the configuration" '! as_web head -c1 "$BASE/current/.env" && ! as_web head -c1 "$BASE/current/config/app.php"'
check "www-data cannot reach shared data or list releases" '! as_web ls "$BASE/shared" && ! as_web ls "$BASE/releases"'
check "dotfiles and code are not served" '[ "$(curl -s -o /dev/null -w "%{http_code}" "$URL/.env")" = 404 ]'

# ------------------------------------------- behind two proxies: HTTPS, IP, CSRF ---

headers="$(curl -sS -D - -o /dev/null "$URL/login")"
check "HTTPS is recognised (HSTS sent)" 'grep -qi "^strict-transport-security:" <<< "$headers"'
check "session cookie is Secure, HttpOnly, SameSite" 'grep -i "^set-cookie: noq_staging_session=" <<< "$headers" | grep -i secure | grep -i httponly | grep -qi samesite=lax'
check "generated links use https" '! curl -fsS "$URL/login" | grep -q "http://$HOST"'

artisan noq:create-user spravce@noq.test Spravce --link > "$LOG" 2>&1
password="$(artisan noq:reset-password spravce@noq.test | sed -E 's/.*: //' | tail -1)"
artisan noq:super-admin spravce@noq.test > "$LOG" 2>&1

jar=/tmp/cookies
token="$(curl -fsS -c $jar -b $jar "$URL/login" | grep -o 'data-csrf="[^"]*"' | head -1 | cut -d'"' -f2)"
check "login without a CSRF token is refused" '[ "$(curl -s -o /dev/null -w "%{http_code}" -c $jar -b $jar --data-urlencode email=spravce@noq.test --data-urlencode "password=$password" "$URL/login")" = 419 ]'
location="$(curl -s -D - -o /dev/null -c $jar -b $jar --data-urlencode "_token=$token" --data-urlencode email=spravce@noq.test --data-urlencode "password=$password" "$URL/login" | grep -i '^location:' | tr -d '\r' | awk '{print $2}')"
check "login with the token redirects over https" '[ "$location" = "$URL/dashboard" ]'
check "the application sees the visitor's address, not the proxy's" '[ "$(sql "select ip_address from sessions where user_id is not null order by last_activity desc limit 1")" = "$ADDRESS" ]'
check "a forged X-Forwarded-For is ignored" 'curl -s -o /dev/null -H "X-Forwarded-For: 203.0.113.9" -c /tmp/forged -b /tmp/forged "$URL/login" && [ "$(sql "select count(*) from sessions where ip_address = \"203.0.113.9\"")" = 0 ]'

# -------------------------------------------- next deployment while cron runs ---

(while [ -e /tmp/cron-on ] || [ ! -e /tmp/cron-stop ]; do
    (cd "$BASE/current" && as_app /usr/bin/php8.4 artisan schedule:run >> /tmp/cron.log 2>&1)
    sleep 0.5
done) &
cron=$!

variant second true
deploy "$BASE/incoming/second.tar.gz"
status=$?
touch /tmp/cron-stop; wait $cron 2> /dev/null
check "second deployment succeeds with cron running" '[ $status = 0 ]'
check "the new build is served" '[ "$(served)" = second ]'
check "scheduled commands did not fail" '! grep -qiE "exception|SQLSTATE" /tmp/cron.log'
dump="$(ls -t "$BASE"/shared/backups/*.sql 2> /dev/null | head -1)"
check "the database was dumped with mariadb-dump, readable only by the owner" 'grep -q "CREATE TABLE \`users\`" "$dump" && grep -q "spravce@noq.test" "$dump" && [ "$(stat -c %a "$dump")" = 600 ]'

# ------------------------------------------------------------------ failures ---

variant badmigration 'printf "%s\n" "<?php return new class extends Illuminate\\Database\\Migrations\\Migration { public function up(): void { throw new RuntimeException(\"boom\"); } };" > database/migrations/2099_01_01_000000_boom.php'
deploy "$BASE/incoming/badmigration.tar.gz"
status=$?
check "a failing migration aborts" '[ $status != 0 ]'
check "the previous release keeps serving, out of maintenance" '[ "$(served)" = second ] && curl -fsS "$URL/login"'

variant unhealthy 'echo "<?php http_response_code(500);" > public/index.php'
HEALTH_ATTEMPTS=5 deploy "$BASE/incoming/unhealthy.tar.gz"
status=$?
check "an unhealthy release aborts" '[ $status != 0 ]'
# No waiting here: the script itself must not return before the previous release is back.
check "the previous release serves again" '[ "$(served)" = second ]'

variant third true
deploy "$BASE/incoming/third.tar.gz"
check "deploying works again after the failures" '[ "$(served)" = third ]'

deploy --rollback
status=$?
check "rollback returns to the previous release" '[ $status = 0 ] && [ "$(served)" = second ]'
check "only working releases are kept" '[ "$(find "$BASE/releases" -mindepth 1 -maxdepth 1 -type d | wc -l)" = 3 ]'

echo
[ "$failures" = 0 ] && echo "ALL PASSED" || echo "$failures FAILED"
exit $((failures > 0))
