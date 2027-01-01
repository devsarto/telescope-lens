#!/bin/sh
# Installs lensd in the application run.sh made, from a server on this computer, and starts, updates and removes it.
# It adds a person, who logs in to the dashboard and sees an error of the application.
# install.sh folder port. The application answers on that port; the next one is for the downloads, then the dashboard.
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
only_own_files() {   # past input, output and errors, which are for whoever starts it
    for file in /proc/"$(lensd)"/fd/*; do
        case "${file##*/}:$(readlink "$file")" in
            [012]:* | *:"$lens"/* | *:socket:* | *:anon_inode:* | *:/sys/fs/cgroup/*) ;;
            *) ls -l "$(dirname "$file")"; fail "$1: lensd has a file open that is not its own" ;;
        esac
    done
}
user() { printf '%s\n' "$1" | artisan lens:user jane@example.com --no-interaction; }
login() { curl --silent --output "$work/page" --max-time 20 --location --cookie-jar "$work/cookies" --cookie "$work/cookies" --data-urlencode email=jane@example.com --data-urlencode "password=$1" "http://$dashboard/login"; }
issues() { curl --silent --output "$work/page" --max-time 20 --cookie "$work/cookies" "http://$dashboard/issues"; grep -q "$1" "$work/page"; }
asks() {   # as an assistant does. Only the answer is on the output
    meta='"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}'
    printf '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"%s","arguments":%s,%s}}\n' "$1" "$2" "$meta" | php artisan lens:mcp > "$work/out" 2> "$work/errors" || fail "lens:mcp: $(cat "$work/errors")"
    grep -q '^{"jsonrpc":"2.0","id":1,"result":' "$work/out" && test "$(wc -l < "$work/out")" = 1 || fail 'the output is not one answer'
}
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
dashboard="127.0.0.1:$((port + 2))"
printf 'LENS_PORT=0\nLENS_WEB_ADDRESS=%s\n' "$dashboard" >> .env

! artisan lens:start || fail 'it started without a program'
says 'Run: php artisan lens:install'
! user 'correct horse 1' || fail 'a user without a program'
says 'Run: php artisan lens:install'
artisan lens:install --no-interaction --from="$from" || fail 'not installed'
says 'its SHA-256 sum is right'
says "The dashboard, while lensd runs: http://$dashboard"
says 'php artisan lens:user you@example.com'
says "Errors are stored with the Git commit of the application: $(git rev-parse HEAD)"   # commit.sh made it
says 'php runs as'   # the server of this application was found
test "$(ls -A "$lens" | tr '\n' ' ')" = '.gitignore inbox lensd ' || fail 'other files'
before=$(stat -c '%i %y' "$lens/lensd")
artisan lens:install --no-interaction || fail 'not twice'
test "$(stat -c '%i %y' "$lens/lensd")" = "$before" || fail 'the second time changed the program'
echo 'ok    installed, and the second time nothing changed'

# Before lensd ever ran: there is no database yet.
! user short || fail 'a short password'
says 'the password must have 10 characters or more'
user 'correct horse 1' || fail 'no user'
says 'jane@example.com can log in now.'
test "$(stat -c '%a %u' "$lens/lens.sqlite")" = "600 $(id -u)" || fail 'others can read the database'

php artisan lens:start > "$work/start.log" 2>&1 &
started=$!
within 'lens:start does not run' 'test -n "$(lensd)"'
test "$(lensd)" = "$started" || fail 'PHP is still there beside lensd'
grep -qF "The dashboard: http://$dashboard" "$work/start.log" || fail 'lens:start does not say where the dashboard is'
only_own_files 'lens:start'
artisan lens:install --no-interaction && says 'lensd runs, as process' && says "The dashboard, while lensd runs: http://$dashboard" || fail 'its own port counts as taken'
request 1001 'lens:start became lensd, which has the request'

curl --silent --output /dev/null --max-time 20 "http://127.0.0.1:$port/lens/error"
login 'correct horse 1'
within 'the error is not on the dashboard' "issues 'it broke'"
user 'another horse 2' || fail 'another password'
says 'The password was changed.'
! issues 'it broke' || fail 'still logged in after another password'
login 'another horse 2'
issues 'it broke' || fail 'the new password'
# Whitehorse is a time zone in lensd.
! grep -rq '[^e]horse' storage/logs "$lens" || fail 'the password is in a file'
curl --silent --output "$work/page" --max-time 20 --cookie "$work/cookies" "http://$dashboard$(sed -n 's/.*href="\(\/issues\/[0-9]*\)".*/\1/p' "$work/page" | head -n 1)"
grep -qF "title=\"$(git rev-parse HEAD)\"" "$work/page" || fail 'the error does not show its commit'
echo 'ok    a user was added before the first start, logs in and sees the error of the application'

asks list_issues '{"text":"it broke"}'
says 'it broke'
asks get_issue "{\"id\":$(sed -n 's/.*#\([0-9]*\) «.*/\1/p' "$work/out")}"
says "Commit that ran: $(git rev-parse HEAD)."
says "«routes/web.php»:$(grep -n 'it broke' routes/web.php | head -n 1 | cut -d: -f1) in"
echo 'ok    an assistant gets the error, the place in the code and the commit'

# Two deploys: the second one has the culprit. Then what the assistant is told is run as it is.
commit() { git add app routes composer.lock && git -c "user.name=$1" -c user.email=x@example.com commit --quiet --message "$2" && git rev-parse HEAD; }
price() { printf '<?php\n\nnamespace App;\n\nclass LensPrice\n{\n    public static function of(int $total, int $count): int\n    {\n        %s\n    }\n}\n' "$1" > app/LensPrice.php; sleep 3; }   # opcache looks at a file again after 2 seconds
printf "\nRoute::get('/lens/price/{count}', fn (int \$count) => App\\\\LensPrice::of(10, \$count));\n" >> routes/web.php
price 'return $count === 0 ? 0 : intdiv($total, $count);'
good=$(commit Ann 'The price of one')
curl --silent --output /dev/null --fail --max-time 20 "http://127.0.0.1:$port/lens/price/0" || fail 'the first deploy'
within 'the first deploy is not in lensd' "stored $good"
price 'return intdiv($total, $count);'
bad=$(commit Bob 'A shorter price')
curl --silent --output /dev/null --max-time 20 "http://127.0.0.1:$port/lens/price/0"
within 'the second deploy is not in lensd' "stored $bad"
asks list_issues '{"text":"DivisionByZeroError"}'
asks find_commit "{\"issue\":$(sed -n 's/.*#\([0-9]*\) «.*/\1/p' "$work/out")}"
php -r 'echo json_decode(file_get_contents($argv[1]))->result->content[0]->text;' "$work/out" > "$work/answer"
cat "$work/answer"
grep -qF "with commit $bad" "$work/answer" && grep -qF "The version before it there was commit $good" "$work/answer" || fail 'not the two deploys'
sed -n 's/^   \$ //p' "$work/answer" > "$work/commands"
sh "$work/commands" > "$work/out" 2>&1 || true   # the last one finds no changed dependency, and public/ was not committed
says "$(git rev-parse --short "$bad") (Bob"
says '-        return $count === 0 ? 0 : intdiv($total, $count);'
says "> $(git rev-parse --short "$bad") Bob"
echo 'ok    after two deploys an assistant gets the commands that find the commit, its author and the line before'

! artisan lens:start || fail 'a second one runs'
artisan lens:start --background && test ! -s "$work/out" || fail 'not silent'
test "$(lensd)" = "$started" || fail 'two run'
kill "$started" && wait "$started" || fail 'it did not stop well'
asks list_issues '{"text":"it broke"}'
says 'it broke'

# As a deploy script that reads the output: it ends although lensd runs on.
php artisan lens:start --background 2>&1 | timeout 10 cat > "$work/out" || fail 'its output does not end'
test -n "$(lensd)" || fail 'not in the background'
only_own_files 'lens:start --background'
kill "$(lensd)"
within 'it did not stop' 'test -z "$(lensd)"'
echo 'ok    started in the background, lensd keeps nothing open of what started it'

# As a server does it, every minute.
echo "\\Illuminate\\Support\\Facades\\Schedule::command('lens:start --background')->everyMinute()->evenInMaintenanceMode();" >> routes/console.php
artisan schedule:run
within 'the scheduler did not start it' 'test -n "$(lensd)"'
only_own_files 'the scheduler'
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

sed -i "s/^LENS_WEB_ADDRESS=.*/LENS_WEB_ADDRESS=127.0.0.1:$((port + 1))/" .env   # the server for the downloads has it
echo 'LENS_WEB_URL=https://lens.example.com' >> .env
artisan lens:install --no-interaction && says 'Address already in use' || fail 'the port of the dashboard is taken'
! (export LENS_WEB_URL=https://host:abc; artisan lens:install --no-interaction) && says 'LENS_WEB_URL is' || fail 'an address that lensd does not take'
artisan lens:start --background && says 'Address already in use' || fail 'started with a port that is taken'
artisan lens:install --no-interaction && says 'lensd runs, as process' || fail 'it does not run without its dashboard'
says 'another program uses that port'
echo 'ok    a taken port is told before lensd runs and while it runs, and lensd takes the address for alerts'

sed -i 's/^LENS_WEB_ADDRESS=.*/LENS_WEB_ADDRESS=off/' .env
artisan lens:install --no-interaction && says 'The old lensd was stopped' || fail 'the dashboard off'
artisan schedule:run
within 'it did not start without a dashboard' 'test -n "$(lensd)"'
artisan lens:install --no-interaction && says 'lensd runs, as process' || fail 'it is not seen as current'
! curl --silent --output /dev/null --max-time 5 "http://$dashboard/login" || fail 'the dashboard is still there'
echo 'ok    the dashboard can be turned off'

rm -r "$lens"
within 'it still runs' 'test -z "$(lensd)"'
test ! -e "$lens" || fail 'it made its files again'
echo 'ok    it stops when its files are deleted'
