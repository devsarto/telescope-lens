#!/bin/sh
# Several users write to one inbox: root (cron, a container), the user who deploys and the web server. Needs Docker.
set -eu
root=$(cd "$(dirname "$0")/../../.." && pwd)
docker run --rm -v "$root/sdk/php/src:/src:ro" php:8.4-cli-alpine sh -euc '
    cat > /put.php <<"PHP"
<?php
require "/src/Inbox.php";
exit((new Lens\Inbox($argv[1]))->put($argv[2], $argv[2] === "e") ? 0 : 1);
PHP
    mkdir -p /app/storage && chown www-data:www-data /app/storage
    web() { su -s /bin/sh www-data -c "php /put.php /app/storage/lens/inbox $1"; }

    php /put.php /app/storage/lens/inbox root       # makes both folders and the file
    web web
    rm /app/storage/lens/inbox/inbox.ndjson         # as the core does
    web web && php /put.php /app/storage/lens/inbox root && web web
    rm /app/storage/lens/inbox/inbox.ndjson
    php /put.php /app/storage/lens/inbox root       # makes only the file
    web web
    test "$(grep -c . /app/storage/lens/inbox/inbox.ndjson)" = 2
    test "$(find /app/storage ! -user www-data | wc -l)" = 0
    test "$(stat -c %a /app/storage/lens /app/storage/lens/inbox /app/storage/lens/inbox/inbox.ndjson | tr "\n" " ")" = "700 700 600 "

    # A link in place of the file is not given away.
    rm /app/storage/lens/inbox/inbox.ndjson && touch /secret
    su -s /bin/sh www-data -c "ln -s /secret /app/storage/lens/inbox/inbox.ndjson"
    php /put.php /app/storage/lens/inbox root
    test "$(stat -c %U /secret)" = root
    echo "Root and the web server share the inbox."

    # Two ordinary users, and a storage folder their group can write to. The first to write makes everything.
    adduser -D deploy && addgroup deploy www-data && adduser -D other
    put() { su -s /bin/sh "$1" -c "umask 022; php /put.php $2 $1"; }
    for first in deploy www-data; do
        second=$(test $first = deploy && echo www-data || echo deploy)
        mkdir -p /$first/storage && chown deploy:www-data /$first/storage && chmod 775 /$first/storage
        put $first /$first/storage/lens/inbox && put $second /$first/storage/lens/inbox
        rm /$first/storage/lens/inbox/inbox.ndjson
        put $second /$first/storage/lens/inbox && put $first /$first/storage/lens/inbox
        test "$(grep -c . /$first/storage/lens/inbox/inbox.ndjson)" = 2
        test "$(stat -c %a:%G /$first/storage/lens /$first/storage/lens/inbox /$first/storage/lens/inbox/inbox.ndjson | tr "\n" " ")" = "770:www-data 770:www-data 660:www-data "
        ! put other /$first/storage/lens/inbox
    done
    # The group cannot write to storage: it cannot read the inbox either.
    mkdir -p /own/storage && chown deploy:www-data /own/storage && chmod 755 /own/storage
    put deploy /own/storage/lens/inbox && ! put www-data /own/storage/lens/inbox
    test "$(stat -c %a /own/storage/lens /own/storage/lens/inbox /own/storage/lens/inbox/inbox.ndjson | tr "\n" " ")" = "700 700 600 "
    echo "Two users of one group share it, and nobody else."
'
