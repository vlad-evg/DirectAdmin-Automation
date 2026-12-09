#!/bin/bash
# build.sh  - assembles the plugin into dist/build/ : this project's files plus the shared core.
#
# The shared core is NOT kept in this repository. It is taken from the cPanel plugin's repository at the exact
# commit named in core.lock, so a core change reaches DirectAdmin only when core.lock is moved on purpose.
# The DirectAdmin adapter (lib/DirectAdmin) is placed inside the core's src/ so the core's autoloader finds it.
set -euo pipefail
cd "$(dirname "$0")/.."
. ./core.lock
OUT=dist/build
rm -rf "$OUT" && mkdir -p "$OUT/core"

cp plugin.conf "$OUT/"
cp -r user reseller admin bin hooks scripts "$OUT/"
[ -d images ] && cp -r images "$OUT/"

git -C "$CORE_REPO" archive "$CORE_REF" src VERSION templates/cpanel templates/parts templates/whm pages/cpanel/assets | tar -x -C "$OUT/core"
# cPanel-only code stays behind; the home-bound validation file writer is panel-independent and is used here
find "$OUT/core/src/Cpanel" -type f ! -name ProofFile.php ! -name ProofException.php -delete
rm -f "$OUT/core/src/Web/CpanelApp.php" "$OUT/core/src/Web/WhmApp.php"
mkdir -p "$OUT/core/assets" && mv "$OUT/core/pages/cpanel/assets/"* "$OUT/core/assets/" && rm -rf "$OUT/core/pages"
cp -r lib/DirectAdmin "$OUT/core/src/DirectAdmin"
cp -r templates/directadmin "$OUT/core/templates/directadmin"
echo "$CORE_REF" > "$OUT/core/CORE_REF"

echo "built $(grep -o '^version=.*' plugin.conf | cut -d= -f2) with core $(cat "$OUT/core/VERSION") @ $CORE_REF"
