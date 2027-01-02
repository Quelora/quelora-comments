<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Usage;

use Closure;
use Quelora\Comments\Admin\App\AdminPage;
use Quelora\Comments\Infrastructure\Database\DatabaseError;

/**
 * Three checks in Tools → Site Health (`site_status_tests`, stage 10, specs/usage-capacity.md §6), on the thresholds
 * of the Usage tab: the persistent object cache, how WP-Cron runs the plugin's jobs, and whether the site still fits
 * its hosting (memory, outside calls, load). Each links to the Usage tab. They read the last week once per request,
 * only when Site Health runs them.
 */
final class UsageSiteHealth
{
    /** The checks' ids. */
    public const OBJECT_CACHE = 'quelora_comments_object_cache';
    public const CRON = 'quelora_comments_cron';
    public const CAPACITY = 'quelora_comments_capacity';

    /** @var Closure(): array{week: array<string, int>, facts: HostingFacts, advice: UsageAdvice, cloud: bool} */
    private Closure $read;

    /** @var array{week: array<string, int>, facts: HostingFacts, advice: UsageAdvice, cloud: bool}|null */
    private ?array $state = null;

    /**
     * @param Closure(): array{week: array<string, int>, facts: HostingFacts, advice: UsageAdvice, cloud: bool} $read
     *        The last week (UsageReport::read()).
     */
    public function __construct(Closure $read)
    {
        $this->read = $read;
    }

    /**
     * Registers the checks.
     */
    public function register(): void
    {
        add_filter('site_status_tests', [$this, 'tests']);
    }

    /**
     * Adds the checks to Site Health's direct tests.
     *
     * @param mixed $tests Site Health's tests.
     * @return mixed
     */
    public function tests(mixed $tests): mixed
    {
        if (!is_array($tests)) {
            return $tests;
        }
        $tests['direct'] = is_array($tests['direct'] ?? null) ? $tests['direct'] : [];
        $tests['direct'][self::OBJECT_CACHE] = [
            'label' => __('Quelora Comments: persistent object cache', 'quelora-comments'),
            'test' => [$this, 'objectCache'],
        ];
        $tests['direct'][self::CRON] = [
            'label' => __('Quelora Comments: background jobs', 'quelora-comments'),
            'test' => [$this, 'cron'],
        ];
        $tests['direct'][self::CAPACITY] = [
            'label' => __('Quelora Comments: capacity', 'quelora-comments'),
            'test' => [$this, 'capacity'],
        ];

        return $tests;
    }

    /**
     * The object cache check.
     *
     * @return array<string, mixed>
     */
    public function objectCache(): array
    {
        $state = $this->state();
        if (null === $state) {
            return $this->unavailable(self::OBJECT_CACHE);
        }
        $item = $this->item($state['advice'], 'object_cache');
        $week = $state['week'];
        $apcu = $state['facts']->apcu
            ? ' ' . __(
                'APCu is available here: an APCu object cache drop-in works for a site on one server.',
                'quelora-comments'
            )
            : '';

        return match ($item['status']) {
            UsageAdvice::GOOD => $this->result(
                self::OBJECT_CACHE,
                'good',
                __('Quelora Comments uses a persistent object cache', 'quelora-comments'),
                __(
                    'Thread pages, profiles and statistics are cached between requests: most reads skip the database.',
                    'quelora-comments'
                )
            ),
            UsageAdvice::RECOMMENDED => $this->result(
                self::OBJECT_CACHE,
                'recommended',
                __('A persistent object cache would lighten Quelora Comments', 'quelora-comments'),
                sprintf(
                    /* translators: 1: requests a day, 2: milliseconds. */
                    __(
                        'Over the last week the plugin answered about %1$s requests a day in %2$s ms on average.',
                        'quelora-comments'
                    ),
                    number_format_i18n($week['requestsPerDay'] ?? 0),
                    number_format_i18n($week['timeMs'] ?? 0)
                ) . ' ' . __(
                    'Without a persistent object cache each of them reads the database again.',
                    'quelora-comments'
                ) . ' ' . __(
                    'Ask the host for Redis or Memcached and install its drop-in: the first step as a site grows.',
                    'quelora-comments'
                ) . $apcu
            ),
            default => $this->result(
                self::OBJECT_CACHE,
                'good',
                __('Quelora Comments does not need a persistent object cache yet', 'quelora-comments'),
                sprintf(
                    /* translators: %s: requests a day. */
                    __('Over the last week the plugin answered about %s requests a day.', 'quelora-comments'),
                    number_format_i18n($week['requestsPerDay'] ?? 0)
                ) . ' ' . __(
                    'When traffic grows, a persistent object cache (Redis or Memcached) is the first step.',
                    'quelora-comments'
                ) . $apcu
            ),
        };
    }

    /**
     * The background jobs check.
     *
     * @return array<string, mixed>
     */
    public function cron(): array
    {
        $state = $this->state();
        if (null === $state) {
            return $this->unavailable(self::CRON);
        }
        $item = $this->item($state['advice'], 'real_cron');
        $values = $item['values'];
        $how = __(
            'Set DISABLE_WP_CRON in wp-config.php and have the server run WP-Cron every minute.',
            'quelora-comments'
        );

        return match ($item['status']) {
            UsageAdvice::GOOD => $this->result(
                self::CRON,
                'good',
                __('A server cron runs the background jobs of Quelora Comments', 'quelora-comments'),
                __(
                    'WP-Cron is off for visits and the job queue runs on time: its jobs never slow a visitor down.',
                    'quelora-comments'
                )
            ),
            UsageAdvice::CRITICAL => $this->result(
                self::CRON,
                'critical',
                __('WP-Cron is disabled and nothing runs it', 'quelora-comments'),
                sprintf(
                    /* translators: %s: minutes. */
                    __(
                        'DISABLE_WP_CRON is set, but the job queue has been waiting for %s minutes.',
                        'quelora-comments'
                    ),
                    number_format_i18n(intdiv((int) $values['overdue'], 60))
                ) . ' ' . __(
                    'Notification e-mails, purges and other jobs do not run.',
                    'quelora-comments'
                ) . ' ' . $how
            ),
            UsageAdvice::RECOMMENDED => $this->result(
                self::CRON,
                'recommended',
                __('A real cron is recommended for Quelora Comments', 'quelora-comments'),
                sprintf(
                    /* translators: 1: minutes, 2: number of jobs. */
                    __(
                        'Over the last week the job queue ran up to %1$s minutes late, with up to %2$s jobs waiting.',
                        'quelora-comments'
                    ),
                    number_format_i18n(intdiv((int) $values['overduePeak'], 60)),
                    number_format_i18n((int) $values['backlog'])
                ) . ' ' . __(
                    'WP-Cron runs only when someone visits, inside their request.',
                    'quelora-comments'
                ) . ' ' . $how
            ),
            default => $this->result(
                self::CRON,
                'good',
                __('The background jobs of Quelora Comments run on time', 'quelora-comments'),
                __(
                    'WP-Cron starts with visits, which is enough for now.',
                    'quelora-comments'
                ) . ' ' . __(
                    'As the site grows, a real cron keeps that work out of visitors\' requests.',
                    'quelora-comments'
                ) . ' ' . $how
            ),
        };
    }

    /**
     * The capacity check.
     *
     * @return array<string, mixed>
     */
    public function capacity(): array
    {
        $state = $this->state();
        if (null === $state) {
            return $this->unavailable(self::CAPACITY);
        }
        $advice = $state['advice'];
        $week = $state['week'];
        $share = $advice->memoryShare();
        $memory = sprintf(
            /* translators: 1: a share of the limit, 2: the memory limit. */
            __(
                'Over the last week the plugin\'s busiest request used %1$s of the %2$s memory limit.',
                'quelora-comments'
            ),
            number_format_i18n($share * 100) . '%',
            (string) size_format(max(0, $state['facts']->memoryLimit))
        ) . ' ' . __(
            'Raise WP_MEMORY_LIMIT in wp-config.php or ask the host for more memory.',
            'quelora-comments'
        );
        if ($share >= UsageThresholds::MEMORY_CRITICAL) {
            return $this->result(
                self::CAPACITY,
                'critical',
                __('Quelora Comments comes close to the memory limit', 'quelora-comments'),
                $memory
            );
        }
        if ($state['cloud']) {
            return $this->result(
                self::CAPACITY,
                'good',
                __('Quelora Cloud serves the comments of this site', 'quelora-comments'),
                __(
                    'Comment traffic runs on Quelora Cloud\'s infrastructure; this site still runs its sync jobs.',
                    'quelora-comments'
                )
            );
        }
        if (UsageAdvice::RECOMMENDED === $this->item($advice, 'cloud')['status']) {
            return $this->result(
                self::CAPACITY,
                'recommended',
                __('The site may need more infrastructure for Quelora Comments', 'quelora-comments'),
                sprintf(
                    /* translators: 1: requests a day, 2: milliseconds. */
                    __(
                        'With an object cache and a real cron, it still answered %1$s requests a day in %2$s ms.',
                        'quelora-comments'
                    ),
                    number_format_i18n($week['requestsPerDay'] ?? 0),
                    number_format_i18n($week['timeMs'] ?? 0)
                ) . ' ' . __(
                    'Lower the frequency of optional work first.',
                    'quelora-comments'
                ) . ' ' . __(
                    'If that is not enough, the site needs a bigger server, or Quelora Cloud, which brings its own.',
                    'quelora-comments'
                )
            );
        }
        if (UsageAdvice::RECOMMENDED === $this->item($advice, 'optional_work')['status']) {
            return $this->result(
                self::CAPACITY,
                'recommended',
                __('Optional work of Quelora Comments makes many outside calls', 'quelora-comments'),
                sprintf(
                    /* translators: %s: calls a day. */
                    __(
                        'Over the last week the plugin made about %s calls a day to outside services.',
                        'quelora-comments'
                    ),
                    number_format_i18n($week['callsPerDay'] ?? 0)
                ) . ' ' . __(
                    'The Usage tab shows which; turning off what the site can do without lightens every request.',
                    'quelora-comments'
                )
            );
        }
        if ($share >= UsageThresholds::MEMORY_WARNING) {
            return $this->result(
                self::CAPACITY,
                'recommended',
                __('Quelora Comments uses much of the memory limit', 'quelora-comments'),
                $memory
            );
        }

        return $this->result(
            self::CAPACITY,
            'good',
            __('Quelora Comments fits this hosting', 'quelora-comments'),
            __(
                'The plugin\'s requests, memory and outside calls are within what this hosting serves well.',
                'quelora-comments'
            )
        );
    }

    /**
     * The last week, read once per request; null when the table cannot be read.
     *
     * @return array{week: array<string, int>, facts: HostingFacts, advice: UsageAdvice, cloud: bool}|null
     */
    private function state(): ?array
    {
        if (null === $this->state) {
            try {
                $this->state = ($this->read)();
            } catch (DatabaseError) {
                return null;
            }
        }

        return $this->state;
    }

    /**
     * @return array{id: string, status: string, values: array<string, mixed>}
     */
    private function item(UsageAdvice $advice, string $id): array
    {
        foreach ($advice->items() as $item) {
            if ($id === $item['id']) {
                return $item;
            }
        }

        return ['id' => $id, 'status' => UsageAdvice::INFO, 'values' => []];
    }

    /**
     * A check that could not read the usage table.
     *
     * @return array<string, mixed>
     */
    private function unavailable(string $test): array
    {
        return $this->result(
            $test,
            'recommended',
            __('Quelora Comments could not read its usage measures', 'quelora-comments'),
            __(
                'The usage table could not be read. Quelora status shows whether the database is up to date.',
                'quelora-comments'
            )
        );
    }

    /**
     * One Site Health result.
     *
     * @return array<string, mixed>
     */
    private function result(string $test, string $status, string $label, string $description): array
    {
        $url = admin_url('admin.php?page=' . AdminPage::SLUG . '&tab=usage');

        return [
            'label' => $label,
            'status' => $status,
            'badge' => ['label' => __('Performance', 'quelora-comments'), 'color' => 'blue'],
            'description' => '<p>' . esc_html($description) . '</p>',
            'actions' => sprintf(
                '<p><a href="%1$s">%2$s</a></p>',
                esc_url($url),
                esc_html__('See Quelora → Comments → Usage', 'quelora-comments')
            ),
            'test' => $test,
        ];
    }
}
