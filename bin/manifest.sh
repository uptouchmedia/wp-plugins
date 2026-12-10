#!/usr/bin/env bash
# Writes dist/<slug>.json: the version and the minimum WordPress and PHP
# versions from the plugin's readme.txt. The updater reads it so WordPress
# can hold back an update the server cannot run.
set -euo pipefail

slug="${1:?usage: bin/manifest.sh <plugin-slug>}"
root="$(cd "$(dirname "$0")/.." && pwd)"
readme="$root/plugins/$slug/readme.txt"
field() { sed -nE "s/^$1:[[:space:]]*([0-9][0-9.]*)[[:space:]]*$/\1/p" "$readme" | head -1; }

requires="$(field 'Requires at least')"
requires_php="$(field 'Requires PHP')"
tested="$(field 'Tested up to')"
for pair in "Requires at least=$requires" "Requires PHP=$requires_php" "Tested up to=$tested"; do
  [ -n "${pair#*=}" ] || { echo "readme.txt has no '${pair%%=*}' line" >&2; exit 1; }
done

mkdir -p "$root/dist"
jq -n --arg v "$("$root/bin/plugin-version.sh" "$slug")" --arg r "$requires" --arg p "$requires_php" --arg t "$tested" \
  '{version: $v, requires: $r, requires_php: $p, tested: $t}' > "$root/dist/$slug.json"
echo "$root/dist/$slug.json"
