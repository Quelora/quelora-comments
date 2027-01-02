<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin;

use Quelora\Comments\Admin\Status\StatusCollector;
use Quelora\Comments\Admin\Status\StatusView;
use Quelora\Comments\Infrastructure\Database\DatabaseError;

/**
 * The "Status" page, linked from the admin app's tab bar: what runs and how (versions, posts backfill, cache mode, job
 * queue, encryption). Server-rendered and read only; a later stage 3 task turns it into the health screen of the
 * admin app.
 */
final class StatusPage
{
    /**
     * The page's slug.
     */
    public const SLUG = 'quelora-comments-status';

    /**
     * Only administrators see how the site is set up (decision D47: settings, jobs and cloud need `manage_options`).
     */
    public const CAPABILITY = 'manage_options';

    /**
     * @param StatusCollector $collector Reads the status.
     * @param StatusView      $view      Prints it.
     */
    public function __construct(private StatusCollector $collector, private StatusView $view)
    {
    }

    /**
     * Prints the page. WordPress checks the capability before calling it from the menu; the check is repeated so
     * the page never renders for anyone else, whoever calls it.
     */
    public function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'quelora-comments'), 403);
        }
        try {
            $report = $this->collector->collect();
        } catch (DatabaseError $error) {
            $this->view->renderError($error->getMessage());

            return;
        }
        $this->view->render($report);
    }
}
