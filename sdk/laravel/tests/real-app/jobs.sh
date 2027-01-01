#!/bin/sh
# Real workers and a real scheduler: jobs that work, fail, are tried again, take too long and are killed, and scheduled
# tasks. run.sh calls it while the application and lensd run: jobs.sh folder port lens.sqlite
set -eu
app=$1
port=$2
database=$3
here=$(cd "$(dirname "$0")" && pwd)
worker=
trap 'test -z "$worker" || kill "$worker" 2> /dev/null || true' EXIT
cd "$app"
export DB_QUEUE_RETRY_AFTER=2   # a job whose worker was killed is given out again after 2 seconds, not 90

cp routes/console.php storage/console-before.php
cat >> routes/console.php <<'PHP'
Artisan::command('lens-good {--slow}', function () { Illuminate\Support\Facades\DB::table('users')->count(); });
Schedule::command('lens-good');
Schedule::command('lens-good --slow')->runInBackground();
Schedule::command('lens-broken');
Artisan::command('lens-exits', fn () => exit(1));
Artisan::command('lens-returns', fn (): int => 1);
Artisan::command('lens-killed', fn () => posix_kill(getmypid(), 9));
Artisan::command('lens-unseen', fn () => throw new RuntimeException('an ignored command broke'));
foreach (['lens-exits', 'lens-returns', 'lens-killed', 'lens-unseen'] as $command) { Schedule::command($command); }
Schedule::call(function () { App\LensTask::dispatch('from-cron'); })->name('a closure');
Schedule::call(fn () => null)->name('never')->when(false);
PHP
sed -i 's/^use Illuminate\\Support\\Facades\\Artisan;/&\nuse Illuminate\\Support\\Facades\\Schedule;/' routes/console.php

left() { php -r '$db = new PDO("sqlite:database/database.sqlite"); echo $db->query("SELECT count(*) FROM jobs")->fetchColumn();'; }
until_empty() { tries=0; until test "$(left)" = 0; do "$@"; tries=$((tries + 1)); test "$tries" -lt 60 || { echo "Jobs are left"; exit 1; }; sleep 0.5; done; }
get() { curl --silent --output /dev/null --max-time 20 "http://127.0.0.1:$port/lens/job/$1"; }

# One worker that goes on and on, until it is told to stop. It begins after the requests: the queue is in SQLite, and
# when a request writes at the same moment the worker gets "database is locked", which is then one failure more.
for what in done flaky fails gives-up sync after; do
    get "$what"
done
php artisan queue:work --sleep=0.1 > storage/worker.log 2>&1 &
worker=$!
until_empty true
php artisan queue:restart > /dev/null
wait "$worker"
worker=

LENS_IGNORE_COMMANDS=lens-unseen php artisan schedule:run > /dev/null
# These end their worker, so each time another one goes on.
for what in slow memory killed exit; do
    get "$what"
done
until_empty sh -c 'php artisan queue:work --stop-when-empty --sleep=0 >> storage/worker.log 2>&1 || true'

cp storage/console-before.php routes/console.php   # install.sh has a scheduler too
php "$here/jobs.php" "$database" || { cat storage/worker.log; exit 1; }
