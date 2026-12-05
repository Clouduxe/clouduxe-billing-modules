#!/usr/bin/env bash
# Builds the drop-in folders hosts install: each panel's module with the shared core and the Clouduxe PHP SDK copied
# into its lib/ folder, so no composer step is needed on the panel's server. Output: dist/<panel>/ and
# dist/clouduxe-<panel>.zip.
#
# Usage: bin/bundle.sh <sdk-dir> [panel ...]
#   <sdk-dir>  the Clouduxe PHP SDK (a checkout, or vendor/clouduxe/clouduxe-php); it holds src/Clouduxe.php
#   panel      whmcs, blesta or paymenter; all of them when left out
#
# dist/<panel> must not exist yet: move an old build away first, so no stale file is ever shipped.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
sdk="${1:-}"
if [ -z "$sdk" ] || [ ! -f "$sdk/src/Clouduxe.php" ]; then
    echo "Usage: bin/bundle.sh <sdk-dir> [panel ...]  (the SDK directory holds src/Clouduxe.php)" >&2
    exit 1
fi
shift
panels=("$@")
if [ "${#panels[@]}" -eq 0 ]; then
    panels=(whmcs blesta paymenter)
fi

# panel -> the module folder inside the panel's own tree, relative to <panel>/ in this repo
module_dir() {
    case "$1" in
        whmcs) echo "modules/servers/clouduxe" ;;
        blesta) echo "components/modules/clouduxe" ;;
        paymenter) echo "extensions/Servers/Clouduxe" ;;
        *) return 1 ;;
    esac
}

# panel -> the top folder of that tree, which the zip holds
top_dir() {
    case "$1" in
        whmcs) echo "modules" ;;
        blesta) echo "components" ;;
        paymenter) echo "extensions" ;;
        *) return 1 ;;
    esac
}

mkdir -p "$root/dist"
for panel in "${panels[@]}"; do
    rel="$(module_dir "$panel")" || { echo "Unknown panel: $panel" >&2; exit 1; }
    top="$(top_dir "$panel")"
    if [ ! -d "$root/$panel/$rel" ]; then
        echo "Skipping $panel: $panel/$rel does not exist yet." >&2
        continue
    fi
    out="$root/dist/$panel"
    if [ -e "$out" ] || [ -e "$root/dist/clouduxe-$panel.zip" ]; then
        echo "dist/$panel or its zip already exists: move it away first." >&2
        exit 1
    fi
    mkdir -p "$out"
    cp -R "$root/$panel/$top" "$out/"
    lib="$out/$rel/lib"
    mkdir -p "$lib/core" "$lib/sdk"
    cp -R "$root/core/src/." "$lib/core/"
    cp -R "$sdk/src/." "$lib/sdk/"
    [ -f "$sdk/LICENSE" ] && cp "$sdk/LICENSE" "$lib/sdk/LICENSE"
    (cd "$out" && zip -qr "../clouduxe-$panel.zip" "$top")
    echo "Built dist/$panel and dist/clouduxe-$panel.zip"
done
