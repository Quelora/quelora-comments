#!/usr/bin/env bash
# Installs the release zip on a clean site, as a site owner would, and leaves the site running: builds
# dist/quelora-comments-<version>.zip from HEAD (tools/build-release.sh), starts the wp-env site of
# .wp-env.release-<variant>.json, resets its database to a fresh install, removes any plugin a previous run installed,
# then installs the zip with `wp plugin install <zip> --activate` (WordPress's own plugin upgrader, as an upload in
# Plugins → Add New does) and checks the result: version, folder, no development files, activation without a PHP
# notice, the schema migrated and the native comments import. SPDX-License-Identifier: MIT
#
# Usage: tests/release/install.sh <min|latest>
#   min:    WordPress 6.6.12 on PHP 8.0 (decision D62), http://localhost:8892
#   latest: the latest WordPress on PHP 8.5, http://localhost:8893
#
# The site has no plugin mounted from the checkout: the zip is read from dist/ (mounted at wp-content/quelora-release)
# and the end-to-end suite's site files from tests/ (mounted at wp-content/quelora-e2e/tests, outside the plugin).
# tests/release/run.sh runs the end-to-end suite on it and stops it.

set -euo pipefail
cd "$(dirname "$0")/../.."

variant="${1:-}"
case "$variant" in
    min) expected_wp='6.6' ;;
    latest) expected_wp='' ;;
    *) echo "Usage: $0 <min|latest>" >&2; exit 64 ;;
esac
config=".wp-env.release-${variant}.json"
# The configuration file decides the site; variables a shell may carry would override it.
unset WP_ENV_CORE WP_ENV_PHP_VERSION WP_ENV_PORT

bash tools/build-release.sh
version="$(git show HEAD:quelora-comments.php | sed -n 's/^ \* Version: *//p')"
zip="quelora-comments-${version}.zip"

wpenv() { npx wp-env "$@" --config="$config"; }
wp() { npx wp-env run cli --config="$config" wp "$@"; }

wpenv start
wpenv reset development
if wp plugin is-installed quelora-comments 2>/dev/null; then
    wp plugin delete quelora-comments
fi
wp plugin list --format=csv --fields=name,status

wordpress="$(wp core version | tail -n 1)"
php="$(npx wp-env run cli --config="$config" php -r 'echo PHP_VERSION;' | tail -n 1)"
echo "== WordPress ${wordpress}, PHP ${php}"
if [ -n "$expected_wp" ] && [[ "$wordpress" != "$expected_wp" && "$wordpress" != "$expected_wp".* ]]; then
    echo "Expected WordPress ${expected_wp}.x, found ${wordpress}" >&2
    exit 1
fi

log="$(mktemp)"
trap 'rm -f "$log"' EXIT
{
    wp plugin install "/var/www/html/wp-content/quelora-release/${zip}" --activate
    echo "plugin=$(wp plugin get quelora-comments --field=status) $(wp plugin get quelora-comments --field=version)"
    echo "folder=$(wp eval 'echo basename(QUELORA_COMMENTS_DIR);')"
    # Development files must not reach the site.
    echo "dev-files=$(wp eval '
        $found = 0;
        foreach (["tests", "tools", "node_modules", "composer.lock", "package-lock.json", "README.md", ".gitattributes"] as $name) {
            $found += file_exists(QUELORA_COMMENTS_DIR . $name) ? 1 : 0;
        }
        echo $found;')"
    echo "autoloader=$(wp eval '
        $real = (string) file_get_contents(QUELORA_COMMENTS_DIR . "vendor/composer/autoload_real.php");
        echo strpos($real, "setClassMapAuthoritative(true)") === false ? "search" : "authoritative";')"
    echo "schema-version=$(wp option get quelora_comments_schema_version)"
    # What the installed release itself declares: its last migration and its tables (each stage adds some).
    echo "expected-schema-version=$(wp eval '
        echo max(array_map(static fn ($m) => $m->version(),
            \Quelora\Comments\Infrastructure\Database\Migrations::all($GLOBALS["wpdb"])));')"
    echo "expected-tables=$(wp eval '
        echo count(\Quelora\Comments\Infrastructure\Database\TableRegistry::baseNames());')"
    echo "tables=$(wp db query "SHOW TABLES LIKE 'wp\\_quelora\\_%'" --skip-column-names | wc -l)"
    echo "migration-error=$(wp option get quelora_comments_migration_error 2>/dev/null || echo none)"
    # The sample comment of a fresh install, a guest's, imported once.
    wp quelora-comments import run
    echo "imported=$(wp db query 'SELECT COUNT(*) FROM wp_quelora_comments' --skip-column-names)"
} 2>&1 | tee "$log"

schema="$(sed -n 's/^expected-schema-version=\([0-9][0-9]*\)$/\1/p' "$log")"
tables="$(sed -n 's/^expected-tables=\([0-9][0-9]*\)$/\1/p' "$log")"
if [ -z "$schema" ] || [ -z "$tables" ]; then
    echo "Could not read the schema version and tables that ${zip} declares." >&2
    exit 1
fi
for expected in "plugin=active ${version}" 'folder=quelora-comments' 'dev-files=0' \
    'autoloader=authoritative' "schema-version=${schema}" "tables=${tables}" 'migration-error=none' \
    'imported=1'; do
    if ! grep -qxF "$expected" "$log"; then
        echo "Expected ${expected} after installing ${zip} on the ${variant} site." >&2
        exit 1
    fi
done
if grep -nE '(Notice|Warning|Deprecated|Fatal error|Parse error):' "$log"; then
    echo "PHP reported problems while installing ${zip} on the ${variant} site." >&2
    exit 1
fi
echo "Installed ${zip} on WordPress ${wordpress} (PHP ${php}): http://localhost:$(sed -n 's/.*"port": \([0-9]*\).*/\1/p' "$config")"
