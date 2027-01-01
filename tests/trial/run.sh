#!/bin/sh
# The trial checks: a real Laravel application in PHP-FPM behind nginx with opcache, lensd beside it, and a table of what
# Lens costs and whether anything was lost: run.sh [quick]
# In full it takes 5 minutes, and wants a machine that does nothing else. "quick" takes one, and only lost messages and
# pages that wait for lensd can fail it. Needs Docker, Composer and Go.
set -eu
here=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$here/../.." && pwd)
work=$(mktemp -d)
name="lens-trial-$$"
# The files of the application belong to the user of the container.
clean() {
    docker rm -f "$name" > /dev/null 2>&1 || true
    docker run --rm --cpus 1 --memory 256m -v "$work:/apps" php:8.4-fpm-alpine sh -c 'rm -rf /apps/*' || true
    docker rmi "$name" > /dev/null 2>&1 || true
    rm -rf "$work"
}
trap clean EXIT
trap 'exit 130' INT TERM HUP

# The application has two processors, which lensd shares. What asks for the pages has two others.
app_cpus=2,3
if test "$(nproc --all)" -ge 6; then ask_cpus=4,5; else ask_cpus=0,1; fi

"$root/release/build.sh" "$work/dist" > /dev/null
"$root/sdk/laravel/tests/real-app/make.sh" 13 "$work/with"
# No row in the database for each visitor: only the 15 queries of the page.
sed -i 's/^APP_ENV=.*/APP_ENV=production/; s/^APP_DEBUG=.*/APP_DEBUG=false/; s/^SESSION_DRIVER=.*/SESSION_DRIVER=cookie/' "$work/with/.env"
cp -r "$work/with" "$work/without"
(cd "$work/without" && composer remove --quiet --no-interaction devsarto/telescope-lens)
test ! -e "$work/without/vendor/devsarto"
case "$(uname -m)" in x86_64) processor=amd64 ;; *) processor=arm64 ;; esac
mkdir -p "$work/with/storage/lens"
cp "$work"/dist/*"$processor" "$work/with/storage/lens/lensd"

docker build --quiet --tag "$name" "$here" > /dev/null
chmod 755 "$work"
docker run --detach --rm --name "$name" --cpus 4 --cpuset-cpus "$app_cpus,$ask_cpus" --memory 3g --env APP_CPUS="$app_cpus" \
    -v "$work:/apps" -v "$here:/trial:ro" "$name" taskset -c "$app_cpus" sh -c 'nginx && exec php-fpm --nodaemonize --allow-to-run-as-root' > /dev/null
docker exec "$name" sh -c 'for app in with without; do cd /apps/$app && php artisan optimize > /dev/null && chown -R www-data storage database; done'
# In the background: a shell that waits for a command in front of it does not hear that it must stop.
docker exec --user www-data "$name" taskset -c "$ask_cpus" php /trial/trial.php "$@" &
wait $!
