#!/bin/sh
# Runs in the container of run.sh, as root.
set -eu
fail() { echo "WRONG $1"; cat /tmp/out; tail -n 5 /app/storage/lens/lensd.log 2> /dev/null; exit 1; }
says() { grep -qF -- "$1" /tmp/out || fail "it does not say: $1"; }
as() { su -s /bin/sh "$1" -c "cd /app && $2" > /tmp/out 2>&1; }
within() { tries=0; until eval "$2"; do tries=$((tries + 1)); test "$tries" -lt 100 || fail "$1"; sleep 0.1; done; }
stop() { kill "$(pidof lensd)"; within 'lensd does not stop' '! pidof lensd > /dev/null'; }
new_app() { rm -rf /app; cp -r /work/app /app; chown -R "$1" /app/storage /app/bootstrap/cache /app/database; }
case "$(uname -m)" in x86_64) from=$(ls /work/dist/*-amd64) ;; *) from=$(ls /work/dist/*-arm64) ;; esac

new_app www-data:www-data
cd /app
! php artisan lens:install --no-interaction --from="$from" > /tmp/out 2>&1 || fail 'root installed in a folder of www-data'
says 'sudo -u www-data php artisan'
says 'su -s /bin/sh'
! php artisan lens:start --background > /tmp/out 2>&1 || fail 'root ran a program of www-data'
test ! -e storage/lens || fail 'root made files'
echo 'ok    root is told as which user to run it'

! as www-data "LENS_PROGRAM=/full/lensd php artisan lens:install -n --from=$from" || fail 'a full disk'
says 'is almost full'
test -z "$(ls -A /full)" || fail 'files on the full disk'
! as www-data "LENS_PROGRAM=/noexec/lensd php artisan lens:install -n --from=$from" || fail 'noexec'
says 'noexec'
test -z "$(ls -A /noexec)" || fail 'files on the disk without programs'
echo 'ok    a full disk, and one where programs cannot run'

as www-data "php -d disable_functions=proc_open,posix_kill artisan lens:install -n --from=$from" || fail 'without proc_open'
says 'proc_open is turned off'
says 'posix_kill is turned off'
as www-data 'php artisan lens:install -n' || fail 'not installed'
says 'PHP has no pcntl extension'
as www-data 'php artisan lens:start --background' || fail 'not in the background'
test ! -s /tmp/out || fail 'not silent'
! php artisan lens:user jane@example.com > /tmp/out 2>&1 || fail 'root added a user in the database of www-data'
says "sudo -u www-data php artisan lens:user 'jane@example.com'"
says 'su -s /bin/sh www-data -c'
as www-data 'echo correct horse 1 | php artisan lens:user -n jane@example.com' || fail 'no user'
says 'can log in now'
test "$(ps -o user,comm | grep -c '^www-data *lensd')" = 1 || fail 'lensd does not run'
as www-data 'php artisan lens:start --background' && test ! -s /tmp/out || fail 'the second time'
stop
as www-data 'php artisan lens:start' &
within 'not in front' 'pidof lensd > /dev/null'
ps -o args | grep -q '^php artisan lens:start' || fail 'without pcntl PHP waits'
stop
echo 'ok    without pcntl it works, in front and in the background'

# From here the web server is www-data, and another user installs. Each of them is new: groups stay with a user.
sudo() { "$@"; }
usermod() { addgroup "$3" "$2" 2> /dev/null; }   # Alpine has none
do_as_told() { eval "$(grep '^  sudo ' /tmp/out)" || fail 'the command it shows'; }
new_server() {   # user, rights of storage
    adduser -D "$1"
    test -z "$web" || kill "$web"
    new_app "$1:www-data"
    chmod -R "$2" /app/storage /app/database
    (cd /app/public && exec su -s /bin/sh www-data -c 'exec php -S 127.0.0.1:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php') > /dev/null 2>&1 &
    web=$!
    within 'no web server' 'curl --silent --output /dev/null http://127.0.0.1:8000/robots.txt'
}
request() { curl --silent --output /dev/null --max-time 20 "http://127.0.0.1:8000/lens/normal/$1"; }
stored() { php -r '$db = new PDO("sqlite:/app/storage/lens/lens.sqlite"); exit($db->query("SELECT count(*) FROM events WHERE data LIKE " . $db->quote("%/lens/normal/{$argv[1]}%"))->fetchColumn() > 0 ? 0 : 1);' "$1" 2> /dev/null; }
web=

new_server ann 775
request 1
! as ann "php artisan lens:install -n --from=$from" || fail 'installed in a folder of www-data'
do_as_told
as ann "php artisan lens:install -n --from=$from" || fail 'not installed after the command it shows'
says 'runs as www-data, which can write to the inbox.'
as ann 'php artisan lens:start --background' || fail 'not started'
request 2
within 'the requests are not in lensd' 'stored 1 && stored 2'
stop
echo 'ok    a page was recorded before the installation'

new_server dora 775   # she deploys, and lensd runs as the web server's user
as www-data "php artisan lens:install -n --from=$from" || fail 'not installed'
! as dora 'php artisan lens:install -n' || fail 'installed in a folder of www-data'
says 'If lensd is to run as www-data, run this command as that user'
as www-data 'php artisan lens:start --background' || fail 'not started'
! as dora 'php artisan lens:install -n' || fail 'installed beside the lensd of www-data'
says 'sudo -u www-data php artisan lens:install'
! grep -q chown /tmp/out || fail 'it offers a command that takes the folder from a lensd that runs'
as www-data 'php artisan lens:install -n' || fail 'not as www-data'
says 'lensd runs, as process'
stop
echo 'ok    who deploys is told to run it as the user of lensd, and does not take its folder'

new_server ben 2775   # what is made in storage gets the group www-data, and ben is not in it
as ben "php artisan lens:install -n --from=$from" || fail 'not installed'
says 'ben cannot read what it writes'
cp /tmp/out /tmp/told
as ben 'php artisan lens:start --background' || fail 'not started'
request 3
cp /tmp/told /tmp/out
do_as_told
as ben 'php artisan lens:install -n' || fail 'the second time'
says 'runs as www-data, which can write to the inbox.'
says 'The old lensd was stopped'   # it began without the new group
as ben 'php artisan lens:start --background' || fail 'not started again'
within 'the request is not in lensd' 'stored 3'
stop
echo 'ok    lensd could not read what the web server wrote, and could after the command it shows'

new_server cleo 775
chgrp cleo /app/storage
chmod o+w /app/storage/logs /app/storage/framework/*
as cleo "php artisan lens:install -n --from=$from" || fail 'not installed'
says 'runs as www-data, which cannot use'
do_as_told
as cleo 'php artisan lens:install -n' || fail 'the second time'
says 'runs as www-data, which can write to the inbox.'
! su -s /bin/sh www-data -c 'test -w /app/storage/lens' || fail 'the web server can replace the program'
echo 'ok    the web server gets the inbox, and not the folder of the program'

kill "$web"
within 'the web server does not stop' '! pgrep -f 127.0.0.1:8000 > /dev/null'
php -r 'cli_set_process_title("php-fpm: master process"); sleep(60);' &
sleep 1
as cleo 'php artisan lens:install -n' || fail 'without a web server'
says 'No PHP that answers web requests was seen'
echo 'ok    the first process of PHP-FPM, which is root, is not taken for the web server'
