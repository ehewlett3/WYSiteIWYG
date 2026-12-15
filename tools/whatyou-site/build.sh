#!/bin/sh
# Create a static web root from the allowlist. Run with an empty destination path.
set -eu
cd "$(dirname "$0")"
out=${1:?Pass a new absolute output directory}
case "$out" in /*) ;; *) echo "Use an absolute path" >&2; exit 1 ;; esac
mkdir "$out"
# Keep the source out of the page index when running WYSite in a checkout.
install -m 0644 index.html.in "$out/index.html"
install -m 0644 .htaccess site.css demo.js ../../dist/wysite.zip ../../dist/latest.json "$out/"
install -d -m 0755 "$out/fonts"
install -m 0644 fonts/*.woff2 fonts/*.txt "$out/fonts/"
cd "$out"
php -r '$m=json_decode(file_get_contents("latest.json"), true, flags: JSON_THROW_ON_ERROR); if (hash_file("sha256","wysite.zip") !== $m["sha256"]) exit(1);'
