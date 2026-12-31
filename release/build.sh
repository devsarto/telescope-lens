#!/bin/sh
# Builds lensd for both processors, and writes the sums that lens:install checks a download with:
#
#   release/build.sh folder [version]     without a version: the one the sums are for now
#
# Anyone who builds the same source gets the same bytes, so the sums are committed before a program is published. They
# come to a server with the Composer package, and the program from somewhere else. CI builds again and compares.
#
# Run it after every change in core/, and commit sdk/laravel/lensd.sums. For a release: run it with the new version, set
# the same one in sdk/laravel/src/Recorder.php, merge, tag that commit v<version>, and add the two files to the release.
set -eu
root=$(cd "$(dirname "$0")/.." && pwd)
sums="$root/sdk/laravel/lensd.sums"
mkdir -p "$1"
out=$(cd "$1" && pwd)
version=${2:-$(sed -n 's/.*  lensd-\(.*\)-linux-amd64$/\1/p' "$sums")}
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
sha256sum "lensd-$version-linux-amd64" "lensd-$version-linux-arm64" > "$sums"
cat "$sums"
