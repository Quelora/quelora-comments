<?php

/**
 * Deliberately insecure sample: interpolates input into SQL without $wpdb->prepare().
 *
 * Never loaded by the plugin. The `.inc` extension keeps it out of normal PHPCS runs;
 * tests/phpcs/assert-rejects-unprepared-sql.php checks that the ruleset reports it.
 */

declare(strict_types=1);

/**
 * Looks up a comment by id the wrong way.
 *
 * @return array<int, object>|null
 */
function quelora_phpcs_sample_unprepared(string $id): ?array
{
    global $wpdb;

    return $wpdb->get_results("SELECT * FROM {$wpdb->prefix}quelora_comments WHERE _id = '{$id}'");
}
