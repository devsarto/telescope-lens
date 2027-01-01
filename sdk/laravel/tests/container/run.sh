#!/bin/sh
# lens:install and lens:start where several users, small disks and a PHP without pcntl are: in an ordinary Alpine
# container without extra rights, which is thrown away. Needs Docker, Go and Composer.
set -eu
here=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$here/../../../.." && pwd)
work=$(mktemp -d)
chmod 755 "$work"   # other users read it in the container
trap 'rm -rf "$work"' EXIT

"$here/../real-app/make.sh" 12 "$work/app"
"$root/release/build.sh" "$work/dist" > /dev/null
cp "$work/dist/lensd.sums" "$work/app/vendor/devsarto/telescope-lens/sdk/laravel/lensd.sums"   # not those of the last release
docker run --rm --cpus=2 --memory=1g --tmpfs /full:size=3m,mode=1777 --tmpfs /noexec:noexec,mode=1777 \
    -v "$work:/work:ro" -v "$here:/tests:ro" php:8.4-cli-alpine sh /tests/inside.sh
