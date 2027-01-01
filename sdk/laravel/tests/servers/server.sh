#!/bin/sh
# Runs in the container of run.sh, as root. It does only what lens:install says, with the texts it shows.
set -eu
fail() { echo "WRONG $1"; cat /tmp/out; systemctl --no-pager status lens-shop 2>&1 | tail -n 20; tail -n 20 /var/log/lens-shop.log 2> /dev/null; exit 1; }
says() { grep -qF -- "$1" /tmp/out || fail "it does not say: $1"; }
within() { tries=0; until eval "$2"; do tries=$((tries + 1)); test "$tries" -lt 150 || fail "$1"; sleep 0.1; done; }
deploy() { runuser -l deploy -c "cd /srv/shop/current && $1" > /tmp/out 2>&1; }
lensd() { pgrep -x lensd || true; }
runs() { test -n "$(lensd)" && test "$(ps -o user= -p "$(lensd)")" = deploy; }
between() { awk -v from="$1" -v to="$2" 'index($0, from) == 1 { on = 1 } index($0, to) == 1 { on = 0 } on' /tmp/out; }
request() {
    REQUEST_METHOD=GET REQUEST_URI="/lens/normal/$1" SCRIPT_NAME=/index.php SCRIPT_FILENAME=/srv/shop/current/public/index.php \
        SERVER_NAME=shop SERVER_PORT=80 SERVER_PROTOCOL=HTTP/1.1 HTTP_HOST=shop HTTP_ACCEPT=application/json \
        cgi-fcgi -bind -connect /run/php/php8.4-fpm.sock > /tmp/page 2>&1 || true
}
stored() { php -r '$db = new PDO("sqlite:/srv/shop/shared/storage/lens/lens.sqlite"); exit($db->query("SELECT count(*) FROM events WHERE data LIKE " . $db->quote("%/lens/normal/{$argv[1]}%"))->fetchColumn() > 0 ? 0 : 1);' "$1" 2> /dev/null; }
records() { request "$1"; within "request $1 is not in lensd" "stored $1"; }

within 'systemd does not run' 'systemctl is-active --quiet php8.4-fpm'
useradd --create-home --shell /bin/bash deploy
mkdir -p /srv/shop/releases /srv/shop/shared
cp -r /work/app /srv/shop/releases/1
mv /srv/shop/releases/1/storage /srv/shop/shared/storage
ln -s ../../shared/storage /srv/shop/releases/1/storage
ln -s releases/1 /srv/shop/current
chown -hR deploy:deploy /srv/shop
chown -R www-data /srv/shop/shared/storage/framework /srv/shop/shared/storage/logs
from=$(ls /work/dist/lensd-*-linux-"$(test "$(uname -m)" = x86_64 && echo amd64 || echo arm64)")

# storage belongs to deploy alone, and the web server is www-data.
deploy "php artisan lens:install -n --from=$from" || fail 'not installed'
says 'runs as www-data, which cannot use'
sh -c "$(sed -n 's/^ *\(sudo usermod\)/\1/p' /tmp/out)" || fail 'the command it shows'
deploy 'php artisan lens:install -n' || fail 'the second time'
says 'runs as www-data, which can write to the inbox'
echo 'ok    the web server could not write, and could after the command it shows'

# An older version first, for the update below.
cp /work/dist/old /srv/shop/shared/storage/lens/lensd
deploy 'php artisan lens:install -n --start-with=systemd --from=/not/there' && fail 'an old one is right' || true
deploy "php artisan lens:install -n --start-with=systemd --from=$from" || fail 'the text'
says 'WorkingDirectory=/srv/shop/current'
between '[Unit]' 'Then run:' > /etc/systemd/system/lens-shop.service
cp /work/dist/old /srv/shop/shared/storage/lens/old && mv /srv/shop/shared/storage/lens/old /srv/shop/shared/storage/lens/lensd
sh -c "$(between 'sudo systemctl daemon-reload' 'systemctl status')" 2> /dev/null
within 'systemd does not start it' runs
sleep 1
runs || fail 'it does not go on'
test -z "$(pgrep -f 'artisan lens:start')" || fail 'PHP is still there'
records 1
old=$(lensd)
kill -9 "$old"
within 'systemd does not start it again' 'runs && test "$(lensd)" != "$old"'
echo 'ok    systemd runs it as deploy, and starts it again'

old=$(lensd)
cp -r /srv/shop/releases/1 /srv/shop/releases/2 && chown -hR deploy:deploy /srv/shop/releases/2
ln -sfn releases/2 /srv/shop/current
deploy "php artisan lens:install --no-interaction --from=$from" || fail 'the update'
says 'lensd was restarted'
runs && test "$(lensd)" != "$old" || fail 'the old one still runs'
now=$(lensd)
rm -r /srv/shop/releases/1
sleep 2
systemctl restart php8.4-fpm
records 2
test "$(lensd)" = "$now" || fail 'it stopped with the old release'
echo 'ok    a deploy: one command, as deploy, and systemd runs the new one'

systemctl disable --now --quiet lens-shop
test -z "$(lensd)" || fail 'systemd does not stop it'
deploy 'php artisan lens:install -n --start-with=supervisor' || fail 'the text for Supervisor'
between '[program:' 'Then run:' > /etc/supervisor/conf.d/lens-shop.conf
systemctl start supervisor
within 'Supervisor does not start it' runs
records 3
old=$(lensd)
kill "$old"
within 'Supervisor does not start it again' 'runs && test "$(lensd)" != "$old"'
sed -i 's/ artisan lens/ -d disable_functions=pcntl_exec artisan lens/' /etc/supervisor/conf.d/lens-shop.conf
supervisorctl update > /dev/null
within 'not without pcntl' 'runs && test -n "$(pgrep -f "artisan lens:start")"'
supervisorctl stop lens-shop > /dev/null
within 'it stays without PHP' 'test -z "$(lensd)"'
echo 'ok    Supervisor runs it, also without pcntl'
