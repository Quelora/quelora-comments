<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Notices;

/**
 * The plugin's upgrade notice under its update row on the Plugins screen (decision D102): WordPress.org reads it from
 * the readme's `== Upgrade Notice ==` for the new version and hands it to `in_plugin_update_message-<plugin file>`,
 * where it is printed as plain text. No network call of the plugin's own: the data comes with WordPress's update check.
 */
final class UpdateMessage
{
    /** Characters of the notice printed at most (WordPress.org keeps it under 300). */
    private const MAX = 300;

    /**
     * @param string $basename The plugin's basename (`quelora-comments/quelora-comments.php`).
     */
    public function __construct(private string $basename)
    {
    }

    /**
     * Hooks the message.
     */
    public function register(): void
    {
        add_action('in_plugin_update_message-' . $this->basename, [$this, 'render'], 10, 2);
    }

    /**
     * Prints the new version's upgrade notice, when WordPress.org sent one.
     *
     * @param mixed $data     The plugin's header data (unused).
     * @param mixed $response The update offer (`upgrade_notice`, `new_version`, …).
     */
    public function render(mixed $data, mixed $response): void
    {
        unset($data);
        $notice = is_object($response) && isset($response->upgrade_notice) && is_string($response->upgrade_notice)
            ? trim(wp_strip_all_tags($response->upgrade_notice))
            : '';
        if ('' === $notice) {
            return;
        }
        if (mb_strlen($notice) > self::MAX) {
            $notice = rtrim(mb_substr($notice, 0, self::MAX)) . '…';
        }
        printf(
            '<br><strong>%s</strong> %s',
            esc_html__('Upgrade notice:', 'quelora-comments'),
            esc_html($notice)
        );
    }
}
