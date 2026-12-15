#!/usr/bin/env bash
# Runs WordPress Plugin Check (the plugin-check plugin from WordPress.org, its latest version) against the release zip
# of HEAD in the wp-env tests site, which must be running (npm run env:tests:start), with every category and the
# experimental checks (decision D137). Fails when Plugin Check reports an error; warnings are printed for review
# (each known one is explained where the code raises it, e.g. tests/unit/HookNamesTest.php).
#
# Usage: tools/plugin-check.sh [extra wp plugin check arguments]    (npm run plugin-check)
#
# It checks exactly what a release ships: the zip of tools/build-release.sh (`npm run release`), built from HEAD and
# unpacked under tests/, the one folder the tests site sees; the copy is deleted afterwards. Plugin Check is installed
# into the tests site when missing, updated to the latest version when it is older, and active only during the run.

set -euo pipefail
cd "$(dirname "$0")/.."

out=tests/.plugin-check
copy="$out/quelora-comments"
wp() { npx wp-env run cli --config=.wp-env.tests.json --env-cwd=wp-content/plugins/quelora-comments wp "$@"; }

activated=0
cleanup() {
    rm -rf "$out"
    if [ "$activated" = 1 ]; then wp plugin deactivate plugin-check >/dev/null 2>&1 || true; fi
}
trap cleanup EXIT

rm -rf "$out"
mkdir -p "$out"
zip="$(bash tools/build-release.sh | tee /dev/stderr | sed -n 's/^Built \(dist\/[^ ]*\.zip\) .*/\1/p')"
[ -n "$zip" ] || { echo "tools/build-release.sh built no zip." >&2; exit 1; }
unzip -q "$zip" -d "$out"
[ -f "$copy/quelora-comments.php" ] || { echo "${zip} has no quelora-comments/ folder." >&2; exit 1; }

if ! wp plugin is-installed plugin-check >/dev/null 2>&1; then
    wp plugin install plugin-check
else
    wp plugin update plugin-check
fi
wp plugin get plugin-check --field=version
if ! wp plugin is-active plugin-check >/dev/null 2>&1; then
    wp plugin activate plugin-check
    activated=1
fi

report="$out/report.csv"
wp plugin check "/var/www/html/wp-content/plugins/quelora-comments/$copy" --slug=quelora-comments --format=csv \
    --fields=file,line,type,code,message --include-experimental "$@" | tee "$report"

errors="$(grep -c ',ERROR,' "$report" || true)"
warnings="$(grep -c ',WARNING,' "$report" || true)"
echo "Plugin Check: ${errors} errors, ${warnings} warnings."
[ "$errors" = 0 ]
