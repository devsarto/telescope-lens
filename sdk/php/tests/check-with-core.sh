#!/bin/sh
# Runs the core's own parser over every message the PHP tests make.
set -eu
root=$(cd "$(dirname "$0")/../../.." && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

export LENS_MESSAGES="$work/messages.ndjson"
"$root/vendor/bin/phpunit" -c "$root/sdk/php/tests" --filter MessageTest

# The parser is internal to the core. An overlay adds the test to its folder without writing there.
echo "{\"Replace\":{\"$root/core/internal/event/php_test.go\":\"$root/sdk/php/tests/core_test.go.txt\"}}" > "$work/overlay.json"
cd "$root/core"
go test -count=1 -v -overlay "$work/overlay.json" -run TestMessagesFromPHP ./internal/event
