#!/bin/sh
# Makes a new Laravel application, installs this package as a user would, sends it real requests and reads
# the messages with the core's own parser: run.sh 12 [port]. Needs Composer and Go.
set -eu
laravel=$1
port=${2:-58100}
here=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$here/../../../.." && pwd)
work=$(mktemp -d)
server=
trap 'test -z "$server" || kill "$server"; rm -rf "$work"' EXIT

app="$work/app"
"$here/make.sh" "$laravel" "$app"
cd "$app/public"
echo "$work" > only-here.txt   # another program on this port cannot answer with it
php -S "127.0.0.1:$port" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php > "$work/server.log" 2>&1 &
server=$!
cd ..
tries=0
until test "$(curl --silent --max-time 2 "http://127.0.0.1:$port/only-here.txt")" = "$work"; do
    tries=$((tries + 1))
    if test "$tries" -ge 50 || ! kill -0 "$server" 2> /dev/null; then
        echo "The server does not run on port $port:"
        cat "$work/server.log"
        server=
        exit 1
    fi
    sleep 0.2
done
get() { curl --silent --output "$work/page" --max-time 20 --header 'Accept: application/json' --header 'traceparent: 00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01' "http://127.0.0.1:$port$1" || true; }

# A configuration that was cached before the package was there: nothing of it may break.
cp storage/config-before-the-install.php bootstrap/cache/config.php
php artisan package:discover > /dev/null
get /lens/old-cache
php artisan config:clear > /dev/null

for path in '/lens/normal/7?token=abc123&page=2' /lens/error /lens/view /lens/validation /lens/missing /lens/sql /lens/user /lens/exit /lens/memory /lens/boot /lens/invite/not-for-the-log; do
    get "$path"
done
php artisan lens-broken > /dev/null 2>&1 || true

inbox=storage/lens/inbox/inbox.ndjson
php "$here/check.php" "$inbox" || { tail -n 40 "$work/server.log"; exit 1; }
test ! -e storage/lens/inbox/dropped
"$root/sdk/php/tests/parse-with-core.sh" "$app/$inbox" 13
