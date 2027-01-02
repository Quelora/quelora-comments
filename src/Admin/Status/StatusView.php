<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Status;

use Quelora\Comments\Admin\App\AdminPage;
use Quelora\Comments\Admin\NativeImportAction;
use Quelora\Comments\Domain\Moderation\Llm\AiClient;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Http\ClientIp;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Integrations\NativeComments\ImportStatus;

/**
 * Prints the status screen: one table per area, every value escaped. Its only form is the import of native
 * comments' button (NativeImportAction), which posts to `admin-post.php` with a nonce.
 */
final class StatusView
{
    /** The inline tags of the table cells and the proxy warning, kept when they are printed (escaping at output). */
    private const INLINE_HTML = ['code' => [], 'p' => ['class' => true], 'pre' => ['style' => true]];

    /**
     * @param \Closure(): int $now Returns the current Unix time.
     */
    public function __construct(private \Closure $now)
    {
    }

    /**
     * Prints the screen for a report.
     */
    public function render(StatusReport $report): void
    {
        echo '<div class="wrap">';
        $this->heading();
        $this->plugin($report);
        if (null !== $report->cloud) {
            $this->mode($report->cloud);
        }
        $this->posts($report);
        $this->cache($report);
        $this->clientAddress($report);
        $this->jobs($report);
        if (null !== $report->aiModeration) {
            $this->aiModeration($report->aiModeration);
        }
        $this->encryption($report);
        if (null !== $report->import) {
            $this->import($report->import);
        }
        echo '</div>';
    }

    /**
     * Prints an error in place of the report, when it could not be read.
     */
    public function renderError(string $message): void
    {
        echo '<div class="wrap">';
        $this->heading();
        printf(
            '<div class="notice notice-error inline"><p>%s</p></div>',
            esc_html(
                sprintf(
                    /* translators: %s: technical error message. */
                    __('The status could not be read: %s', 'quelora-comments'),
                    $message
                )
            )
        );
        echo '</div>';
    }

    /**
     * The title, with a link back to the admin app: the page is outside its tabs.
     */
    private function heading(): void
    {
        printf(
            '<h1 class="wp-heading-inline">%s</h1> <a href="%s" class="page-title-action">%s</a>'
            . '<hr class="wp-header-end">',
            esc_html__('Quelora status', 'quelora-comments'),
            esc_url(admin_url('admin.php?page=' . AdminPage::SLUG)),
            esc_html__('Quelora Comments', 'quelora-comments')
        );
    }

    private function plugin(StatusReport $report): void
    {
        $rows = [[esc_html__('Version', 'quelora-comments'), esc_html($report->version)]];
        if (null !== $report->deployed) {
            $rows[] = [
                esc_html__('Deployed', 'quelora-comments'),
                '<pre style="margin:0;white-space:pre-wrap">' . esc_html($report->deployed) . '</pre>',
            ];
        }
        $rows[] = [esc_html__('Database schema', 'quelora-comments'), esc_html($this->schema($report))];
        $rows[] = [esc_html__('Client id', 'quelora-comments'), '<code>' . esc_html($report->clientId) . '</code>'];
        $this->table(__('Plugin', 'quelora-comments'), $rows);
    }

    /**
     * The "Mode" table (task 5.9): where the community data lives, the connection to Quelora Cloud, who sends the
     * notification e-mails (decision D106) and the outside service the plugin talks to, so support can read them
     * without the admin app.
     */
    private function mode(CloudSummary $cloud): void
    {
        $mode = match ($cloud->mode) {
            'cloud' => __('Quelora Cloud: comments, members and moderation are in the cloud', 'quelora-comments'),
            'migrating' => __(
                'Moving to Quelora Cloud: the site still uses its own tables until the switch',
                'quelora-comments'
            ),
            default => __('Local: comments, members and moderation are in this site\'s database', 'quelora-comments'),
        };
        $rows = [[esc_html__('Mode', 'quelora-comments'), esc_html($mode)]];
        $rows[] = [
            esc_html__('Quelora Cloud connection', 'quelora-comments'),
            $cloud->connected
                ? esc_html(sprintf(
                    /* translators: %s: the Quelora Cloud dashboard API address. */
                    __('Connected to %s', 'quelora-comments'),
                    (string) $cloud->dashboardApiUrl
                ))
                : esc_html__('Not connected', 'quelora-comments'),
        ];
        if ($cloud->connected) {
            $rows[] = [
                esc_html__('Public API of the widget', 'quelora-comments'),
                esc_html('cloud' === $cloud->mode
                    ? (string) $cloud->publicApiUrl
                    : __('This site (the cloud\'s is used after the switch)', 'quelora-comments')),
            ];
            $rows[] = [esc_html__('Last call to Quelora Cloud', 'quelora-comments'), esc_html($this->lastCall($cloud))];
        }
        if ('cloud' === $cloud->mode) {
            $rows[] = [esc_html__('Cloud sync jobs', 'quelora-comments'), esc_html($this->sync($cloud->sync))];
        }
        $rows[] = [
            esc_html__('Notification e-mails', 'quelora-comments'),
            esc_html('cloud' === $cloud->mode
                ? __('Sent by Quelora Cloud.', 'quelora-comments') . ' ' . __(
                    'E-mails this site queued before the switch wait, and are sent if the site returns to local mode.',
                    'quelora-comments'
                )
                : __('Sent by this site (wp_mail)', 'quelora-comments')),
        ];
        $rows[] = [
            esc_html__('External services', 'quelora-comments'),
            esc_html($this->services($cloud)),
        ];
        $this->table(__('Mode', 'quelora-comments'), $rows);
    }

    /**
     * The "External services" row: the Quelora Cloud hosts the site calls, or none.
     */
    private function services(CloudSummary $cloud): string
    {
        if (!$cloud->connected) {
            return __('Quelora Cloud: none (not connected; nothing is sent to it)', 'quelora-comments');
        }
        $hosts = array_values(array_unique(array_filter([
            (string) wp_parse_url((string) $cloud->dashboardApiUrl, PHP_URL_HOST),
            'cloud' === $cloud->mode ? (string) wp_parse_url((string) $cloud->publicApiUrl, PHP_URL_HOST) : '',
        ])));

        return 'cloud' === $cloud->mode
            ? sprintf(
                /* translators: %s: comma-separated host names. */
                __('Quelora Cloud (%s): the site and the visitors\' browsers', 'quelora-comments'),
                implode(', ', $hosts)
            )
            : sprintf(
                /* translators: %s: comma-separated host names. */
                __('Quelora Cloud (%s): connection tests and the move only', 'quelora-comments'),
                implode(', ', $hosts)
            );
    }

    /**
     * The last call to the cloud: when, what, the answer.
     */
    private function lastCall(CloudSummary $cloud): string
    {
        $call = $cloud->lastCall;
        if (null === $call || !is_int($call['at'] ?? null)) {
            return __('None yet', 'quelora-comments');
        }
        $error = is_string($call['error'] ?? null) && '' !== $call['error']
            /* translators: %s: error code. */
            ? ' ' . sprintf(__('error %s', 'quelora-comments'), $call['error'])
            : '';

        return sprintf(
            /* translators: 1: time, 2: method and path, 3: HTTP status, 4: milliseconds, 5: error, or nothing. */
            __('%1$s: %2$s, %3$d in %4$d ms%5$s', 'quelora-comments'),
            $this->when((int) $call['at']),
            (string) ($call['route'] ?? ''),
            (int) ($call['status'] ?? 0),
            (int) ($call['latencyMs'] ?? 0),
            $error
        );
    }

    /**
     * The cloud sync jobs: paused, or their counts.
     *
     * @param array<string, mixed>|null $sync
     */
    private function sync(?array $sync): string
    {
        if (null === $sync) {
            return __('Unknown: the job table cannot be read', 'quelora-comments');
        }
        $counts = sprintf(
            /* translators: 1: waiting jobs, 2: jobs waiting again after a failure, 3: failed jobs. */
            __('%1$s waiting, %2$s retrying, %3$s failed', 'quelora-comments'),
            number_format_i18n((int) ($sync['pending'] ?? 0)),
            number_format_i18n((int) ($sync['retrying'] ?? 0)),
            number_format_i18n((int) ($sync['failed'] ?? 0))
        );
        $paused = $sync['paused'] ?? null;
        if (is_array($paused)) {
            return sprintf(
                /* translators: 1: error code, 2: job counts. */
                __('Paused: Quelora Cloud refused the site key (%1$s). %2$s', 'quelora-comments'),
                (string) ($paused['code'] ?? ''),
                $counts
            );
        }

        return $counts;
    }

    private function posts(StatusReport $report): void
    {
        $types = [] === $report->postTypes
            ? __('no enabled type', 'quelora-comments')
            : implode(', ', $report->postTypes);
        $this->table(__('Posts', 'quelora-comments'), [
            [esc_html__('Quelora posts', 'quelora-comments'), esc_html(number_format_i18n($report->queloraPosts))],
            [
                esc_html__('Published posts of enabled types', 'quelora-comments'),
                esc_html(sprintf(
                    /* translators: 1: number of posts, 2: comma-separated post type names. */
                    __('%1$s (%2$s)', 'quelora-comments'),
                    number_format_i18n($report->publishedPosts),
                    $types
                )),
            ],
            [esc_html__('Posts backfill', 'quelora-comments'), esc_html($this->backfill($report->backfillJobs))],
        ]);
    }

    private function cache(StatusReport $report): void
    {
        $mode = $report->persistentCache
            ? esc_html__('Persistent object cache', 'quelora-comments')
            : esc_html__('HTTP caching only', 'quelora-comments') . '<p class="description">'
                . esc_html__('No persistent object cache is installed.', 'quelora-comments') . ' '
                . esc_html__(
                    'Threads are cached by browsers and proxies only, and reads are not rate limited.',
                    'quelora-comments'
                )
                . ' ' . esc_html__('A persistent object cache (Redis or Memcached) is recommended.', 'quelora-comments')
                . '</p>';
        $this->table(__('Cache', 'quelora-comments'), [[esc_html__('Mode', 'quelora-comments'), $mode]]);
    }

    /**
     * The address the rate limits count (finding S-10), and a warning when this request came through a proxy whose
     * header the site does not read: every visitor then counts as the proxy.
     */
    private function clientAddress(StatusReport $report): void
    {
        $filter = '<code>' . esc_html(ClientIp::FILTER) . '</code>';
        $source = $report->clientIpFiltered
            ? sprintf(
                /* translators: %s: the filter's name. */
                esc_html__('Named by the %s filter', 'quelora-comments'),
                $filter
            )
            : esc_html__('The connection\'s address (REMOTE_ADDR)', 'quelora-comments');
        $this->table(__('Rate limits', 'quelora-comments'), [
            [esc_html__('Client address', 'quelora-comments'), $source],
        ]);
        if ([] === $report->forwardingHeaders || $report->clientIpFiltered) {
            return;
        }
        $message = esc_html(sprintf(
            /* translators: %s: comma-separated header names. */
            __('This request came through a proxy or CDN (%s).', 'quelora-comments'),
            implode(', ', $report->forwardingHeaders)
        ))
            . ' ' . esc_html__(
                'The rate limits count the connection\'s address, so every visitor behind it shares one limit.',
                'quelora-comments'
            )
            . ' ' . sprintf(
                /* translators: %s: the filter's name. */
                esc_html__(
                    'If the proxy is trusted, name the visitor\'s address with the %s filter (see the readme).',
                    'quelora-comments'
                ),
                $filter
            );
        echo '<div class="notice notice-warning inline" data-qlc-proxy-warning><p>'
            . wp_kses($message, self::INLINE_HTML) . '</p></div>';
    }

    private function jobs(StatusReport $report): void
    {
        $labels = [
            JobStatus::PENDING => __('Waiting jobs', 'quelora-comments'),
            JobStatus::RUNNING => __('Running jobs', 'quelora-comments'),
            JobStatus::SUCCESS => __('Finished jobs', 'quelora-comments'),
            JobStatus::FAILED => __('Failed jobs', 'quelora-comments'),
        ];
        $rows = [];
        foreach ($labels as $status => $label) {
            $rows[] = [esc_html($label), esc_html(number_format_i18n($report->jobs[$status] ?? 0))];
        }
        $rows[] = [esc_html__('Next queue run', 'quelora-comments'), esc_html($this->when($report->nextQueueRun))];
        $rows[] = [
            esc_html__('Next activity purge', 'quelora-comments'),
            esc_html($this->when($report->nextPurgeRun)),
        ];
        $this->table(__('Background jobs', 'quelora-comments'), $rows);
    }

    /**
     * AI moderation while it is on: whether WordPress's AI Client can answer, and what is missing when it cannot.
     * Comments are then published unchecked, which the administrator would not notice otherwise.
     */
    private function aiModeration(string $state): void
    {
        $missing = match ($state) {
            AiClient::READY => null,
            AiClient::NEEDS_WORDPRESS => __('WordPress 7.0 or later is needed.', 'quelora-comments'),
            AiClient::DISABLED => __('AI is turned off on this site.', 'quelora-comments'),
            AiClient::PREVENTED => __('The site prevents the requests to the AI Client.', 'quelora-comments'),
            default => __(
                'No AI provider with text generation is set up in Settings → Connectors.',
                'quelora-comments'
            ),
        };
        $value = null === $missing
            ? esc_html__('On: the WordPress AI Client answers', 'quelora-comments')
            : esc_html__('On, but nothing can answer', 'quelora-comments') . '<p class="description">'
                . esc_html($missing) . ' '
                . esc_html__('New comments are published without the AI check.', 'quelora-comments') . '</p>';
        $this->table(__('AI moderation', 'quelora-comments'), [[esc_html__('State', 'quelora-comments'), $value]]);
    }

    private function encryption(StatusReport $report): void
    {
        $constant = '<code>' . esc_html(WordPressKeySource::CONSTANT) . '</code>';
        $defined = $report->keyConstant
            ? esc_html__('Defined', 'quelora-comments')
            : esc_html__('Not defined: the key is derived from the WordPress salts', 'quelora-comments');
        $this->table(__('Encryption', 'quelora-comments'), [
            [$constant, $defined],
            [
                esc_html__('Secrets that no longer decrypt', 'quelora-comments'),
                esc_html($this->secrets($report->secrets)),
            ],
        ]);
    }

    /**
     * The import of native comments (stage 4.8): progress, state, the outcome of the last click and the button.
     */
    private function import(ImportStatus $status): void
    {
        $progress = $status->progress;
        $this->table(__('Import of WordPress comments', 'quelora-comments'), [
            [
                esc_html__('Importable WordPress comments', 'quelora-comments'),
                esc_html(number_format_i18n($progress->importable)) . '<p class="description">'
                    . esc_html__(
                        'Approved comments, without pingbacks and trackbacks, on published posts of the enabled types.',
                        'quelora-comments'
                    ) . '</p>',
            ],
            [esc_html__('Imported', 'quelora-comments'), esc_html(number_format_i18n($progress->imported))],
            [
                esc_html__('Skipped (no text)', 'quelora-comments'),
                esc_html(number_format_i18n($progress->skipped)),
            ],
            [esc_html__('Remaining', 'quelora-comments'), esc_html(number_format_i18n($progress->remaining()))],
            [esc_html__('Import job', 'quelora-comments'), esc_html($this->importState($status))],
        ]);
        $this->importResult();
        if (!$status->available) {
            // Cloud mode: the comments live in Quelora Cloud (specs/cloud-mode.md §3.6).
            echo '<p class="description" style="max-width:60em">'
                . esc_html__(
                    'The import works in local mode only: in cloud mode the comments live in Quelora Cloud.',
                    'quelora-comments'
                )
                . ' ' . esc_html__('Import them in local mode, before moving to the cloud.', 'quelora-comments')
                . '</p>';

            return;
        }
        $busy = in_array($status->state, [ImportStatus::RUNNING, ImportStatus::WAITING], true);
        printf('<form method="post" action="%s">', esc_url(admin_url('admin-post.php')));
        printf('<input type="hidden" name="action" value="%s">', esc_attr(NativeImportAction::ACTION));
        wp_nonce_field(NativeImportAction::ACTION);
        echo '<p class="description" style="max-width:60em">'
            . esc_html__(
                'Copies the approved WordPress comments into Quelora, with their threads and dates.',
                'quelora-comments'
            )
            . ' ' . esc_html__(
                'Comments by guests become read-only history under one "Guest" profile.',
                'quelora-comments'
            )
            . ' ' . esc_html__(
                'Their names, e-mail and IP addresses are not copied.',
                'quelora-comments'
            )
            . ' ' . esc_html__(
                'WordPress comments are left as they are. Running the import again only imports new comments.',
                'quelora-comments'
            )
            . '</p>';
        printf(
            '<p><button type="submit" class="button button-primary"%1$s>%2$s</button></p></form>',
            $busy ? ' disabled' : '',
            esc_html__('Import WordPress comments', 'quelora-comments')
        );
    }

    /**
     * The import job's state.
     */
    private function importState(ImportStatus $status): string
    {
        $error = null === $status->lastError ? '' : ' ' . sprintf(
            /* translators: %s: technical error message. */
            __('Last error: %s', 'quelora-comments'),
            $status->lastError
        );

        return match ($status->state) {
            ImportStatus::RUNNING => __('Running', 'quelora-comments'),
            ImportStatus::WAITING => __('Waiting', 'quelora-comments') . $error,
            ImportStatus::FAILED => __('Failed', 'quelora-comments') . $error,
            default => __('Not queued', 'quelora-comments'),
        };
    }

    /**
     * The notice of the button's last click, carried back in the URL by NativeImportAction.
     */
    private function importResult(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view parameter.
        $result = isset($_GET[NativeImportAction::RESULT]) && is_string($_GET[NativeImportAction::RESULT])
            ? sanitize_key(wp_unslash($_GET[NativeImportAction::RESULT]))
            : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $notices = [
            NativeImportAction::QUEUED => [
                'success',
                __('The import was queued. It runs in the background.', 'quelora-comments'),
            ],
            NativeImportAction::ALREADY => ['info', __('An import is already queued or running.', 'quelora-comments')],
            NativeImportAction::FAILED => ['error', __('The import could not be queued.', 'quelora-comments')],
            NativeImportAction::UNAVAILABLE => [
                'error',
                __(
                    'The import works in local mode only: in cloud mode the comments live in Quelora Cloud.',
                    'quelora-comments'
                ),
            ],
        ];
        if (!isset($notices[$result])) {
            return;
        }
        [$type, $message] = $notices[$result];
        printf(
            '<div class="notice notice-%1$s inline"><p>%2$s</p></div>',
            esc_attr($type),
            esc_html($message)
        );
    }

    /**
     * The schema version line.
     */
    private function schema(StatusReport $report): string
    {
        if (null === $report->schemaVersion) {
            return __('Not installed', 'quelora-comments');
        }
        if ($report->schemaVersion < $report->schemaTarget) {
            return sprintf(
                /* translators: 1: stored schema version, 2: schema version the plugin ships. */
                __('%1$d, update to %2$d pending', 'quelora-comments'),
                $report->schemaVersion,
                $report->schemaTarget
            );
        }

        return sprintf(
            /* translators: %d: schema version. */
            __('%d (current)', 'quelora-comments'),
            $report->schemaVersion
        );
    }

    /**
     * The backfill state: running wins over waiting.
     *
     * @param array<string, int> $jobs Backfill jobs by status.
     */
    private function backfill(array $jobs): string
    {
        if (($jobs[JobStatus::RUNNING] ?? 0) > 0) {
            return __('Running', 'quelora-comments');
        }
        if (($jobs[JobStatus::PENDING] ?? 0) > 0) {
            return __('Waiting', 'quelora-comments');
        }

        return __('Not queued', 'quelora-comments');
    }

    /**
     * A scheduled time in the site's format, with how far away it is.
     */
    private function when(?int $time): string
    {
        if (null === $time) {
            return __('Not scheduled', 'quelora-comments');
        }
        $date = (string) wp_date(get_option('date_format') . ' ' . get_option('time_format'), $time);
        $now = ($this->now)();
        $distance = $time <= $now
            /* translators: %s: time span, such as "2 mins". */
            ? sprintf(__('due %s ago', 'quelora-comments'), human_time_diff($time, $now))
            /* translators: %s: time span, such as "2 mins". */
            : sprintf(__('in %s', 'quelora-comments'), human_time_diff($now, $time));

        return $date . ' (' . $distance . ')';
    }

    /**
     * The secrets line.
     */
    private function secrets(SecretHealth $health): string
    {
        if (SecretHealth::INVALID_KEY === $health->state) {
            return __('Unknown: the encryption key constant is not 64 hexadecimal characters', 'quelora-comments');
        }
        if (SecretHealth::NO_CRYPTO === $health->state) {
            return __('Unknown: the OpenSSL extension is missing', 'quelora-comments');
        }

        return number_format_i18n($health->unreadable);
    }

    /**
     * Prints a titled two-column table.
     *
     * @param list<array{0: string, 1: string}> $rows Label and value of each row, both already escaped HTML.
     */
    private function table(string $title, array $rows): void
    {
        printf('<h2>%s</h2>', esc_html($title));
        echo '<table class="widefat striped" style="max-width:60em"><tbody>';
        foreach ($rows as [$label, $value]) {
            printf(
                '<tr><th scope="row" style="width:22em">%1$s</th><td>%2$s</td></tr>',
                wp_kses($label, self::INLINE_HTML),
                wp_kses($value, self::INLINE_HTML)
            );
        }
        echo '</tbody></table>';
    }
}
