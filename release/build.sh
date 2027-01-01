#!/bin/sh
# Builds lensd for both processors, and writes lensd.sums beside them, which lens:install checks a download with:
#
#   release/build.sh folder [version]     without a version: the one in sdk/laravel/lensd.sums
#
# Anyone who builds the same source gets the same bytes, so the sums are committed before a program is published. They
# come to a server with the Composer package, and the program from somewhere else.
#
# The sums in sdk/laravel change only for a release:
#   1. Run this with the new version, and copy lensd.sums from the folder to sdk/laravel/lensd.sums.
#   2. Set the same version in sdk/laravel/src/Recorder.php, and merge.
#   3. Run this again on what was merged: its lensd.sums must be the same as the one in sdk/laravel.
#   4. Tag that commit v<version>, and add the two programs to the release.
set -eu
root=$(cd "$(dirname "$0")/.." && pwd)
mkdir -p "$1"
out=$(cd "$1" && pwd)
version=${2:-$(sed -n 's/.*  lensd-\(.*\)-linux-amd64$/\1/p' "$root/sdk/laravel/lensd.sums")}
test -n "$version" || { echo "Which version?"; exit 1; }

cd "$root/core"
# Everything that can change the bytes is set here and not taken from the machine: the version of Go too.
export GOENV=off GOFLAGS= GOEXPERIMENT= GOWORK=off CGO_ENABLED=0 GOOS=linux GOAMD64=v1 GOARM64=v8.0
GOTOOLCHAIN="go$(sed -n 's/^go //p' go.mod)"
export GOTOOLCHAIN
for processor in amd64 arm64; do
    GOARCH=$processor go build -trimpath -buildvcs=false -ldflags "-s -w -buildid= -X main.version=$version" \
        -o "$out/lensd-$version-linux-$processor" ./cmd/lensd
done
cd "$out"
sha256sum "lensd-$version-linux-amd64" "lensd-$version-linux-arm64" > lensd.sums
cat lensd.sums
