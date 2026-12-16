#!/usr/bin/env bash
# Rebuild the Astro site in source/ and publish its output to the repo root,
# which Hostinger serves. (.htaccess lives in source/public/ and is copied.) Hand-maintained root files (bestsellers.html,
# fo-verify.html, ticker*.json, chart-links.json) are never touched:
# the copy only adds/overwrites files that the build produces.
set -euo pipefail
cd "$(dirname "$0")/.."
( cd source && npm ci --no-audit --no-fund && npm run build )
rm -rf _astro                      # hashed assets: drop old ones, keep only current
cp -R source/dist/. .
echo "build_site: published $(find source/dist -name '*.html' | wc -l) pages"
