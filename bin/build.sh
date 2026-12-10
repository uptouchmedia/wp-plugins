#!/usr/bin/env bash
# Builds plugins/<slug> into dist/<slug>.zip, with the files inside a
# "<slug>/" folder so WordPress installs it over the existing copy.
# Paths listed in plugins/<slug>/.distignore (rsync patterns) are left out.
set -euo pipefail

slug="${1:?usage: bin/build.sh <plugin-slug>}"
root="$(cd "$(dirname "$0")/.." && pwd)"
src="$root/plugins/$slug"
[ -f "$src/$slug.php" ] || { echo "No plugin at plugins/$slug (expected $slug.php)" >&2; exit 1; }

stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
exclude=()
[ -f "$src/.distignore" ] && exclude=(--exclude-from="$src/.distignore")
rsync -a --exclude=.distignore --exclude=.DS_Store ${exclude[@]+"${exclude[@]}"} "$src/" "$stage/$slug/"

mkdir -p "$root/dist"
rm -f "$root/dist/$slug.zip"
(cd "$stage" && zip -qr "$root/dist/$slug.zip" "$slug")
echo "$root/dist/$slug.zip"
