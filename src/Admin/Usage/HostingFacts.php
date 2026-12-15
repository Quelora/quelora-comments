<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Usage;

/**
 * What the hosting offers the plugin right now (specs/usage-capacity.md §4.2): a persistent object cache, APCu, how
 * WP-Cron runs, and the memory limit of the requests the widget makes.
 */
final class HostingFacts
{
    /**
     * @param bool     $objectCache  Whether WordPress uses a persistent object cache (`wp_using_ext_object_cache()`).
     * @param bool     $apcu         Whether the APCu extension is enabled.
     * @param bool     $cronDisabled Whether `DISABLE_WP_CRON` is on, so visits do not start WP-Cron.
     * @param int|null $cronOverdue  Seconds the queue's every-minute event is overdue (0 when on time); null when it
     *                               is not scheduled.
     * @param int      $memoryLimit  The memory limit of front-end and REST requests, in bytes; -1 for none.
     */
    public function __construct(
        public bool $objectCache,
        public bool $apcu,
        public bool $cronDisabled,
        public ?int $cronOverdue,
        public int $memoryLimit
    ) {
    }

    /**
     * The facts of this site.
     *
     * @param int $now The current Unix time.
     */
    public static function read(int $now): self
    {
        return new self(
            (bool) wp_using_ext_object_cache(),
            function_exists('apcu_enabled') && apcu_enabled(),
            defined('DISABLE_WP_CRON') && (bool) constant('DISABLE_WP_CRON'),
            UsageServices::cronOverdue($now),
            self::frontLimit()
        );
    }

    /**
     * Whether a real cron (the server's) runs WP-Cron: WP-Cron is disabled for visits and the queue's event is on
     * time. False when visits start WP-Cron; null when it is disabled and the event is late or unscheduled (nothing
     * seems to run it).
     */
    public function realCron(): ?bool
    {
        if (!$this->cronDisabled) {
            return false;
        }

        return null !== $this->cronOverdue && $this->cronOverdue < UsageThresholds::CRON_LATE_SECONDS ? true : null;
    }

    /**
     * The fields the admin API answers.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'objectCache' => $this->objectCache,
            'apcu' => $this->apcu,
            'cronDisabled' => $this->cronDisabled,
            'realCron' => $this->realCron(),
            'cronOverdue' => $this->cronOverdue,
            'memoryLimit' => $this->memoryLimit,
        ];
    }

    /**
     * The memory limit WordPress gives front-end and REST requests (`wp_initial_constants()`): php.ini's, raised to
     * `WP_MEMORY_LIMIT` when that is higher. The admin's own limit (`WP_MAX_MEMORY_LIMIT`) is not the one that
     * matters: the widget's requests are not admin requests.
     */
    private static function frontLimit(): int
    {
        $configured = get_cfg_var('memory_limit');
        $ini = wp_convert_hr_to_bytes(is_string($configured) && '' !== $configured ? $configured : '128M');
        $wordpress = defined('WP_MEMORY_LIMIT') ? wp_convert_hr_to_bytes((string) constant('WP_MEMORY_LIMIT')) : $ini;
        if ($ini <= 0 || $wordpress <= 0) {
            return -1;
        }

        return max($ini, $wordpress);
    }
}
