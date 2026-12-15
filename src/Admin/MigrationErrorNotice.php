<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin;

use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * Shows administrators the last failed database migration until a later migration run succeeds, with how to resolve
 * it (WordPress.org guideline 11: an error notice says how to fix it and removes itself once fixed).
 */
final class MigrationErrorNotice
{
    /**
     * @param OptionStore $options Where the migration error is stored.
     */
    public function __construct(private OptionStore $options)
    {
    }

    /**
     * Prints the notice on the `admin_notices` hook.
     */
    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $error = $this->options->get(OptionNames::MIGRATION_ERROR);
        if (!is_string($error) || '' === $error) {
            return;
        }

        printf(
            '<div class="notice notice-error"><p>%s</p><p>%s %s</p></div>',
            esc_html(
                sprintf(
                    /* translators: %s: technical error message. */
                    __('Quelora Comments database update failed: %s', 'quelora-comments'),
                    $error
                )
            ),
            esc_html__(
                'It runs again within five minutes, or at once when the plugin is deactivated and activated again.',
                'quelora-comments'
            ),
            esc_html__('Check that the database user can create and alter tables.', 'quelora-comments')
        );
    }
}
