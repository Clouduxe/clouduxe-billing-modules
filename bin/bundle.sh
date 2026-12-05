#!/usr/bin/env bash
# Builds the drop-in folders hosts install: each panel's module with the shared core and the Clouduxe PHP SDK copied
# into its lib/ folder, so no composer step is needed on the panel's server. Output: dist/<panel>/ and
# dist/clouduxe-<panel>.zip.
#
# Usage: bin/bundle.sh <sdk-dir> [panel ...]
#   <sdk-dir>  the Clouduxe PHP SDK (a checkout, or vendor/clouduxe/clouduxe-php); it holds src/Clouduxe.php
#   panel      whmcs, blesta, paymenter, clientexec or hostbill; all of them when left out
#
# dist/<panel> must not exist yet: move an old build away first, so no stale file is ever shipped. CX_DIST sets
# another output folder.
#
# The SDK's comments carry internal tracker ids (such as "P11.19 review M1"). They are stripped from the copies, and
# the build fails if any id is left anywhere in the bundled code.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
dist="${CX_DIST:-$root/dist}"
sdk="${1:-}"
if [ -z "$sdk" ] || [ ! -f "$sdk/src/Clouduxe.php" ]; then
    echo "Usage: bin/bundle.sh <sdk-dir> [panel ...]  (the SDK directory holds src/Clouduxe.php)" >&2
    exit 1
fi
shift
panels=("$@")
if [ "${#panels[@]}" -eq 0 ]; then
    panels=(whmcs blesta paymenter clientexec hostbill)
fi

# panel -> the module folder inside the panel's own tree, relative to <panel>/ in this repo
module_dir() {
    case "$1" in
        whmcs) echo "modules/servers/clouduxe" ;;
        blesta) echo "components/modules/clouduxe" ;;
        paymenter) echo "extensions/Servers/Clouduxe" ;;
        clientexec) echo "plugins/server/clouduxe" ;;
        hostbill) echo "includes/modules/Hosting/clouduxe" ;;
        *) return 1 ;;
    esac
}

# panel -> the top folder of that tree, which the zip holds
top_dir() {
    case "$1" in
        whmcs) echo "modules" ;;
        blesta) echo "components" ;;
        paymenter) echo "extensions" ;;
        clientexec) echo "plugins" ;;
        hostbill) echo "includes" ;;
        *) return 1 ;;
    esac
}

# What an internal tracker id looks like: a plan row (P11.19) or a review finding (review M1, Review N9).
tracker_ids='P[0-9]+\.[0-9]+|[Rr]eview [BMNS][0-9]+'

# Strips tracker ids from the comments of the PHP files under $1, writing each changed file through a temp file.
strip_tracker_ids() {
    local f
    while IFS= read -r f; do
        sed -E \
            -e 's/ ?\((P[0-9]+\.[0-9]+ )?([A-Za-z]+ )?[Rr]eview[^)]*\)//g' \
            -e 's/(P[0-9]+\.[0-9]+ )?([a-z]+ )?[Rr]eview [BMNS][0-9]+( \(P[0-9]+\.[0-9]+\))?: //g' \
            "$f" > "$f.cxtmp"
        mv "$f.cxtmp" "$f"
        if command -v php > /dev/null 2>&1; then
            php -l "$f" > /dev/null || { echo "Stripping tracker ids broke $f" >&2; exit 1; }
        fi
    done < <(grep -rlE "$tracker_ids" "$1" --include='*.php' || true)
}

mkdir -p "$dist"
for panel in "${panels[@]}"; do
    rel="$(module_dir "$panel")" || { echo "Unknown panel: $panel" >&2; exit 1; }
    top="$(top_dir "$panel")"
    if [ ! -d "$root/$panel/$rel" ]; then
        echo "Skipping $panel: $panel/$rel does not exist yet." >&2
        continue
    fi
    out="$dist/$panel"
    if [ -e "$out" ] || [ -e "$dist/clouduxe-$panel.zip" ]; then
        echo "$out or its zip already exists: move it away first." >&2
        exit 1
    fi
    mkdir -p "$out"
    cp -R "$root/$panel/$top" "$out/"
    lib="$out/$rel/lib"
    mkdir -p "$lib/core" "$lib/sdk"
    cp -R "$root/core/src/." "$lib/core/"
    cp -R "$sdk/src/." "$lib/sdk/"
    [ -f "$sdk/LICENSE" ] && cp "$sdk/LICENSE" "$lib/sdk/LICENSE"
    strip_tracker_ids "$lib/sdk"
    if [ "$panel" = whmcs ]; then
        # The Clouduxe admin page (modules/addons/clouduxecatalog) ships in the same zip and loads the core and the SDK
        # through the provisioning module's bootstrap, so there is one lib/ copy for both.
        if [ ! -f "$out/modules/addons/clouduxecatalog/clouduxecatalog.php" ] || [ ! -f "$out/modules/servers/clouduxe/bootstrap.php" ]; then
            echo "The WHMCS admin page or the module it loads from is missing in $out: the bundle is not built." >&2
            exit 1
        fi
    fi
    if [ "$panel" = clientexec ]; then
        # Clientexec asks for an empty index.html in every folder of a plugin, against directory listing.
        find "$lib" -type d -exec touch {}/index.html \;
    fi
    # The gate: no tracker id may be left anywhere in what ships.
    if grep -rnE "$tracker_ids" "$out"; then
        echo "Internal tracker ids are left in $out (listed above): the bundle is not built." >&2
        exit 1
    fi
    (cd "$out" && zip -qr "../clouduxe-$panel.zip" "$top")
    echo "Built $out and $dist/clouduxe-$panel.zip"
done
