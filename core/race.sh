#!/bin/bash
# Tests with the race detector, in parts that run side by side on machines of their own: together they took all of the ten
# minutes that Go gives a package. The names come from Go itself, so a new test is always in one of the parts.
#   race.sh others                     every package but the two big ones
#   race.sh ./internal/web 1 2         the first of two parts of one
set -euo pipefail
big='/(cmd/lensd|internal/web)$'
log=$(mktemp)
if [ "$1" = others ]; then
    mapfile -t what < <(go list ./... | grep -vE "$big")
    names=
else
    names=$(go test -race -list . "$1" | grep -E '^(Test|Fuzz|Example)' | awk -v part="$2" -v parts="$3" 'NR % parts == part - 1')
    test -n "$names"
    what=(-run "^($(paste -sd '|' <<< "$names"))\$" "$1")
    echo "$(wc -l <<< "$names") tests, part $2 of $3"
fi
go test -race -count=1 -v "${what[@]}" > "$log" || { cat "$log"; exit 1; }
grep -E '^(ok|FAIL)|--- SKIP|php_test.go|TestWithThePHPInbox' "$log"
# The test with the real PHP writer must not have left itself out.
if grep -qx TestWithThePHPInbox <<< "$names"; then grep -q '^--- PASS: TestWithThePHPInbox' "$log"; fi
