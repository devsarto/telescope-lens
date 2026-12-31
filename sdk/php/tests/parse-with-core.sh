#!/bin/sh
# Runs the core's own parser over a file of messages: parse-with-core.sh messages.ndjson [how many there must be at least]
set -eu
root=$(cd "$(dirname "$0")/../../.." && pwd)
LENS_MESSAGES=$(realpath "$1")
LENS_MESSAGES_AT_LEAST=${2:-1}
export LENS_MESSAGES LENS_MESSAGES_AT_LEAST
overlay=$(mktemp)
trap 'rm -f "$overlay"' EXIT

# The parser is internal to the core. An overlay adds the test to its folder without writing there.
echo "{\"Replace\":{\"$root/core/internal/event/php_test.go\":\"$root/sdk/php/tests/core_test.go.txt\"}}" > "$overlay"
cd "$root/core"
go test -count=1 -v -overlay "$overlay" -run TestMessagesFromPHP ./internal/event
