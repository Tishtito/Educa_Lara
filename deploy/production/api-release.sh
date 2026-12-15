#!/usr/bin/env bash
#
# Installs one API release. Runs as tito on codepasstech-uno; needs no sudo.
#
# stdin is the package from build-package.sh, streamed by GitHub Actions. The
# server has no checkout, no Composer and no GitHub access.
#
# Installed as ~/bin/elimupass-api-deploy and pinned as the forced command on
# the API's CI key. A COPY, outside the releases: a package must not be able to
# replace the script that installs it. Re-install by hand when this changes
# (docs/prod-deploy.md). Settings: api-deploy.conf, installed beside it.
#
#   $APP/shared/.env, $APP/shared/storage   kept between releases
#   $APP/releases/<timestamp>               one package each
#   $APP/current                            the live one
#
set -euo pipefail
# The cached config holds every secret in .env. Nothing here is for other users
# unless an ACL below says so.
umask 077

KEEP_RELEASES=5
KEEP_BACKUPS=14
PHP=php8.4
APP_USER=elimupass
WEB_USER=www-data
HEALTH_CURL_ARGS=()
HEALTH_WAIT=3
# shellcheck source=/dev/null
. "${BASH_SOURCE[0]}.conf"   # APP, BACKUPS, HEALTH_URL, and any of the above

SHARED=$APP/shared
ENV_FILE=$SHARED/.env
REL=$APP/releases/$(date +%Y%m%d%H%M%S)

fail() { echo "FAILED: $*"; exit 1; }
setting() { grep -m1 "^$1=" "$ENV_FILE" | cut -d= -f2- || true; }
artisan() { (cd "$REL" && "$PHP" artisan "$@" </dev/null); }

# One rename, so there is no moment without a `current`.
switch_to() {
    ln -sfn "$1" "$APP/.current.new"
    mv -T "$APP/.current.new" "$APP/current"
}

prune() {
    local live
    live=$(basename "$(readlink -f "$APP/current")")
    # By name (a timestamp): tar sets directory dates from the package.
    # Never the live one, whatever its age.
    (cd "$APP/releases" && ls -1r | tail -n +$((KEEP_RELEASES + 1)) | { grep -vx "$live" || true; } | xargs -r rm -rf)
}

exec 9>"$APP/.deploy.lock"
flock -n 9 || fail "another release is being installed"

[ -f "$ENV_FILE" ] || fail "$ENV_FILE does not exist (docs/prod-deploy.md, Part 4)"
for name in APP_KEY DB_PASSWORD; do
    [ -n "$(setting $name)" ] || fail "$name is empty in $ENV_FILE"
done
PREV=$(readlink -f "$APP/current" 2>/dev/null || true)
[ -n "$PREV" ] && [ -d "$PREV" ] || PREV=

# Until the switch, any failure leaves the live release as it was and removes
# the unfinished one.
switched=0
DUMP=
cleanup() {
    [ "$switched" = 1 ] && return 0
    rm -rf "$REL"
    [ -z "$DUMP" ] || rm -f "$DUMP.part"
    echo "Not released. The live version was not switched."
}
trap cleanup EXIT

echo "==> Unpacking"
mkdir -p "$REL"
# GNU tar strips a leading / and refuses '..' members.
tar -xzf - -C "$REL" --no-same-owner --no-same-permissions
for path in artisan public/index.php vendor/autoload.php RELEASE; do
    [ -s "$REL/$path" ] || fail "the package has no $path"
done
[ ! -e "$REL/.env" ] && [ ! -e "$REL/storage" ] || fail "the package brings its own .env or storage"
COMMIT=$(head -c 12 "$REL/RELEASE")

mkdir -p "$REL/bootstrap/cache" \
    "$SHARED"/storage/{app/private,app/public,logs} \
    "$SHARED"/storage/framework/{cache/data,sessions,views,dompdf}
ln -s "$ENV_FILE" "$REL/.env"
ln -s "$SHARED/storage" "$REL/storage"
# For config:cache run by hand later, whatever that shell's umask is.
setfacl -d -m "u:$APP_USER:rX,o::---" "$REL/bootstrap/cache"

if [ -n "$PREV" ]; then
    echo "==> Workers match this release"
    artisan ops:check-workers

    echo "==> Backing up the database"
    # BEFORE the migration: it is the only way back from a bad schema change.
    mkdir -p "$BACKUPS"
    chmod 700 "$BACKUPS"   # dumps hold pupils' personal data
    DUMP=$BACKUPS/$(setting DB_DATABASE)-$(date +%Y%m%d%H%M%S).sql.gz
    MYSQL_PWD=$(setting DB_PASSWORD) mysqldump --single-transaction --quick \
        -h "$(setting DB_HOST)" -P "$(setting DB_PORT)" -u "$(setting DB_USERNAME)" \
        "$(setting DB_DATABASE)" | gzip > "$DUMP.part"
    mv "$DUMP.part" "$DUMP"
    echo "    $DUMP ($(du -h "$DUMP" | cut -f1))"
    ls -1t "$BACKUPS"/*.sql.gz | tail -n +$((KEEP_BACKUPS + 1)) | xargs -r rm -f
else
    echo "==> First release: no workers to check and no data to back up yet"
fi

echo "==> Migrations"
artisan migrate --force
if [ -z "$PREV" ]; then
    echo "==> Reference data"
    artisan db:seed --force
fi

echo "==> Permissions registry"
# A new route guarded by can:<slug> 403s for everyone until this runs.
artisan permissions:sync

echo "==> Caches"
artisan config:cache
artisan route:cache
artisan event:cache

# The app may read its code but never change it; nginx may reach public/ only.
chmod 640 "$ENV_FILE"
setfacl -m "u:$APP_USER:r" "$ENV_FILE"
chmod -R o-rwx "$REL"
setfacl -R -P -m "u:$APP_USER:rX" "$REL"
setfacl -m "u:$WEB_USER:x" "$REL"
setfacl -R -P -m "u:$WEB_USER:rX" "$REL/public"

echo "==> Switching to $(basename "$REL")"
switch_to "$REL"
switched=1
# A running worker keeps the code it started with; this makes each one finish
# its job and start again from `current`.
artisan queue:restart

if [ -z "$PREV" ]; then
    echo "==> Installed $COMMIT. Next: start the workers (docs/prod-deploy.md, Part 6)"
    exit 0
fi

echo "==> Health"
sleep "$HEALTH_WAIT"
code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 ${HEALTH_CURL_ARGS[@]+"${HEALTH_CURL_ARGS[@]}"} "$HEALTH_URL" || true)   # 000 when unreachable
if [ "$code" != 200 ]; then
    switch_to "$PREV"
    (cd "$PREV" && "$PHP" artisan queue:restart </dev/null) || true
    touch "$REL/FAILED"   # kept for a while: a worker may still be running in it
    prune
    echo "    Back on $(basename "$PREV"). Database migrations were NOT reversed; the backup is $DUMP"
    fail "$HEALTH_URL returned $code"
fi
echo "    $HEALTH_URL -> 200"

prune
# Compiled templates are named after their release's path, so old ones pile up.
find "$SHARED/storage/framework/views" -name '*.php' -mtime +30 -delete 2>/dev/null || true
echo "==> Deployed $COMMIT as $(basename "$REL")"
