#!/usr/bin/env bash
# Makes dist/ConciarShopware.zip, the file merchants install. Usage: scripts/build.sh v1.2.3
# The version is written into the copy only: the repository has none, there the tag decides. Packagist
# wants it that way, and Shopware wants it in the zip.
set -euo pipefail

version="${1:?Usage: scripts/build.sh v1.2.3}"
version="${version#v}"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Not a version: $version" >&2; exit 1; }

cd "$(dirname "$0")/.."
rm -rf dist
mkdir -p dist/ConciarShopware
cp -R src composer.json LICENSE README.md dist/ConciarShopware/
find dist -name .DS_Store -delete

file=dist/ConciarShopware/composer.json
awk -v version="$version" '{ print } /^    "type": / { print "    \"version\": \"" version "\"," }' "$file" > "$file.new" && mv "$file.new" "$file"
grep -qF "\"version\": \"$version\"" "$file" || { echo "Version not written to $file" >&2; exit 1; }

# With the folder itself in it: Shopware wants the plugin's name as the first folder in the zip.
(cd dist && zip -qrX ConciarShopware.zip ConciarShopware)
echo "dist/ConciarShopware.zip ($version)"
