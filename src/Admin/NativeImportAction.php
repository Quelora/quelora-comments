<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin;

use Closure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;
use Quelora\Comments\Integrations\NativeComments\NativeImport;
use Quelora\Comments\Integrations\NativeComments\NativeImportUnavailable;

/**
 * The status screen's "Import WordPress comments" button (stage 4.8): an `admin-post.php` action, for administrators
 * only and with a nonce, that queues the import and returns to the status screen with the outcome in the URL.
 */
final class NativeImportAction
{
    /** The `admin-post.php` action, also the nonce action. */
    public const ACTION = 'quelora_comments_import';

    /** The status screen's query parameter that carries the outcome. */
    public const RESULT = 'quelora-import';

    /** The import was queued. */
    public const QUEUED = 'queued';

    /** An import was queued or running already. */
    public const ALREADY = 'already';

    /** The import could not be queued. */
    public const FAILED = 'failed';

    /** The site is not in local mode: the comments live in Quelora Cloud (specs/cloud-mode.md §3.6). */
    public const UNAVAILABLE = 'unavailable';

    /** @var Closure(string): void */
    private Closure $redirect;

    /**
     * @param NativeImport                $import   The import.
     * @param (Closure(string): void)|null $redirect Sends the browser to a URL and ends the request; by default
     *                                              wp_safe_redirect() and exit.
     */
    public function __construct(private NativeImport $import, ?Closure $redirect = null)
    {
        $this->redirect = $redirect ?? static function (string $url): void {
            wp_safe_redirect($url);
            exit;
        };
    }

    /**
     * `admin_post_quelora_comments_import`.
     */
    public function handle(): void
    {
        if (!current_user_can(StatusPage::CAPABILITY)) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'quelora-comments'), 403);
        }
        check_admin_referer(self::ACTION);
        try {
            $result = null === $this->import->start() ? self::ALREADY : self::QUEUED;
        } catch (NativeImportUnavailable) {
            $result = self::UNAVAILABLE;
        } catch (DatabaseError | UnknownJobType) {
            $result = self::FAILED;
        }
        ($this->redirect)(add_query_arg(
            ['page' => StatusPage::SLUG, self::RESULT => $result],
            admin_url('admin.php')
        ));
    }
}
