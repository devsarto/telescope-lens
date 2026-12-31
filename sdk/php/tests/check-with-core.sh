#!/bin/sh
# Runs the core's own parser over every message the PHP tests make.
set -eu
root=$(cd "$(dirname "$0")/../../.." && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

export LENS_MESSAGES="$work/messages.ndjson"
"$root/vendor/bin/phpunit" -c "$root/sdk/php/tests" --filter MessageTest
"$root/sdk/php/tests/parse-with-core.sh" "$LENS_MESSAGES" 200
