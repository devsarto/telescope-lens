#!/bin/sh
# Makes a new Laravel application, installs this package as a user would, sends it real requests and reads
# the messages with the core's own parser. Then it sends errors of many sorts, and lensd itself has to make the right
# issues of them, and to find a page's request and its error in the browser by their trace. commit.sh deploys while it
# runs. jobs.sh does the same with queued jobs and scheduled tasks. Last, install.sh installs and starts Lens as a user
# would: run.sh 12 [port]. Needs Composer and Go, and the two ports after that one too.
set -eu
laravel=$1
port=${2:-58100}
here=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$here/../../../.." && pwd)
work=$(mktemp -d)
server=
lensd=
trap 'test -z "$server" || kill "$server"; test -z "$lensd" || kill "$lensd"; rm -rf "$work"' EXIT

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

for path in '/lens/normal/7?token=abc123&page=2' /lens/error /lens/view /lens/validation /lens/missing /lens/sql /lens/user /lens/exit /lens/memory /lens/mails /lens/boot /lens/invite/not-for-the-log; do
    get "$path"
done
php artisan lens-broken > /dev/null 2>&1 || true

inbox=storage/lens/inbox/inbox.ndjson
php "$here/check.php" "$inbox" || { tail -n 40 "$work/server.log"; exit 1; }
test ! -e storage/lens/inbox/dropped
"$root/sdk/php/tests/parse-with-core.sh" "$app/$inbox" 14
"$here/commit.sh" "$app" "$port"

# PHP itself must live through errors. It died about once in 20 of them, with its JIT on, as it is on GitHub's machines.
for n in $(seq 100); do
    for path in /lens/error /lens/sql /lens/issue/wrapped/77; do
        curl --silent --output /dev/null --max-time 20 "http://127.0.0.1:$port$path" || { echo "PHP did not answer $path, round $n"; tail -n 5 "$work/server.log"; exit 1; }
    done
done
echo 'ok    PHP lives after 300 errors'

# Each error twice, with another value, and all of them from one function.
rm "$inbox"
for what in $(php "$here/issues.php"); do
    get "/lens/issue/$what/77"
    get "/lens/issue/$what/1234"
done
(cd "$root/core" && go build -o "$work/lensd" ./cmd/lensd)
key=0123456789abcdef0123456789abcdef
"$work/lensd" -port 0 -http-address 127.0.0.1:0 -http-keys "$key" -http-origins "http://127.0.0.1:$port" -inbox storage/lens/inbox -db "$work/lens.sqlite" 2> "$work/lensd.log" &
lensd=$!
php "$here/issues.php" "$work/lens.sqlite" || {
    cat "$work/lensd.log"
    echo "Lines in the inbox: $(wc -l < "$inbox" 2> /dev/null || echo none)"
    tail -n 40 "$work/server.log"
    kill -0 "$server" 2> /dev/null || { code=0; wait "$server" || code=$?; server=; echo "The server of PHP ended with code $code"; }
    exit 1
}

# A page of Sentry's browser SDK: its request to the application, with the headers it adds, and then its own error.
trace=7c1d5a0e93b84f6ab2d4e6f8091a3b5c
curl --silent --output /dev/null --max-time 20 --header "sentry-trace: $trace-00f067aa0ba902b7-1" \
    --header "baggage: sentry-environment=production,sentry-release=1.4.0,sentry-public_key=$key,sentry-trace_id=$trace,sentry-sampled=true,sentry-sample_rand=0.22805934863047794,sentry-sample_rate=1" \
    "http://127.0.0.1:$port/lens/error"
address=$(sed -n 's/.*listening for messages over HTTP" address=\([^ ]*\).*/\1/p' "$work/lensd.log")
sed "s/\"trace_id\":\"[0-9a-f]*\"/\"trace_id\":\"$trace\"/g" "$root/core/internal/intake/sentry/testdata/browser-typeerror.envelope" > "$work/envelope"
curl --silent --show-error --fail --output /dev/null --max-time 20 --header "Origin: http://127.0.0.1:$port" --data-binary "@$work/envelope" \
    "http://$address/api/1/envelope/?sentry_version=7&sentry_key=$key"
php "$here/trace.php" "$work/lens.sqlite" "$trace" || { cat "$work/lensd.log"; exit 1; }

"$here/jobs.sh" "$app" "$port" "$work/lens.sqlite" || { cat "$work/lensd.log"; exit 1; }

kill "$lensd" && wait "$lensd" || true
lensd=
"$here/install.sh" "$app" "$port"
