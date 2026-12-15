#!/usr/bin/env bash
# Makes the WordPress.org screenshots (.wordpress-org/screenshot-<n>.png, 1280×800) from the release zip of HEAD:
# installs it on the clean latest-WordPress site of tests/release/install.sh, seeds synthetic posts, members and
# comments, saves the screenshots (tools/screenshots/screenshots.spec.mjs) and stops the site, also on failure.
# The images go to the plugin's SVN assets folder on WordPress.org; they are not in the zip.
# SPDX-License-Identifier: MIT
#
# Usage: tools/screenshots.sh    (npm run screenshots)

set -euo pipefail
cd "$(dirname "$0")/.."

readonly CONFIG='.wp-env.release-latest.json'

trap 'npx wp-env stop --config="$CONFIG" || true' EXIT

bash tests/release/install.sh latest
# Start again from a fresh database: no sample post, no imported sample comment.
npx wp-env reset development --config="$CONFIG"
npx wp-env run cli --config="$CONFIG" wp plugin activate quelora-comments
npx wp-env run cli --config="$CONFIG" wp post delete 1 --force

QUELORA_E2E_URL='http://localhost:8893' QUELORA_E2E_WP_ENV="$CONFIG" QUELORA_E2E_WP_CWD='wp-content/quelora-e2e' \
    npx playwright test --config=tools/screenshots/playwright.config.mjs "$@"
ls -l .wordpress-org/
