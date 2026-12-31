#!/bin/sh
# Root writes to the inbox first, as cron or a container does, then the web server's user. Needs Docker.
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
'
