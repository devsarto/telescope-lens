#!/bin/sh
# Runs in the container of run.sh, as root.
set -eu
fail() { echo "WRONG $1"; cat /tmp/out; exit 1; }
says() { grep -qF -- "$1" /tmp/out || fail "it does not say: $1"; }
as_web() { su -s /bin/sh www-data -c "cd /app && $1" > /tmp/out 2>&1; }

cp -r /work/app /app && chown -R www-data:www-data /app/storage /app/bootstrap/cache
from=$(ls /work/dist/lensd-*-linux-"$(test "$(uname -m)" = x86_64 && echo amd64 || echo arm64)")
cd /app

! php artisan lens:install --no-interaction --from="$from" > /tmp/out 2>&1 || fail 'root installed in a folder of www-data'
says 'sudo -u www-data php artisan'
says 'su -s /bin/sh'
! php artisan lens:start --background > /tmp/out 2>&1 || fail 'root ran a program of www-data'
test ! -e storage/lens || fail 'root made files'
echo 'ok    root is told as which user to run it'

! as_web "LENS_PROGRAM=/full/lensd php artisan lens:install -n --from=$from" || fail 'a full disk'
says 'is almost full'
test -z "$(ls -A /full)" || fail 'files on the full disk'
! as_web "LENS_PROGRAM=/noexec/lensd php artisan lens:install -n --from=$from" || fail 'noexec'
says 'noexec'
test -z "$(ls -A /noexec)" || fail 'files on the disk without programs'
echo 'ok    a full disk, and one where programs cannot run'

! as_web "$(command -v setarch || echo linux32) $(command -v setarch > /dev/null && echo linux32) php artisan lens:install -n" || fail 'a 32-bit computer'
says 'only on Linux, x86-64 or ARM64'
says 'still records'
echo 'ok    another kind of computer'

as_web "php -d disable_functions=proc_open,posix_kill artisan lens:install -n --from=$from" || fail 'without proc_open'
says 'proc_open is turned off'
says 'posix_kill is turned off'
as_web "php artisan lens:install -n" || fail 'not installed'
says 'PHP has no pcntl extension'
as_web 'php artisan lens:start --background' || fail 'not in the background'
test ! -s /tmp/out || fail 'not silent'
test "$(ps -o user,comm | grep -c '^www-data *lensd')" = 1 || fail 'lensd does not run'
as_web 'php artisan lens:start --background' && test ! -s /tmp/out || fail 'the second time'
kill "$(pidof lensd)"
until ! pidof lensd > /dev/null; do sleep 0.1; done
su -s /bin/sh www-data -c 'cd /app && php artisan lens:start' > /tmp/out 2>&1 &
until pidof lensd > /dev/null; do sleep 0.1; done
ps -o args | grep -q '^php artisan lens:start' || fail 'without pcntl PHP waits'
echo 'ok    without pcntl it works, in front and in the background'
