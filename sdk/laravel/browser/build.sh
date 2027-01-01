#!/bin/sh
# Makes page.js, the script for pages without a build: lens.js and Sentry's SDK in one file, with its licence in front.
# Run it after a change of lens.js or of the version in package-lock.json. It also writes the sum into Script.php. CI
# runs it too, and fails when that changes a file. Needs npm.
set -eu
cd "$(dirname "$0")"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cp package.json package-lock.json lens.js "$work"
(cd "$work" && npm ci --ignore-scripts --no-audit --no-fund > /dev/null)
version=$(sed -n 's/.*"@sentry\/browser": "\([^"]*\)".*/\1/p' package.json)
{
    printf '/*! Lens, with @sentry/browser %s, https://github.com/getsentry/sentry-javascript\n\n' "$version"
    cat "$work/node_modules/@sentry/browser/LICENSE"
    printf '*/\n'
    (cd "$work" && node_modules/.bin/esbuild lens.js --bundle --minify --format=iife --target=es2022 --legal-comments=eof --define:__SENTRY_DEBUG__=false)
} > "$work/page.js"
mv "$work/page.js" page.js
chmod 644 page.js
sum=$(sha256sum page.js | cut -c 1-8)
sed -i "s/VERSION = '[0-9a-f]*'/VERSION = '$sum'/" ../src/Browser/Script.php
echo "page.js: $(wc -c < page.js) bytes, $(gzip -9c page.js | wc -c) packed, $sum"
