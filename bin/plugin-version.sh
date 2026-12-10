#!/usr/bin/env bash
# Prints the Version: from a plugin's main file header.
set -euo pipefail
slug="${1:?usage: bin/plugin-version.sh <plugin-slug>}"
root="$(cd "$(dirname "$0")/.." && pwd)"
sed -nE 's/^[[:space:]]*\*?[[:space:]]*Version:[[:space:]]*([^[:space:]]+).*/\1/p' "$root/plugins/$slug/$slug.php" | head -1
