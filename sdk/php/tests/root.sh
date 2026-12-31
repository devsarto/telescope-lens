#!/bin/sh
# Root writes as root only where nobody else can change anything, elsewhere as the owner of the folder, and nothing when it
# cannot switch. And what happens when it is interrupted while it is somebody else. Needs Docker.
set -eu
here=$(cd "$(dirname "$0")" && pwd)

# Where root cannot switch. www-data has the number 33 or 82 or does not exist: the number is enough.
cannot_switch='
    mkdir -p /app/storage /own/storage /releases/1/storage /safe/inbox && chown 82:82 /app/storage
    put() { $php /tests/put.php "$@"; }

    test "$(put /app/storage/lens/inbox 2 2>&1 | grep -c "Lens writes nothing: .* another user can change /app/storage\.")" = 1
    test "$(put /app/storage/lens/inbox 2 2> /dev/null)" = 0
    test -z "$(ls -A /app/storage)"
    ln -s /safe /app/storage/lens && chown -h 82:82 /app/storage/lens
    test "$(put /app/storage/lens/inbox 1 2> /dev/null)" = 0
    test -z "$(ls -A /safe/inbox)"
    test "$(put /tmp/lens/inbox 1 2> /dev/null)" = 0 && test ! -e /tmp/lens
    test "$(put /tmp/lens/inbox 1 2>&1 | grep -c "or use a folder outside /tmp$")" = 1
    # A link of root into a folder of somebody else.
    ln -s /app/storage /own/link && test "$(put /own/link/new/inbox 1 2> /dev/null)" = 0 && test ! -e /app/storage/new

    test "$(put /own/storage/lens/inbox 2 2>&1)" = 2
    ln -s releases/1 /current && test "$(put /current/storage/lens/inbox 1 2>&1)" = 1
    test "$(stat -c %u:%a /own/storage/lens /own/storage/lens/inbox /releases/1/storage/lens/inbox | tr "\n" " ")" = "0:700 0:700 0:700 "
    echo "ok: $what"
'
run() { docker run --rm -v "$here/../src:/src:ro" -v "$here:/tests:ro" "$@"; }

run php:8.4-zts-alpine sh -euc "what=threads php=php; $cannot_switch"
run --cap-drop SETUID --cap-drop SETGID php:8.4-cli-alpine sh -euc "what='no right to switch' php=php; $cannot_switch"
run --cap-drop SETUID php:8.4-cli-alpine sh -euc "what='no right to switch the user' php=php; $cannot_switch"
run alpine:3.22 sh -euc "
    apk add --quiet php84
    what='no posix' php=php84; $cannot_switch
    adduser -D web
    rm -rf /own/storage
    chown web /own
    test \"\$(su web -c 'php84 /tests/put.php /own/storage/lens/inbox 1 2>&1')\" = 1
    echo 'ok: no posix, and not root'

    apk add --quiet php84-posix php84-pcntl
    rm /app/storage/lens
    php84 /tests/interrupted.php /app/storage/lens/inbox
"
