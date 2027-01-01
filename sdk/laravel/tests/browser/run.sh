#!/bin/sh
# Errors from real browsers, set up as docs/browser.md says, in a new Laravel application: run.sh 12 [port]
#
# First as on a laptop, without nginx. Then as on a server, behind nginx with the lines that lens:browser prints, with
# lensd running, stopped and hanging. browse.js says what has to be true. Needs Composer, Go, npm, nginx, Chrome, and the
# Firefox of "npx playwright-core@1.65.2 install firefox". LENS_TEST_BROWSERS="chrome" leaves that one out. Uses four
# ports, from that one on.
set -eu
laravel=$1
port=${2:-58200}
here=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$here/../../../.." && pwd)
work=$(mktemp -d)
app="$work/app"
lens="$app/storage/lens"
php=$((port + 2))
php_server=
nginx=
workers() { test -z "$php_server" || cat "/proc/$php_server/task/$php_server/children"; }   # they do not end with it
trap 'for id in $(workers) $php_server $nginx $(cat "$work/lensd.pid" 2> /dev/null); do kill -CONT "$id" || true; kill "$id" || true; done 2> /dev/null; rm -rf "$work"' EXIT
command -v "${NGINX:-nginx}" > /dev/null || { echo 'This needs nginx.'; exit 1; }

fail() { echo "WRONG $1"; cat "$work/out" "$work/lensd.log" 2> /dev/null; exit 1; }
artisan() { php artisan "$@" > "$work/out" 2>&1; }
says() { grep -qF -- "$1" "$work/out" || fail "it does not say: $1"; }
within() { tries=0; until eval "$2"; do tries=$((tries + 1)); test "$tries" -lt 100 || fail "$1"; sleep 0.1; done; }
set_env() { sed -i "/^$1=/d" .env; echo "$1=$2" >> .env; }
start_lensd() {
    php artisan lens:start > "$work/lensd.log" 2>&1 &
    echo $! > "$work/lensd.pid"
    within 'lensd does not listen for browsers' "grep -q 'listening for messages over HTTP' '$work/lensd.log'"
}
stop_lensd() { kill "$(cat "$work/lensd.pid")"; wait "$(cat "$work/lensd.pid")" || true; }
serve() {   # the application, with four processes: one page calls it several times at once
    test -z "$php_server" || { kill $(workers) "$php_server"; wait "$php_server" || true; }
    (cd public && PHP_CLI_SERVER_WORKERS=4 exec php -S "127.0.0.1:$1" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php) > "$work/server.log" 2>&1 &
    php_server=$!
    within 'PHP does not answer' "curl --silent --fail --output /dev/null http://127.0.0.1:$1/b/call/start"
}
browse() { node "$work/browse.js" "$1" "http://127.0.0.1:$port" "http://127.0.0.1:$((port + 1))" "$lens/lens.sqlite" "$(cat "$work/lensd.pid")" "${2:-}" || { cat "$work/lensd.log"; exit 1; }; }
test_link() { sed -n 's/^ *http[^ ]*\(\/lens-browser\/test?.*\)$/\1/p' "$work/out"; }

"$here/../real-app/make.sh" "$laravel" "$app"
"$root/release/build.sh" "$work/dist" > /dev/null
cp "$work/dist/lensd.sums" "$app/vendor/devsarto/telescope-lens/sdk/laravel/lensd.sums"
cp "$here/browse.js" "$here/stored.php" "$here/package.json" "$here/package-lock.json" "$work"
(cd "$work" && npm ci --ignore-scripts --no-audit --no-fund > /dev/null)
cd "$app"
cp "$here/routes.php" routes/web.php
cp "$here"/b-*.blade.php resources/views/
case "$(uname -m)" in x86_64) file=$(echo "$work"/dist/*amd64) ;; *) file=$(echo "$work"/dist/*arm64) ;; esac

# The front end, as the guide says it for Vite. Vue is the application's own.
npm install --no-audit --no-fund > /dev/null 2>&1
npm install --no-audit --no-fund vue axios '@sentry/browser@^11.30' > /dev/null 2>&1
{ echo "import '../../vendor/devsarto/telescope-lens/sdk/laravel/browser/lens.js';"; cat resources/js/app.js "$here/vue.js"; } > app.js
mv app.js resources/js/app.js
for version in 9 11; do   # of an application that uses Sentry already
    printf "import * as Sentry from 'sentry-%s';\nSentry.init({ dsn: location.origin.replace('//', '//0123@') + '/own/1' });\nwindow.ownSentry = Sentry;\n" "$version" > "$work/own-$version.js"
    "$work/node_modules/.bin/esbuild" "$work/own-$version.js" --bundle --minify --format=iife --log-level=error --outfile="public/own-$version.js"
done
npm run build > "$work/out" 2>&1 || fail 'Vite'
echo "ok    a new Laravel $laravel with a front end of Vite and Vue, and with pages that have a Sentry of their own"

# On a laptop. APP_ENV is local in a new application.
set_env LENS_PORT 0
set_env LENS_WEB_ADDRESS off
set_env LENS_BROWSER_ADDRESS "127.0.0.1:$((port + 3))"
set_env LENS_BROWSER_APIS "http://127.0.0.1:$((port + 1))"
set_env APP_URL "http://127.0.0.1:$port"
set_env SESSION_DRIVER file
set_env CACHE_STORE file
artisan lens:install --no-interaction --from="$file" || fail 'not installed'
says 'set LENS_BROWSER=true in .env'
! artisan lens:browser || fail 'off, and nothing is missing'
set_env LENS_BROWSER true
artisan lens:install --no-interaction && says 'php artisan lens:browser' || fail 'turned on'
! artisan lens:browser || fail 'it works without lensd'
says 'lensd does not run.'
start_lensd
artisan lens:browser || fail 'something is missing on a laptop'
says '@lensBrowserScript'
link=$(test_link)
serve "$port"
browse laptop "$link"

# On a server: another environment, everything cached, and nginx in front.
set_env APP_ENV production
set_env APP_DEBUG false
artisan config:cache && artisan route:cache || fail 'the caches'
! artisan lens:browser || fail 'lensd has the settings of the laptop'
says 'lensd runs with other settings'
stop_lensd
start_lensd
serve "$php"
cat > "$work/nginx.conf" <<NGINX
daemon off;
pid $work/nginx.pid;
error_log stderr crit;
events {}
http {
    access_log off;
    client_body_temp_path $work/nginx-body;
    proxy_temp_path $work/nginx-proxy;
    fastcgi_temp_path $work/nginx-fastcgi;
    uwsgi_temp_path $work/nginx-uwsgi;
    scgi_temp_path $work/nginx-scgi;
    proxy_cache_path $work/nginx-cache keys_zone=pages:1m;
    server {
        listen 127.0.0.1:$port;
        include $work/lens.conf;
        location / {
            proxy_pass http://127.0.0.1:$php;
            proxy_set_header Host \$http_host;
            proxy_cache pages;
            proxy_cache_key \$uri;
        }
    }
    server {
        listen 127.0.0.1:$((port + 1));
        location / { proxy_pass http://127.0.0.1:$php; proxy_set_header Host \$http_host; }
    }
}
NGINX
start_nginx() {
    test -z "$nginx" || { kill "$nginx"; wait "$nginx" || true; }
    "${NGINX:-nginx}" -p "$work" -c "$work/nginx.conf" &
    nginx=$!
    within 'nginx does not answer' "curl --silent --fail --output /dev/null http://127.0.0.1:$port/b/call/start"
}
: > "$work/lens.conf"
start_nginx
! artisan lens:browser || fail 'nginx passes nothing on, and nothing is missing'
says 'is not passed on to lensd: the answer was 404.'
browse 'without the lines' "$(php artisan tinker --execute='echo Lens\Laravel\Browser\Script::testPath();')"
sed -n '/^location/,/^}/p' "$work/out" > "$work/lens.conf"   # as a person copies them
start_nginx
artisan lens:browser || fail 'something is missing behind nginx'
says 'is passed on to lensd.'
link=$(test_link)
browse server "$link"

kill -STOP "$(cat "$work/lensd.pid")"
browse hanging "$link"
kill -CONT "$(cat "$work/lensd.pid")"
stop_lensd
! artisan lens:browser || fail 'lensd is stopped, and nothing is missing'
says 'lensd does not run.'
browse stopped "$link"
