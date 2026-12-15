#!/usr/bin/env bash
# The end-to-end suite on the minimum supported WordPress, 6.6 (decision D62), with PHP 8.0: starts the temporary
# wp-env site of .wp-env.min.json on :8891, runs the suite against it and stops the site, also when the suite fails.
# QUELORA_E2E_MIN_PORT moves the site to another port, so a second checkout can keep its own sites next to this one's.
#
# Usage: tests/e2e/run-min.sh [playwright test arguments]    (npm run test:e2e:min)

set -euo pipefail
cd "$(dirname "$0")/../.."

readonly CONFIG='.wp-env.min.json'
readonly PORT="${QUELORA_E2E_MIN_PORT:-8891}"
readonly URL="http://localhost:${PORT}"
# wp-env reads the port from WP_ENV_PORT before the configuration file; set here, it never reaches the other suite.
export WP_ENV_PORT="$PORT"

trap 'npx wp-env stop --config="$CONFIG" || true' EXIT

npx wp-env start --config="$CONFIG"
version="$(npx wp-env run cli --config="$CONFIG" wp core version 2>/dev/null | tail -n 1)"
case "$version" in
    6.6 | 6.6.*) echo "== WordPress ${version}" ;;
    *) echo "Expected WordPress 6.6.x, found '${version}'" >&2; exit 1 ;;
esac

QUELORA_E2E_URL="$URL" QUELORA_E2E_WP_ENV="$CONFIG" npx playwright test --config=tests/e2e/playwright.config.mjs "$@"
