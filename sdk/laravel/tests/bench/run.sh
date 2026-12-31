#!/bin/sh
# What the package adds to a page of a real application, under PHP-FPM and nginx with opcache: run.sh [laravel]
# Fails at 1 ms or more, except for the first page of a worker. Needs Docker and Composer. Takes about 2 minutes. Run it on a machine that does nothing else.
set -eu
laravel=${1:-13}
here=$(cd "$(dirname "$0")" && pwd)
work=$(mktemp -d)
name="lens-bench-$$"
trap 'docker rm -f "$name" > /dev/null 2>&1 || true; docker rmi lens-bench > /dev/null 2>&1 || true; docker run --rm -v "$work:/apps" php:8.4-fpm-alpine sh -c "rm -rf /apps/*"; rm -rf "$work"' EXIT

"$here/../real-app/make.sh" "$laravel" "$work/with"
cp -r "$work/with" "$work/without"
(cd "$work/without" && composer remove --quiet --no-interaction devsarto/telescope-lens)
docker build --quiet --tag lens-bench "$here"
chmod 755 "$work"
# On two cores of its own: moving between them is most of the noise.
docker run --detach --name "$name" --cpuset-cpus 2,3 -v "$work:/apps" -v "$here/measure.php:/measure.php:ro" lens-bench > /dev/null
for app in with without; do
    docker exec "$name" sh -c "cd /apps/$app && composer=\$(ls vendor/devsarto 2>/dev/null || true); echo \"$app: \${composer:-no package}\" \
        && sed -i 's/^APP_ENV=.*/APP_ENV=production/; s/^APP_DEBUG=.*/APP_DEBUG=false/' .env && php artisan optimize > /dev/null && chown -R www-data storage database"
done
docker exec "$name" php /measure.php
docker exec "$name" sh -c 'ls -la /apps/with/storage/lens/inbox; test ! -e /apps/with/storage/lens/inbox/dropped'
