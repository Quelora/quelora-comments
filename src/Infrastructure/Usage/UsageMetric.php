<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Usage;

/**
 * The names of the usage metrics (specs/usage-capacity.md §3). A metric is a fixed name, never built from input other
 * than a route family and the request's kind, so the table cannot hold an IP address, a member id or a path:
 *
 * - `rest.<family>.<read|write>`: the plugin's REST requests of one route family (RouteFamily), sampled;
 * - `spend.<service>`: calls to an outside service (ExternalSpend::SERVICES), every one counted;
 * - `cron.overdue`: how late the job queue's every-minute WP-Cron event was, seen by sampled requests;
 * - `jobs.backlog`: jobs due and waiting, read by the hourly event;
 * - `jobs.lateness`: how long the jobs started in the last hour waited after their time, read by the hourly event.
 */
final class UsageMetric
{
    /** The overdue of the queue's every-minute event, in seconds (units summed, peak). */
    public const CRON_OVERDUE = 'cron.overdue';

    /** Jobs due and waiting at the hourly reading (units summed, peak). */
    public const JOBS_BACKLOG = 'jobs.backlog';

    /** Seconds the jobs started in the hour waited after their time (units summed, peak). */
    public const JOBS_LATENESS = 'jobs.lateness';

    /** Prefix of the REST metrics. */
    public const REST = 'rest.';

    /** Prefix of the external spend metrics. */
    public const SPEND = 'spend.';

    /** Longest name the column takes. */
    private const MAX_LENGTH = 40;

    /**
     * The metric of a REST request.
     *
     * @param string $family One of RouteFamily::ALL.
     * @param bool   $write  Whether the request writes (any method but GET, HEAD and OPTIONS).
     */
    public static function rest(string $family, bool $write): string
    {
        return self::REST . $family . ($write ? '.write' : '.read');
    }

    /**
     * The metric of an outside service.
     *
     * @param string $service One of ExternalSpend::SERVICES.
     */
    public static function spend(string $service): string
    {
        return self::SPEND . $service;
    }

    /**
     * Whether a name is a metric of the table: lowercase ASCII words joined by dots, of a known kind.
     */
    public static function valid(string $metric): bool
    {
        if (strlen($metric) > self::MAX_LENGTH || 1 !== preg_match('/^[a-z_]+(\.[a-z_]+){1,2}$/', $metric)) {
            return false;
        }
        if (in_array($metric, [self::CRON_OVERDUE, self::JOBS_BACKLOG, self::JOBS_LATENESS], true)) {
            return true;
        }
        $parts = explode('.', $metric);
        if ('rest' === $parts[0]) {
            return 3 === count($parts) && in_array($parts[1], RouteFamily::ALL, true)
                && in_array($parts[2], ['read', 'write'], true);
        }

        return 'spend' === $parts[0] && 2 === count($parts) && in_array($parts[1], ExternalSpend::SERVICES, true);
    }
}
