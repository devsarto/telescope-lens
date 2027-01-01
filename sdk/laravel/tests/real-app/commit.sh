#!/bin/sh
# Deploys into the folder of a running application: each message has to name the commit that its process started with.
# run.sh calls it before lensd runs: commit.sh folder port
set -eu
app=$1
port=$2
worker=
trap 'test -z "$worker" || kill "$worker" 2> /dev/null || true' EXIT
cd "$app"
inbox=storage/lens/inbox/inbox.ndjson

# Without the settings and the repository of whoever runs this.
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_SYSTEM=/dev/null
commit() { git -c user.name=x -c user.email=x@example.com commit --quiet --allow-empty --message "$1" && git rev-parse HEAD; }
last() { php -r '$m = json_decode(array_slice(file($argv[1], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), -1)[0], true); echo $m["kind"], " ", $m["app"]["release"] ?? "none", " ", $m["app"]["commit"] ?? "none";' "$inbox"; }
same() { test "$2" = "$3" || { echo "WRONG $1: $3, not $2"; exit 1; }; echo "ok    $1"; }
get() { curl --silent --output /dev/null --max-time 20 "http://127.0.0.1:$port$1"; }
runs() { get /lens/job/done; tries=0; until test "$(grep -c '"kind":"job"' "$inbox")" -gt "$1"; do tries=$((tries + 1)); test "$tries" -lt 100 || { echo 'The job did not run'; exit 1; }; sleep 0.1; done; }

get /lens/normal/1
same 'no commit, no release' 'request none none' "$(last)"

git init --quiet -b main .
first=$(commit first)
php artisan config:cache > /dev/null
get /lens/normal/1
same 'a page has the commit' "request $first none" "$(last)"
php artisan queue:work --sleep=0.1 > /dev/null 2>&1 &
worker=$!
runs 0
same 'a worker has the commit' "job $first none" "$(last)"

second=$(commit second)
git pack-refs --all
get /lens/normal/1
same 'after a deploy a page has the new one, also with a cached configuration' "request $second none" "$(last)"
runs 1
same 'the worker still runs the old code, and says so' "job $first none" "$(last)"
kill "$worker" && wait "$worker" || true
php artisan queue:work --sleep=0.1 > /dev/null 2>&1 &
worker=$!
runs 2
same 'a new worker has the new one' "job $second none" "$(last)"
kill "$worker" && wait "$worker" || true
worker=

LENS_RELEASE=1.4.0 php artisan config:cache > /dev/null
sleep 3   # opcache looks at the cached configuration again after 2 seconds
get /lens/normal/1
same 'a name for the version, and the commit beside it' "request 1.4.0 $second" "$(last)"
php artisan config:clear > /dev/null
