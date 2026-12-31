#!/bin/sh
# Several users write to one inbox: root (cron, a container), the user who deploys and the web server. Needs Docker.
set -eu
root=$(cd "$(dirname "$0")/../../.." && pwd)
docker run --rm -v "$root/sdk/php/src:/src:ro" -v "$root/sdk/php/tests:/tests:ro" php:8.4-cli-alpine sh -euc '
    cat > /put.php <<"PHP"
<?php
require "/tests/load.php";
exit((new Lens\Inbox($argv[1]))->put($argv[2], $argv[2] === "e") ? 0 : 1);
PHP
    refused() { if "$@"; then echo "Not refused: $*"; exit 1; fi; }   # set -e takes no notice of "! command"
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
        refused put other /$first/storage/lens/inbox
    done
    # As deploy tools make it: links of deploy, and a shared storage. Whoever is first, all three write.
    for mode in 775 2775; do
        for first in root www-data deploy; do
            top=/tools-$mode-$first
            mkdir -p $top/shared/storage $top/releases/12
            ln -s ../../shared/storage $top/releases/12/storage && ln -s releases/12 $top/current
            chown -hR deploy:deploy $top && chown deploy:www-data $top/shared/storage && chmod $mode $top/shared/storage
            for path in $top/releases/12 $top/current; do
                inbox=$path/storage/lens/inbox
                for user in $first root www-data deploy; do
                    if [ $user = root ]; then php /put.php $inbox root; else put $user $inbox; fi
                done
                test "$(grep -c . $inbox/inbox.ndjson)" = 4
                test "$(stat -c %a:%G $inbox/inbox.ndjson)" = 660:www-data
                rm -r $top/shared/storage/lens
            done
        done
    done
    # Root has its groups again.
    php -r "require \"/tests/load.php\"; \$a = posix_getgroups(); (new Lens\Inbox(\$argv[1]))->put(\"{}\", false); \$b = posix_getgroups(); sort(\$a); sort(\$b); exit(\$a === \$b && count(\$a) > 1 ? 0 : 1);" $inbox
    echo "Root, deploy and the web server share a storage behind links of deploy."

    # The group cannot write to storage: it cannot read the inbox either.
    mkdir -p /own/storage && chown deploy:www-data /own/storage && chmod 755 /own/storage
    put deploy /own/storage/lens/inbox && refused put www-data /own/storage/lens/inbox
    put www-data /own/storage/lens/inbox 2>&1 | grep -q "^Lens writes nothing: user www-data cannot write to /own/storage/lens/inbox. /own/storage/lens belongs to deploy. "
    test "$(stat -c %a /own/storage/lens /own/storage/lens/inbox /own/storage/lens/inbox/inbox.ndjson | tr "\n" " ")" = "700 700 600 "
    echo "Two users of one group share it, and nobody else."

    # The web server puts links into its folder, to make root write, create or give away something elsewhere.
    inbox=/app/storage/lens/inbox
    as_web() { su -s /bin/sh www-data -c "$1"; }
    root_put() { timeout 5 php /put.php "$1" root; }
    mkdir /safe && echo secret > /safe/file && chmod 640 /safe/file && mkdir /safe/inbox /safe/storage
    state() { find /safe -exec stat -c "%n %a %U:%G %s %h" {} + | sort; }
    before=$(state)
    unharmed() { test "$(state)" = "$before" || { echo "Harmed: $1"; state; exit 1; }; }

    for name in inbox.ndjson dropped; do
        for target in /safe/file /safe/new; do
            rm -rf $inbox/* && as_web "ln -s $target $inbox/$name"
            if [ $name = dropped ]; then root_put $inbox; else refused root_put $inbox; fi
            refused php -r "require \"/tests/load.php\"; exit((new Lens\Inbox(\$argv[1]))->put(null, true) ? 0 : 1);" $inbox
            unharmed "$name is a link to $target"
        done
    done
    rm -rf $inbox/* && as_web "ln -s /safe/file $inbox/inbox.ndjson"
    refused root_put $inbox && test "$(cat $inbox/dropped)" = m          # it is counted
    unharmed "a counted message"

    # A second name. Many systems forbid it to who does not own the file; so root makes it here.
    rm -rf $inbox/* && ln /safe/file $inbox/inbox.ndjson
    before=$(state) && refused root_put $inbox && unharmed "a hard link"
    rm $inbox/inbox.ndjson && before=$(state)

    rm -rf $inbox/* && as_web "mkfifo $inbox/inbox.ndjson"
    code=0 && root_put $inbox || code=$?
    test $code = 1                                                 # 143: it waited for a reader

    rm -rf $inbox && as_web "ln -s /safe/inbox $inbox"
    refused root_put $inbox && unharmed "the folder is a link"
    rm -rf /app/storage/lens && as_web "ln -s /safe /app/storage/lens"
    refused root_put $inbox && unharmed "the folder above is a link"
    rm /app/storage/lens && as_web "ln -s /safe/storage /app/storage/lens"
    refused root_put $inbox && unharmed "the folder above is a link, and the inbox is not there"
    rm /app/storage/lens

    # A link of the web server into a folder of deploy, with and without an inbox there: not written as deploy, and told.
    mkdir -p /home/deploy/in/inbox /home/deploy/out && chown -R deploy /home/deploy
    for target in in out; do
        as_web "ln -s /home/deploy/$target /app/storage/lens"
        root_put $inbox 2> /told && exit 1
        grep -q "Lens writes nothing: .* /app/storage\\. .* sudo -u www-data php artisan" /told
        test -z "$(find /home/deploy -type f)" && test ! -e /home/deploy/out/inbox
        rm /app/storage/lens
    done
    echo "Root writes through no link."

    # Links of root to a storage of the web server, as deploy tools make them: root writes as the web server.
    mkdir -p /srv/shared/storage /srv/releases/12 && chown www-data /srv/shared/storage
    ln -s ../../shared/storage /srv/releases/12/storage && ln -s releases/12 /srv/current
    for path in /srv/releases/12 /srv/current; do
        root_put $path/storage/lens/inbox
        root_put $path/storage/lens/inbox
        rm -r /srv/shared/storage/lens/inbox
        root_put $path/storage/lens/inbox                          # "lens" is there
        test "$(find /srv/shared/storage -user www-data | wc -l)" = 4
        rm -r /srv/shared/storage/lens
    done
    echo "Root follows its own links."

    # The same while root is writing: the name is a link, a file and nothing in turns. First in a folder of the web
    # server, then in one of root that its group can write to.
    cat > /swap.php <<"PHP"
<?php
[, $folder, $target] = $argv;
@unlink("$folder/link");   // of the one before, which was killed at any moment
while (true) {
    foreach (["inbox.ndjson", "dropped"] as $name) {
        @symlink($target, "$folder/link") && @rename("$folder/link", "$folder/$name");
        @touch("$folder/plain") && @rename("$folder/plain", "$folder/$name");
        @unlink("$folder/$name");
    }
}
PHP
    cat > /many.php <<"PHP"
<?php
require "/tests/load.php";
$inbox = new Lens\Inbox($argv[1]);
for ($end = microtime(true) + 4, $kept = $all = 0; microtime(true) < $end; $all++) {
    $kept += (int) $inbox->put("{}", $all % 2 === 0);
}
echo "Root kept $kept of $all messages while links were swapped.\n";
exit($kept > 0 && $kept < $all && posix_geteuid() === 0 && posix_getegid() === 0 && umask() === 0022 ? 0 : 1);
PHP
    mkdir -p /shared/storage && chown root:www-data /shared/storage && chmod 775 /shared/storage
    for inbox in $inbox /shared/storage/lens/inbox; do
        root_put $inbox
        as_web "php /put.php $inbox web"
        test "$(stat -c %G $inbox/inbox.ndjson)" = www-data
        for target in /safe/file /safe/new; do
            su -s /bin/sh www-data -c "exec php /swap.php $inbox $target" & swapper=$!
            php /many.php $inbox
            kill $swapper && wait $swapper || true
            unharmed "links to $target swapped in $inbox"
        done
    done
    echo "Nor through one that comes in between."
'
