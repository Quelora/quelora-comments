<?php

/**
 * Restores the end-to-end site after a run (tests/e2e/lib/site.mjs): removes the suite's must-use plugin and turns
 * avatars back on. The users and posts of the runs stay, to look at after a failure. No `declare(strict_types=1)`:
 * `wp eval-file` evaluates the file's code.
 *
 * @package Quelora\Comments
 */

defined('ABSPATH') || exit;

$quelora_e2e_mu_plugin = WPMU_PLUGIN_DIR . '/quelora-e2e.php';
if (is_file($quelora_e2e_mu_plugin)) {
    wp_delete_file($quelora_e2e_mu_plugin);
}
delete_option('quelora_e2e');
delete_option('quelora_e2e_cloud');
delete_option('quelora_e2e_fixtures');
delete_transient('quelora_comments_cloud_availability');
update_option('show_avatars', '1');
