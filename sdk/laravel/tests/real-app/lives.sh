#!/bin/sh
# PHP itself has to live through what Lens does: lives.sh folder port
# With its JIT on, as on GitHub's machines, PHP 8.2 and 8.3 once died after an error, and only while a process was new:
# one that had got past that lived on. So this starts PHP's server again and again, with a few errors for each.
set -eu
here=$(cd "$(dirname "$0")" && pwd)
app=$1
port=$2
log=$(mktemp)
server=
trap 'test -z "$server" || kill "$server" 2> /dev/null || true; rm -f "$log"' EXIT
paths='/lens/normal/7 /lens/error /lens/view /lens/validation /lens/missing /lens/sql /lens/user /lens/mails'
for what in $(php "$here/issues.php"); do paths="$paths /lens/issue/$what/77"; done

cd "$app/public"
for round in $(seq 12); do
    php -S "127.0.0.1:$port" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php > "$log" 2>&1 &
    server=$!
    curl --silent --output /dev/null --retry 50 --retry-delay 0 --retry-max-time 20 --retry-connrefused "http://127.0.0.1:$port/robots.txt"
    for path in $paths; do
        curl --silent --output /dev/null --max-time 20 "http://127.0.0.1:$port$path" || break   # it has died, which its code says too
    done
    sleep 0.1   # it dies after the answer
    kill "$server" 2> /dev/null || true
    code=0
    wait "$server" || code=$?
    server=
    test "$code" = 143 || { echo "WRONG PHP's server ended by itself with code $code, in round $round:"; tail -n 4 "$log"; exit 1; }
done
echo "ok    PHP lives, $round times"
