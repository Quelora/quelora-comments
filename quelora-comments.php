<?php

/**
 * Plugin Name:       Quelora Comments – Community Comment System
 * Plugin URI:        https://github.com/Quelora/quelora-comments
 * Description:       Self-hosted community comments: member follows, activity feed, moderation, optional gamification.
 * Version:           1.0.5
 * Requires at least: 6.6
 * Requires PHP:      8.0
 * Author:            Quelora
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       quelora-comments
 * Domain Path:       /languages
 *
 * SPDX-License-Identifier: MIT
 *
 * @package Quelora\Comments
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

define('QUELORA_COMMENTS_VERSION', '1.0.5');
define('QUELORA_COMMENTS_FILE', __FILE__);
define('QUELORA_COMMENTS_DIR', plugin_dir_path(__FILE__));
define('QUELORA_COMMENTS_URL', plugin_dir_url(__FILE__));

if (!is_readable(QUELORA_COMMENTS_DIR . 'vendor/autoload.php')) {
    // A development checkout without `composer install`: say so instead of failing with a fatal error.
    add_action(
        'admin_notices',
        static function (): void {
            if (current_user_can('activate_plugins')) {
                printf(
                    '<div class="notice notice-error"><p>%s</p></div>',
                    esc_html__('Quelora Comments is incomplete: vendor/autoload.php is missing.', 'quelora-comments')
                );
            }
        }
    );
    return;
}

require_once QUELORA_COMMENTS_DIR . 'vendor/autoload.php';

\Quelora\Comments\Plugin::create(__FILE__, $GLOBALS['wpdb'])->register();
