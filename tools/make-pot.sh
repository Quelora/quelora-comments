#!/usr/bin/env bash
# Writes the gettext template of the strings WordPress renders (PHP, the blocks' block.json files and the post editor
# scripts) with `wp i18n make-pot` in the wp-env tests site, which must be running (npm run env:tests:start).
#
# Usage: tools/make-pot.sh <file>    (npm run i18n:pot writes languages/quelora-comments.pot; npm run i18n:check:pot
#                                     writes a temporary one and compares it with that one)
#
# The editor scripts are read from build/ (the files WordPress loads; not blocks/src), so the JSON files
# `wp i18n make-json` makes from a translation carry the hash of the script WordPress loads. The admin app is left
# out: it uses i18next (D60).

set -euo pipefail
cd "$(dirname "$0")/.."

[ -n "${1:-}" ] || { echo "Usage: $0 <file>" >&2; exit 64; }

npx wp-env run cli --config=.wp-env.tests.json --env-cwd=wp-content/plugins/quelora-comments \
    wp i18n make-pot . "$1" \
    --slug=quelora-comments \
    --domain=quelora-comments \
    --include=quelora-comments.php,uninstall.php,src,blocks,build/editor-panel.js,build/editor-metabox.js,build/blocks.js \
    --exclude=admin-app,blocks/src,build/admin-app.js,node_modules,tests,tools,vendor,widget \
    '--file-comment=This file is distributed under the same license as the Quelora Comments plugin.'
