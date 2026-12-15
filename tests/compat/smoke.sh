#!/usr/bin/env bash
# Activation smoke test on the minimum supported versions: PHP 8.0 + WordPress 6.6 with MySQL 5.7 and MariaDB 10.3
# (decision D62). One script for local runs (`npm run verify:compat`) and for the
# "Minimum versions" workflow, so both check the same thing.
#
# Usage: tests/compat/smoke.sh [db-image ...]    (default: mysql:5.7 mariadb:10.3)
#
# Each database runs in its own Compose project, one after the other, and is removed afterwards (`down -v`).

set -euo pipefail
cd "$(dirname "$0")/../.."

readonly WP_MINIMUM='6.6'

images=("$@")
if [ ${#images[@]} -eq 0 ]; then
    images=('mysql:5.7' 'mariadb:10.3')
fi

for image in "${images[@]}"; do
    export DB_IMAGE="$image"
    project="qc-$(printf '%s' "$image" | tr -c 'a-z0-9' '-')"
    compose=(docker compose --progress quiet -f tests/compat/docker-compose.yml -p "$project")
    cli=("${compose[@]}" run --rm -T cli)
    log="$(mktemp)"
    trap '"${compose[@]}" down -v >/dev/null 2>&1 || true; rm -f "$log"' EXIT

    echo "== PHP 8.0, WordPress ${WP_MINIMUM}, ${image}"
    "${compose[@]}" up -d --wait db wordpress
    for _ in $(seq 60); do
        "${compose[@]}" exec -T wordpress test -f /var/www/html/wp-config.php && break
        sleep 2
    done

    "${cli[@]}" wp core install --url=http://localhost:8890 --title=compat \
        --admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email
    # The PHP 8.0 images stop at WordPress 6.4.x: move to the minimum, then to its latest maintenance release.
    "${cli[@]}" wp core update --version="${WP_MINIMUM}" --force
    "${cli[@]}" wp core update --minor
    version="$("${cli[@]}" wp core version)"
    echo "WordPress ${version}"
    case "$version" in
        "${WP_MINIMUM}"|"${WP_MINIMUM}".*) ;;
        *) echo "Expected WordPress ${WP_MINIMUM}.x, got ${version}" >&2; exit 1 ;;
    esac
    # shellcheck disable=SC2016 # PHP code, not shell: the variables must reach wp eval unexpanded.
    "${cli[@]}" wp eval 'echo PHP_VERSION, " ", $GLOBALS["wpdb"]->db_server_info(), PHP_EOL;'

    {
        "${cli[@]}" wp plugin activate quelora-comments
        # Activation runs the migrations (1: the version 1 tables, 2: quelora_comments.hidden_by, 3: the created_at
        # indexes of the statistics, 4: quelora_jobs.started_at and its index, 5: the toxicity score columns of
        # quelora_comments, 6: the quelora_comment_translates table, 7: the quelora_comment_imports table, 8: the
        # quelora_rate_events table, 9: the quelora_profile_followers and quelora_profile_follow_requests tables, 10:
        # the quelora_usage table, 11: the quelora_push_subscriptions table and push made opt-in, 12: the comment counter
        # indexes of the posts and the profiles) and records the schema version, and schedules the hourly prune of the
        # rate events and the hourly event of the usage measures.
        echo "schema-version=$("${cli[@]}" wp option get quelora_comments_schema_version)"
        echo "tables=$("${cli[@]}" wp db query "SHOW TABLES LIKE 'wp\\_quelora\\_%'" --skip-column-names | wc -l)"
        echo "fulltext=$("${cli[@]}" wp db query "SHOW INDEX FROM wp_quelora_comments WHERE Index_type = 'FULLTEXT'" \
            --skip-column-names | wc -l)"
        echo "hidden-by=$("${cli[@]}" wp db query "SHOW COLUMNS FROM wp_quelora_comments LIKE 'hidden\\_by'" \
            --skip-column-names | wc -l)"
        echo "stats-indexes=$(for table in posts profile_likes profile_shares; do
            "${cli[@]}" wp db query "SHOW INDEX FROM wp_quelora_${table} WHERE Key_name = 'created_at'" \
                --skip-column-names; done | wc -l)"
        echo "job-started-at=$("${cli[@]}" wp db query "SHOW INDEX FROM wp_quelora_jobs WHERE Key_name = 'started_at'" \
            --skip-column-names | wc -l)"
        echo "counter-indexes=$(for pair in posts:commentCount profiles:commentsCount; do
            "${cli[@]}" wp db query "SHOW INDEX FROM wp_quelora_${pair%%:*} WHERE Key_name = '${pair#*:}'" \
                --skip-column-names; done | wc -l)"
        echo "toxicity-scores=$("${cli[@]}" wp db query "SHOW COLUMNS FROM wp_quelora_comments LIKE 'toxicity\\_score%'" \
            --skip-column-names | wc -l)"
        echo "rate-events-prune=$("${cli[@]}" wp cron event list --hook=quelora_comments_prune_rate_events --format=count)"
        echo "usage-hourly=$("${cli[@]}" wp cron event list --hook=quelora_comments_usage_hourly --format=count)"
        # The upsert, the read and the prune of the rate events table on this server (decision D88).
        # shellcheck disable=SC2016 # PHP code, not shell: the variables must reach wp eval unexpanded.
        "${cli[@]}" wp eval '
            $events = new Quelora\Comments\Infrastructure\Database\Repository\RateEventRepository(
                $GLOBALS["wpdb"],
                new Quelora\Comments\Infrastructure\Database\TableRegistry($GLOBALS["wpdb"]->prefix)
            );
            $old = new Quelora\Comments\Infrastructure\Http\RateLimit\RateWindow(str_repeat("a", 64), 60);
            $new = new Quelora\Comments\Infrastructure\Http\RateLimit\RateWindow(str_repeat("b", 64), 120);
            $events->add([$old, $new]);
            $events->add([$new]);
            echo "rate-events=", implode(",", $events->counts([$old, $new])), PHP_EOL;
            echo "rate-events-pruned=", $events->deleteBefore(120, 10), PHP_EOL;
            $events->deleteBefore(PHP_INT_MAX, 10);
            $usage = new Quelora\Comments\Infrastructure\Usage\UsageRepository(
                $GLOBALS["wpdb"],
                new Quelora\Comments\Infrastructure\Database\TableRegistry($GLOBALS["wpdb"]->prefix)
            );
            $delta = new Quelora\Comments\Infrastructure\Usage\UsageDelta("rest.threads.read", 10, 1, 900, 3, 0, 4096);
            $usage->add(3600, [$delta]);
            $usage->add(3600, [$delta]);
            $day = $usage->days(0, 0)[0];
            echo "usage=", $day["events"], ",", $day["samples"], ",", $day["peak"], PHP_EOL;
            echo "usage-purged=", $usage->deleteBefore(7200, 10), PHP_EOL;'
        # The import of native comments takes the sample comment of `wp core install` (a guest's) once: a second run
        # imports nothing.
        "${cli[@]}" wp quelora-comments import run
        echo "imported=$("${cli[@]}" wp db query "SELECT COUNT(*) FROM wp_quelora_comments" --skip-column-names)"
        "${cli[@]}" wp quelora-comments import run
        echo "imported-again=$("${cli[@]}" wp db query "SELECT COUNT(*) FROM wp_quelora_comments" \
            --skip-column-names)"
        echo "import-map=$("${cli[@]}" wp db query "SELECT COUNT(*) FROM wp_quelora_comment_imports" \
            --skip-column-names)"
        # Running the migrations again must change nothing and report nothing.
        "${cli[@]}" wp plugin deactivate quelora-comments
        "${cli[@]}" wp option delete quelora_comments_schema_version
        "${cli[@]}" wp plugin activate quelora-comments
        echo "schema-version-again=$("${cli[@]}" wp option get quelora_comments_schema_version)"
        echo "migration-error=$("${cli[@]}" wp option get quelora_comments_migration_error 2>/dev/null || echo none)"
        "${cli[@]}" wp plugin deactivate quelora-comments
        echo "rate-events-prune-after=$("${cli[@]}" wp cron event list --hook=quelora_comments_prune_rate_events \
            --format=count)"
        echo "usage-hourly-after=$("${cli[@]}" wp cron event list --hook=quelora_comments_usage_hourly --format=count)"
    } 2>&1 | tee "$log"
    for expected in 'schema-version=12' 'tables=18' 'fulltext=1' 'hidden-by=1' 'stats-indexes=3' 'counter-indexes=2' \
        'job-started-at=1' 'toxicity-scores=2' 'rate-events-prune=1' 'rate-events=1,2' 'rate-events-pruned=1' \
        'usage-hourly=1' 'usage=20,2,4096' 'usage-purged=1' \
        'imported=1' 'imported-again=1' 'import-map=1' 'schema-version-again=12' 'migration-error=none' \
        'rate-events-prune-after=0' 'usage-hourly-after=0'; do
        if ! grep -qx "$expected" "$log"; then
            echo "Expected ${expected} after activation on ${image}." >&2
            exit 1
        fi
    done
    if grep -nE '(Notice|Warning|Deprecated|Fatal error|Parse error):' "$log"; then
        echo "PHP reported problems during activation or deactivation on ${image}." >&2
        exit 1
    fi

    "${compose[@]}" down -v >/dev/null 2>&1
    rm -f "$log"
    trap - EXIT
done

echo "Minimum-version smoke test passed: ${images[*]}"
