#!/usr/bin/env bash
#
# Builds the API package that production receives: the files PHP runs, and
# nothing else. Run by CI (the `package` job); works the same on a computer.
#
#   bash deploy/production/build-package.sh api.tar.gz
#
# A fixed list, not "everything except": a new top-level folder stays out of
# production until someone adds it here.
#
set -euo pipefail

ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
OUT=$(realpath -m "${1:?usage: build-package.sh OUTPUT.tar.gz}")
STAGE=$(mktemp -d)
trap 'rm -rf "$STAGE"' EXIT

cd "$ROOT"
# composer.json ships because Laravel reads the app's namespace from it.
# bootstrap/cache is rebuilt on the server: a local one holds local settings.
tar -cf - --exclude='bootstrap/cache/*' --exclude='public/storage' --exclude='public/hot' \
    app bootstrap config database/migrations database/seeders public \
    resources/views routes artisan composer.json composer.lock \
    | tar -xf - -C "$STAGE"

# --no-scripts: they start the app, which has no .env here.
composer install --working-dir="$STAGE" --no-dev --no-scripts --prefer-dist \
    --optimize-autoloader --no-interaction --no-progress
rm "$STAGE/composer.lock"
echo "${GITHUB_SHA:-$(git rev-parse HEAD)}" > "$STAGE/RELEASE"

fail() { echo "FAILED: $*" >&2; exit 1; }
for path in artisan public/index.php vendor/autoload.php bootstrap/app.php composer.json; do
    [ -s "$STAGE/$path" ] || fail "the package has no $path"
done
for path in tests docs deploy .github node_modules storage; do
    [ ! -e "$STAGE/$path" ] || fail "the package contains $path"
done
found=$(find "$STAGE" \( -name .git -o -name '.env' -o -name '.env.*' -o -name '*.sql' -o -name '*.sql.gz' \) -print -quit)
[ -z "$found" ] || fail "the package contains ${found#"$STAGE"/}"
grep -Eq '"dev": *false' "$STAGE/vendor/composer/installed.json" || fail "the package contains dev dependencies"

tar -czf "$OUT" -C "$STAGE" .
echo "Built $OUT ($(du -h "$OUT" | cut -f1)) from $(cat "$STAGE/RELEASE")"
