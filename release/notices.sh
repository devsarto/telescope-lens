#!/usr/bin/env bash
# Writes core/internal/web/app/NOTICE.txt: the licences of everything of others that is in lensd. Run it after a change in
# core/go.mod; TestEveryLicenceIsThere tells when it was forgotten. The texts for the page are in release/licences.
set -euo pipefail
cd "$(dirname "$0")/.."
title() { printf '\n%s\n%s\n\n' "$(printf '=%.0s' {1..100})" "$1"; }
{
  echo "Sarto Lens uses these works of others. Each is followed by its licence."
  title "Alpine.js 3, https://alpinejs.dev";                                  cat release/licences/alpine.txt
  title "Bootstrap 4.6.2, https://getbootstrap.com (styles in page.css)";     cat release/licences/bootstrap.txt
  title "Figtree, https://github.com/erikdkennedy/figtree";                   cat release/licences/figtree.txt
  title "Go, https://go.dev";                                                 cat "$(go env GOROOT)/LICENSE"
  cd core
  CGO_ENABLED=0 GOOS=linux go list -deps -f '{{with .Module}}{{if .Version}}{{.Path}} {{.Version}} {{.Dir}}{{end}}{{end}}' ./cmd/lensd | sort -u |
    while read -r module version folder; do
      for file in "$folder"/LICENSE*; do
        case "$file" in *-LOGO) continue ;; esac   # a picture that is not in the program
        title "$module $version, ${file##*/}"
        cat "$file"
      done
    done
} | tr -d '\r' > core/internal/web/app/NOTICE.txt.new
mv core/internal/web/app/NOTICE.txt.new core/internal/web/app/NOTICE.txt
