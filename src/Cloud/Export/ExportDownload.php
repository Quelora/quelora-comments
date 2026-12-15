<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

use Closure;

/**
 * The only way a migration package leaves the site (specs/migration-format.md "Export", step 1): an `admin-post.php`
 * action for administrators (`manage_options`) with a nonce of their session, which streams the ZIP as an attachment.
 * Visitors, other roles and a missing or foreign nonce are refused before the file is looked at; the file's folder is
 * never served by the web server itself (ExportStorage). No `admin_post_nopriv_` action is registered, so a visitor
 * gets WordPress's refusal.
 */
final class ExportDownload
{
    /** The `admin-post.php` action, also the nonce action. */
    public const ACTION = 'quelora_comments_export_download';

    /** Who may download: the Cloud tab's capability (decision D47). */
    public const CAPABILITY = 'manage_options';

    /** @var Closure(array{path: string, file: string, size: int}): void */
    private Closure $send;

    /**
     * @param CloudExport                                                    $export The export.
     * @param (Closure(array{path: string, file: string, size: int}): void)|null $send Streams the file and ends the
     *                                                                              request; by default stream().
     */
    public function __construct(private CloudExport $export, ?Closure $send = null)
    {
        $this->send = $send ?? static function (array $package): void {
            self::stream($package);
        };
    }

    /**
     * The download link of the current user (its nonce is bound to the session), as a plain URL: the admin app sets
     * it as a link's `href`, so it must not be HTML-escaped as wp_nonce_url() does (`&amp;` would hide the nonce).
     */
    public static function url(): string
    {
        return add_query_arg(
            ['action' => self::ACTION, '_wpnonce' => wp_create_nonce(self::ACTION)],
            admin_url('admin-post.php')
        );
    }

    /**
     * `admin_post_quelora_comments_export_download`.
     */
    public function handle(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'quelora-comments'), '', 403);
        }
        check_admin_referer(self::ACTION);
        $package = $this->export->package();
        if (null === $package) {
            wp_die(esc_html__('No export package is ready.', 'quelora-comments'), '', 404);
        }
        ($this->send)($package);
    }

    /**
     * Sends the ZIP as an attachment, never cached, and ends the request.
     *
     * @param array{path: string, file: string, size: int} $package
     */
    private static function stream(array $package): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        nocache_headers();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $package['file'] . '"');
        header('Content-Length: ' . $package['size']);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, private');
        // phpcs:ignore WordPress.WP.AlternativeFunctions -- streaming a large file; the name is the export's own.
        readfile($package['path']);
        exit;
    }
}
