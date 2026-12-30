#!/usr/bin/env bash
# Builds the release zip of the committed HEAD: dist/quelora-comments-<version>.zip, with the single top folder
# quelora-comments/ that WordPress installs. SPDX-License-Identifier: MIT
#
# Usage: tools/build-release.sh    (npm run release)
#
# The zip holds exactly:
# - `git archive HEAD`: the `export-ignore` rules of .gitattributes leave out tests, tools, development configuration
#   and documentation, the screenshots of .wordpress-org/ and the .gitkeep placeholders. Uncommitted changes are not
#   packed: commit first;
# - the committed admin app build (build/) and the vendored widget (widget/), as they are in git;
# - vendor/ from `composer install --no-dev --optimize-autoloader --classmap-authoritative` with the committed
#   composer.lock (the plugin has no runtime Composer dependency: only Composer's autoloader). An authoritative
#   classmap never looks for a class on disk, so tools/check-classmap.php fails the build when a class, interface or
#   trait of src/ is missing from it.
#
# The copy is assembled in a temporary folder outside the repository (so no linter or test sees it), checked for
# files a release must not contain, and zipped with sorted entries dated at HEAD's commit time by
# tools/release-zip.php, so two builds of one commit give the same zip. tools/plugin-check.sh and
# tests/release/install.sh build it the same way.

set -euo pipefail
cd "$(dirname "$0")/.."

readonly SLUG='quelora-comments'

version="$(git show HEAD:quelora-comments.php | sed -n 's/^ \* Version: *//p')"
[ -n "$version" ] || { echo "No Version in the plugin header of HEAD." >&2; exit 1; }
commit="$(git rev-parse --short HEAD)"
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    echo "Note: the working tree has uncommitted changes; the zip packs HEAD (${commit}) without them." >&2
fi

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
copy="$tmp/$SLUG"
mkdir -p "$copy"

git archive HEAD | tar -x -C "$copy"
git show HEAD:composer.lock > "$copy/composer.lock"
COMPOSER_ROOT_VERSION="$version" composer install --working-dir="$copy" --no-dev --optimize-autoloader --classmap-authoritative \
    --no-interaction --no-progress --quiet
rm "$copy/composer.lock"
php tools/check-classmap.php "$copy"

# Source maps do not ship (below), so no shipped file may point to one: Emoji Mart's browser.js, vendored unchanged,
# ends with a sourceMappingURL comment, which is dropped from the copy.
find "$copy" -type f -name '*.js' -exec sed -i '/^\/\/# sourceMappingURL=/d' {} +
if grep -rl --include='*.js' --include='*.css' 'sourceMappingURL=' "$copy" >/dev/null; then
    echo 'A shipped file still points to a source map:' >&2
    grep -rl --include='*.js' --include='*.css' 'sourceMappingURL=' "$copy" >&2
    exit 1
fi

# Files a release must not contain, whatever .gitattributes says: hidden files, source maps, translations other than
# the template (D60), lock files, dependencies, tests, tools, development documents and the directory assets.
forbidden="$(cd "$copy" && find . -mindepth 1 | sed 's|^\./||' | grep -E \
    '(^|/)\.|\.(map|po|mo|zip|lock)$|(^|/)(node_modules|package-lock\.json)(/|$)|^(tests|tools)(/|$)|^(README|CONTRIBUTING|CODE_OF_CONDUCT|SECURITY)\.md$|^(build/catalog|admin-app/src/pages/kitchen-sink)(/|$)|^admin-app/src/(entries/(admin-catalog\.jsx|catalog-page\.js)|pages/KitchenSinkPage\.jsx)$' \
    || true)"
if [ -n "$forbidden" ]; then
    printf 'The release copy contains files it must not ship:\n%s\n' "$forbidden" >&2
    exit 1
fi
# The WordPress.org review takes only the file types a plugin normally holds: every file has one of these extensions
# (or is named LICENSE), so a file without one does not ship.
unexpected="$(cd "$copy" && find . -type f | sed 's|^\./||' | grep -Ev \
    '\.(php|js|jsx|css|json|md|txt|pot|wasm)$|(^|/)LICENSE$' || true)"
if [ -n "$unexpected" ]; then
    printf 'The release copy contains files of a type a plugin does not normally hold:\n%s\n' "$unexpected" >&2
    exit 1
fi
# widget/BUILD-INFO.txt names the widget build, which is part of the asset version (src/Frontend/WidgetAssets.php).
for required in quelora-comments.php readme.txt LICENSE THIRD-PARTY-NOTICES.txt vendor/autoload.php build/admin-app.js \
    build/blocks.js blocks/style.css blocks/recent-comments/block.json blocks/most-commented/block.json \
    blocks/top-commenters/block.json widget/quelora.js widget/BUILD-INFO.txt; do
    [ -f "$copy/$required" ] || { echo "The release copy lacks ${required}." >&2; exit 1; }
done

mkdir -p dist
zip="dist/${SLUG}-${version}.zip"
rm -f "$zip"
php tools/release-zip.php "$tmp" "$SLUG" "$zip" "$(git show -s --format=%ct HEAD)"

files="$(find "$copy" -type f | wc -l | tr -d ' ')"
bytes="$(stat -c %s "$zip")"
unpacked="$(du -sk "$copy" | cut -f1)"
echo "Built ${zip} from ${commit}: version ${version}, ${files} files, ${bytes} bytes (${unpacked} KB unpacked)."
