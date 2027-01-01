#!/bin/sh
# Installs lensd in the application run.sh made, from a server on this computer, and starts, updates and removes it.
# install.sh folder port. The application answers on that port; the next one is for the downloads.
set -eu
app=$1
port=$2
root=$(cd "$(dirname "$0")/../../../.." && pwd)
work=$(mktemp -d)
downloads=
trap 'test -z "$downloads" || kill "$downloads"; rm -rf "$app/storage/lens" "$work"' EXIT   # without its files lensd stops
cd "$app"
lens="$app/storage/lens"

fail() { echo "WRONG $1"; cat "$work/out" "$lens/lensd.log" 2> /dev/null; exit 1; }
artisan() { php artisan "$@" > "$work/out" 2>&1; }
says() { grep -qF -- "$1" "$work/out" || fail "it does not say: $1"; }
lensd() { for exe in /proc/[0-9]*/exe; do case "$(readlink "$exe" 2> /dev/null)" in "$lens/lensd"*) basename "$(dirname "$exe")" ;; esac; done; }
within() { tries=0; until eval "$2"; do tries=$((tries + 1)); test "$tries" -lt 100 || fail "$1"; sleep 0.1; done; }
stored() { php -r '$db = new PDO("sqlite:" . $argv[1]); exit($db->query("SELECT count(*) FROM events WHERE data LIKE " . $db->quote("%{$argv[2]}%"))->fetchColumn() > 0 ? 0 : 1);' "$lens/lens.sqlite" "$1" 2> /dev/null; }
request() { curl --silent --output /dev/null --max-time 20 "http://127.0.0.1:$port/lens/normal/$1"; within "request $1 is not in lensd" "stored /lens/normal/$1"; echo "ok    $2"; }

# The package has the sums of the last release. This application gets those of what is built here.
"$root/release/build.sh" "$work/dist" > /dev/null
cp "$work/dist/lensd.sums" "$app/vendor/devsarto/telescope-lens/sdk/laravel/lensd.sums"
php -S "127.0.0.1:$((port + 1))" -t "$work/dist" > /dev/null 2>&1 &
downloads=$!
case "$(uname -m)" in x86_64) file=$(basename "$work"/dist/*amd64) ;; *) file=$(basename "$work"/dist/*arm64) ;; esac
from="http://127.0.0.1:$((port + 1))/$file"
within 'the server for the downloads does not run' "curl --silent --head --fail --output /dev/null $from"
rm -rf "$lens"
echo 'LENS_PORT=0' >> .env

! artisan lens:start || fail 'it started without a program'
says 'Run: php artisan lens:install'
artisan lens:install --no-interaction --from="$from" || fail 'not installed'
says 'its SHA-256 sum is right'
says 'php runs as'   # the server of this application was found
test "$(ls -A "$lens" | tr '\n' ' ')" = '.gitignore inbox lensd ' || fail 'other files'
before=$(stat -c '%i %y' "$lens/lensd")
artisan lens:install --no-interaction || fail 'not twice'
test "$(stat -c '%i %y' "$lens/lensd")" = "$before" || fail 'the second time changed the program'
echo 'ok    installed, and the second time nothing changed'

php artisan lens:start > "$work/start.log" 2>&1 &
started=$!
within 'lens:start does not run' 'test -n "$(lensd)"'
test "$(lensd)" = "$started" || fail 'PHP is still there beside lensd'
request 1001 'lens:start became lensd, which has the request'
! artisan lens:start || fail 'a second one runs'
artisan lens:start --background && test ! -s "$work/out" || fail 'not silent'
test "$(lensd)" = "$started" || fail 'two run'
kill "$started" && wait "$started" || fail 'it did not stop well'

# As a server does it, every minute.
echo "\\Illuminate\\Support\\Facades\\Schedule::command('lens:start --background')->everyMinute()->evenInMaintenanceMode();" >> routes/console.php
artisan schedule:run
within 'the scheduler did not start it' 'test -n "$(lensd)"'
first=$(lensd)
artisan schedule:run
test "$(lensd)" = "$first" || fail 'the scheduler started another'
request 1002 'the scheduler started lensd, once'

# An older version is there and runs, and a deploy brings this one.
kill "$first"
within 'it did not stop' 'test -z "$(lensd)"'
(cd "$root/core" && CGO_ENABLED=0 go build -ldflags '-X main.version=1.9.9' -o "$work/old" ./cmd/lensd)
cp "$work/old" "$lens/old" && mv "$lens/old" "$lens/lensd"
artisan lens:start --background || fail 'the old one does not start'
old=$(lensd)
(while php artisan schedule:run > /dev/null 2>&1; do sleep 1; done) &   # quicker than a real minute
scheduler=$!
code=0; artisan lens:install --no-interaction --from="$from" || code=$?
kill "$scheduler"
test "$code" = 0 || fail 'the update'
says 'lensd was restarted'
new=$(lensd)
test -n "$new" && test "$new" != "$old" || fail 'the old one still runs'
grep -q 'version=1.9.9' "$lens/lensd.log" && test "$("$lens/lensd" -version)" != 'lensd 1.9.9' || fail 'versions'
request 1003 'an update while it ran: the new one took over'

echo 'LENS_KEEP_HOURS=24' >> .env
artisan lens:install --no-interaction && says 'The old lensd was stopped' || fail 'other settings'
artisan schedule:run
within 'not with the new setting' 'grep -qa 24h "/proc/$(lensd)/cmdline"'
echo 'ok    a changed setting restarts it'

rm -r "$lens"
within 'it still runs' 'test -z "$(lensd)"'
test ! -e "$lens" || fail 'it made its files again'
echo 'ok    it stops when its files are deleted'
