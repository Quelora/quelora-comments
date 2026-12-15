#!/usr/bin/env bash
# The release acceptance test: installs the release zip of HEAD on a clean site (tests/release/install.sh) and runs
# the end-to-end suite against that install, then stops the site, also when something fails.
# SPDX-License-Identifier: MIT
#
# Usage: tests/release/run.sh <min|latest> [playwright test arguments]
#   (npm run test:release:min, npm run test:release:latest)
#
# The suite runs unchanged; only WP-CLI's working folder moves from the plugin's folder, which the zip install does
# not give tests/, to wp-content/quelora-e2e, where tests/ is mounted (QUELORA_E2E_WP_CWD). The zip does not ship the
# admin app's component catalog (build/catalog/), so the tests tagged @kitchen-sink, which use it, run only on the
# checkout (npm run test:e2e); QUELORA_E2E_RELEASE tells the others they run on the zip.

set -euo pipefail
cd "$(dirname "$0")/../.."

variant="${1:-}"
case "$variant" in
    min) port=8892 ;;
    latest) port=8893 ;;
    *) echo "Usage: $0 <min|latest> [playwright test arguments]" >&2; exit 64 ;;
esac
shift
config=".wp-env.release-${variant}.json"

trap 'npx wp-env stop --config="$config" || true' EXIT

bash tests/release/install.sh "$variant"

QUELORA_E2E_URL="http://localhost:${port}" QUELORA_E2E_WP_ENV="$config" QUELORA_E2E_WP_CWD='wp-content/quelora-e2e' \
    QUELORA_E2E_RELEASE=1 npx playwright test --config=tests/e2e/playwright.config.mjs "$@"
