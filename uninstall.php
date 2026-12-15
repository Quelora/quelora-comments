<?php

/**
 * Runs when the plugin is deleted from wp-admin.
 *
 * The plugin's cron events, export packages (which hold provider keys) and credentials (the cloud keys, the token
 * signing secret and the settings' encrypted service keys) are removed from every site. Data is deleted only on the
 * sites where the administrator enabled "Delete all data on uninstall"; see
 * Quelora\Comments\Infrastructure\Database\Uninstaller.
 *
 * SPDX-License-Identifier: MIT
 *
 * @package Quelora\Comments
 */

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

if (!is_readable(__DIR__ . '/vendor/autoload.php')) {
    // A development checkout without `composer install`: keep any data instead of failing with a fatal error.
    return;
}

require_once __DIR__ . '/vendor/autoload.php';

if (!is_multisite()) {
    \Quelora\Comments\Plugin::clearScheduledEvents();
    // Export and import packages hold provider keys in plain text: they go whatever the data opt-in.
    \Quelora\Comments\Cloud\Export\ExportStorage::forSite()->removeAll();
    \Quelora\Comments\Cloud\Export\ExportStorage::forImports()->removeAll();
    delete_option(\Quelora\Comments\Infrastructure\Settings\OptionNames::EXPORT);
    delete_option(\Quelora\Comments\Infrastructure\Settings\OptionNames::IMPORT);
    \Quelora\Comments\Plugin::uninstaller($GLOBALS['wpdb'])->uninstall();
    return;
}

foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $quelora_comments_site_id) {
    switch_to_blog((int) $quelora_comments_site_id);
    \Quelora\Comments\Plugin::clearScheduledEvents();
    \Quelora\Comments\Cloud\Export\ExportStorage::forSite()->removeAll();
    \Quelora\Comments\Cloud\Export\ExportStorage::forImports()->removeAll();
    delete_option(\Quelora\Comments\Infrastructure\Settings\OptionNames::EXPORT);
    delete_option(\Quelora\Comments\Infrastructure\Settings\OptionNames::IMPORT);
    \Quelora\Comments\Plugin::uninstaller($GLOBALS['wpdb'])->uninstall();
    restore_current_blog();
}
