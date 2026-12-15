#!/usr/bin/env bash
#
# One-time root set-up for Elimu Pass production on codepasstech-uno.
# Guide: docs/prod-deploy.md.
#
#   sudo bash setup-root.sh             packages, user, folders, database, TLS, nginx
#   sudo bash setup-root.sh --workers   queue workers and scheduler, once the
#                                       first release is installed
#
# Safe to run again: every step checks or overwrites only its own work.
#
# ANOTHER LIVE SITE (geopinproperties.co.ke) SHARES THIS SERVER. It runs PHP 8.2
# through /usr/bin/php, php8.2-fpm, and its own nginx and Supervisor files. This
# script touches none of them, and checks them at the end.
#
set -euo pipefail

SRC=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
OWNER=tito
BASE=/home/tito/Elimupass
API=$BASE/Educa_Lara
APP_USER=elimupass
DB=elimupass
DB_PASS_FILE=$BASE/setup/db-password
DOMAINS=(api.elimupass.co.ke admin.elimupass.co.ke portal.elimupass.co.ke)
SERVER_IP=13.140.177.191
NEIGHBOURS=(https://geopinproperties.co.ke https://admin.geopinproperties.co.ke https://api.geopinproperties.co.ke)

say() { printf '\n==> %s\n' "$*"; }
die() { printf '\nSTOPPED: %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" = 0 ] || die "run this with sudo"
[ -d "$BASE" ] || die "$BASE does not exist"

# Directly at this machine, so Cloudflare cannot hide a local problem.
neighbours() {
    local url host
    for url in "${NEIGHBOURS[@]}"; do
        host=${url#https://}
        printf '%s %s\n' "$host" "$(curl -sk -o /dev/null -w '%{http_code}' --max-time 15 \
            --resolve "$host:443:127.0.0.1" "$url" || true)"
    done
    /usr/bin/php -r 'echo "php ", PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION, "\n";'
    supervisorctl status 2>/dev/null | awk '/^landverify/ {print $1, $2}' || true
}

check_neighbours() {
    say "Checking the other site on this server"
    local after i
    # A few tries: its workers restart themselves every hour, and may be mid-way.
    for i in 1 2 3; do
        after=$(neighbours)
        [ "$after" != "$BEFORE" ] || break
        sleep 10
    done
    if [ "$after" = "$BEFORE" ]; then
        printf '%s\n    unchanged\n' "$after"
    else
        printf 'before:\n%s\nafter:\n%s\n' "$BEFORE" "$after"
        die "the other site looks different from before this script ran. Look into that first."
    fi
}

reload_nginx() {
    nginx -t || die "nginx rejected the configuration, so it was NOT reloaded. The running sites are unaffected, but fix this before nginx next restarts."
    systemctl reload nginx
}

# Who can read what. Files are tito's (releases are installed as tito); the app
# runs as elimupass and writes only shared/storage, never its own code; nginx
# (www-data) may pass through to a release's public/ and reach nothing private.
# api-release.sh sets the permissions inside each release.
app_folders() {
    say "API folders and permissions"
    local storage=$API/shared/storage
    install -d -m 0750 -o "$OWNER" -g "$OWNER" "$API" "$API/releases" "$API/shared"
    setfacl -m "u:$APP_USER:x,u:www-data:x" "$API" "$API/releases"
    setfacl -m "u:$APP_USER:x" "$API/shared"
    [ -d "$storage" ] || install -d -m 0750 -o "$OWNER" -g "$OWNER" "$storage"
    chmod -R o-rwx "$storage"
    setfacl -R -m "u:$APP_USER:rwX,u:$OWNER:rwX" "$storage"
    # Defaults: whichever of the two users creates a file, the other can use it.
    # Directories only; a file has no defaults.
    find "$storage" -type d -exec setfacl -d -m "u:$APP_USER:rwX,u:$OWNER:rwX,o::---" {} +
    if [ -f "$API/shared/.env" ]; then
        chmod 640 "$API/shared/.env"
        setfacl -m "u:$APP_USER:r" "$API/shared/.env"
    fi
}

workers() {
    [ -f "$API/current/artisan" ] || die "no release is installed in $API yet. Run the API's deploy on GitHub first."

    app_folders
    sudo -u "$APP_USER" php8.4 "$API/current/artisan" about --only=environment >/dev/null \
        || die "the app does not start as the $APP_USER user. Run: sudo -u $APP_USER php8.4 $API/current/artisan about"

    say "Queue workers"
    install -m 0644 "$SRC/supervisor.conf" /etc/supervisor/conf.d/elimupass-worker.conf
    supervisorctl reread
    # Named group only: a bare `update` could restart the other site's workers.
    supervisorctl update elimupass

    say "Scheduler"
    install -m 0644 "$SRC/scheduler.cron" /etc/cron.d/elimupass-scheduler

    say "Waiting for the workers and scheduler to report in (up to 7 minutes)"
    local code=000 i
    for i in $(seq 1 42); do
        code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 \
            --resolve api.elimupass.co.ke:443:127.0.0.1 https://api.elimupass.co.ke/up || true)
        [ "$code" = 200 ] && break
        sleep 10
    done
    supervisorctl status 'elimupass:*' || true
    [ "$code" = 200 ] || die "https://api.elimupass.co.ke/up still returns $code. See Troubleshooting in docs/prod-deploy.md."
    echo "    https://api.elimupass.co.ke/up -> 200"
}

base() {
    say "Keeping plain php at 8.2 for the other site"
    # Installing 8.4 would otherwise repoint /usr/bin/php, and the other site's
    # workers with it. --set makes the choice manual, so packages leave it alone.
    update-alternatives --set php /usr/bin/php8.2

    say "PHP 8.4"
    local packages=(acl php8.4-{fpm,cli,mysql,mbstring,xml,curl,zip,bcmath,gd,intl,opcache})
    # l = only list services that want a restart; never restart them for us.
    export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l
    apt-get update -q
    local plan upgrades
    plan=$(apt-get -s install "${packages[@]}")
    if grep -q '^Remv' <<<"$plan"; then
        grep '^Remv' <<<"$plan"
        die "installing PHP 8.4 would remove the packages above"
    fi
    # Upgrades show the old version in [brackets]; new packages do not.
    upgrades=$(grep -E '^Inst [^ ]+ \[' <<<"$plan" || true)
    if [ -n "$upgrades" ]; then
        printf 'This would also UPGRADE packages that are already installed:\n%s\n' "$upgrades"
        read -r -p "Continue? Type yes: " answer
        [ "$answer" = yes ] || die "nothing was installed"
    fi
    apt-get install -y -q "${packages[@]}"

    say "The $APP_USER user"
    id "$APP_USER" >/dev/null 2>&1 \
        || useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$APP_USER"
    # Pass through these directories, without being able to list them.
    setfacl -m "u:$APP_USER:x,u:www-data:x" "/home/$OWNER" "$BASE"
    app_folders

    say "PHP-FPM pool"
    install -m 0644 "$SRC/php-fpm-pool.conf" /etc/php/8.4/fpm/pool.d/elimupass.conf
    # The stock pool would sit idle as www-data.
    [ ! -f /etc/php/8.4/fpm/pool.d/www.conf ] \
        || mv /etc/php/8.4/fpm/pool.d/www.conf /etc/php/8.4/fpm/pool.d/www.conf.disabled
    php-fpm8.4 -t
    systemctl enable -q php8.4-fpm
    systemctl restart php8.4-fpm

    say "Database"
    install -d -m 0700 -o "$OWNER" -g "$OWNER" "$BASE/setup"
    if [ ! -s "$DB_PASS_FILE" ]; then
        (umask 077; openssl rand -hex 24 > "$DB_PASS_FILE")
        chown "$OWNER:$OWNER" "$DB_PASS_FILE"
    fi
    local pass
    pass=$(cat "$DB_PASS_FILE")
    mysql <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB'@'localhost' IDENTIFIED BY '$pass';
CREATE USER IF NOT EXISTS '$DB'@'127.0.0.1' IDENTIFIED BY '$pass';
ALTER USER '$DB'@'localhost' IDENTIFIED BY '$pass';
ALTER USER '$DB'@'127.0.0.1' IDENTIFIED BY '$pass';
GRANT ALL PRIVILEGES ON \`$DB\`.* TO '$DB'@'localhost';
GRANT ALL PRIVILEGES ON \`$DB\`.* TO '$DB'@'127.0.0.1';
SQL
    echo "    database and user \"$DB\"; password in $DB_PASS_FILE"

    say "nginx, port 80"
    install -m 0644 "$SRC/nginx/zz-elimupass-http.conf" /etc/nginx/sites-available/zz-elimupass-http
    ln -sfn /etc/nginx/sites-available/zz-elimupass-http /etc/nginx/sites-enabled/zz-elimupass-http
    reload_nginx

    say "TLS certificate"
    if [ ! -f /etc/letsencrypt/live/elimupass.co.ke/fullchain.pem ]; then
        local d ip args=()
        for d in "${DOMAINS[@]}"; do
            ip=$(getent ahostsv4 "$d" | awk 'NR==1 {print $1}' || true)
            [ "$ip" = "$SERVER_IP" ] \
                || die "$d points at \"${ip:-nothing}\", not $SERVER_IP. Add the DNS record (DNS only, grey cloud), wait a minute, and run this again."
            args+=(-d "$d")
        done
        certbot certonly --webroot -w /var/www/html --cert-name elimupass.co.ke \
            --deploy-hook "systemctl reload nginx" --non-interactive "${args[@]}"
    fi

    say "nginx, the three sites"
    install -m 0644 "$SRC"/nginx/elimupass-{cloudflare,tls,web}.conf /etc/nginx/snippets/
    install -m 0644 "$SRC/nginx/elimupass-cache-map.conf" /etc/nginx/conf.d/elimupass-cache-map.conf
    install -m 0644 "$SRC/nginx/zz-elimupass.conf" /etc/nginx/sites-available/zz-elimupass
    ln -sfn /etc/nginx/sites-available/zz-elimupass /etc/nginx/sites-enabled/zz-elimupass
    reload_nginx
}

BEFORE=$(neighbours)

case "${1:-}" in
    '') base ;;
    --workers) workers ;;
    *) die "unknown option: $1" ;;
esac

check_neighbours
say "Done"
