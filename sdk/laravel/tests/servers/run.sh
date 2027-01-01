#!/bin/sh
# lens:install and lens:start on whole servers, in containers that are thrown away. Needs Docker, Go and Composer.
#
# server.sh: Debian with systemd, Supervisor and PHP-FPM, where deploy and www-data are two users.
# small.sh:  Alpine with the official PHP image: no pcntl, a full disk, a disk without programs, root.
set -eu
here=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$here/../../../.." && pwd)
work=$(mktemp -d)
chmod 755 "$work"   # other users read it in the containers
name=lens-servers-$$
trap 'docker rm --force "$name" > /dev/null 2>&1 || true; rm -rf "$work"' EXIT

"$here/../real-app/make.sh" 12 "$work/app"
"$root/release/build.sh" "$work/dist" > /dev/null
(cd "$root/core" && CGO_ENABLED=0 go build -ldflags '-X main.version=1.9.9' -o "$work/dist/old" ./cmd/lensd)

docker run --rm --tmpfs /full:size=3m,mode=1777 --tmpfs /noexec:noexec,mode=1777 \
    -v "$work:/work:ro" -v "$here:/tests:ro" php:8.4-cli-alpine sh /tests/small.sh

docker build --quiet --tag lens-servers "$here" > /dev/null
docker run --detach --name "$name" --privileged --cgroupns=private --tmpfs /run --tmpfs /tmp \
    -v "$work:/work:ro" -v "$here:/tests:ro" lens-servers > /dev/null
docker exec "$name" sh /tests/server.sh
