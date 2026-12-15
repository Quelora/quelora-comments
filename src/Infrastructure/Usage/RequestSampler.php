<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Usage;

use Closure;
use WP_REST_Request;

/**
 * Measures one in N requests of the plugin's REST namespace (specs/usage-capacity.md §3.1): the time from WordPress
 * handing the request to the route (`rest_request_before_callbacks`, before the permission check) to the route's
 * answer (`rest_request_after_callbacks`), the database queries in between, and the request's peak memory so far.
 * A measured request counts for N requests of its route family, so the hour's row estimates the volume; the overdue
 * of the job queue's every-minute WP-Cron event is read at the same time.
 *
 * Every other request costs a prefix check and one random draw. Nothing is kept of the request but its family and
 * whether it writes: no path, no IP address, no member.
 */
final class RequestSampler
{
    /** The filter of N (one request in N is measured): 0 measures none; at most MAX_RATE. */
    public const RATE_FILTER = 'quelora_comments_usage_sample_rate';

    /** One request in this many is measured by default. */
    public const DEFAULT_RATE = 10;

    /** The largest N a filter may set. */
    public const MAX_RATE = 1000;

    /** @var array{route: string, metric: string, rate: int, started: int|float, queries: int}|null */
    private ?array $open = null;

    /** @var Closure(): int */
    private Closure $rate;

    /** @var Closure(int): bool */
    private Closure $draw;

    /** @var Closure(): int */
    private Closure $queries;

    /** @var Closure(): ?int */
    private Closure $overdue;

    /** @var Closure(): int */
    private Closure $memory;

    /**
     * @param UsageBuffer         $buffer  Where the measures go.
     * @param Closure(): int      $rate    N, as the filter gives it (rate()).
     * @param Closure(int): bool  $draw    Whether this request is the one in N (a random draw in production).
     * @param Closure(): int      $queries The number of database queries the request ran so far.
     * @param Closure(): ?int     $overdue Seconds the queue's every-minute event is overdue; null when unscheduled.
     * @param Closure(): int      $memory  The request's peak memory so far, in bytes.
     */
    public function __construct(
        private UsageBuffer $buffer,
        Closure $rate,
        Closure $draw,
        Closure $queries,
        Closure $overdue,
        Closure $memory
    ) {
        $this->rate = $rate;
        $this->draw = $draw;
        $this->queries = $queries;
        $this->overdue = $overdue;
        $this->memory = $memory;
    }

    /**
     * N from the filter's value: an integer from 0 (off) to MAX_RATE; the default when it is not a number.
     */
    public static function rate(mixed $value): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value)) && !is_float($value)) {
            return self::DEFAULT_RATE;
        }

        return max(0, min(self::MAX_RATE, (int) $value));
    }

    /**
     * Opens the measure of a drawn request of the namespace (`rest_request_before_callbacks`); the response is
     * returned unchanged.
     *
     * @param mixed $response What the earlier filters returned.
     * @param mixed $handler  The route's handler.
     * @param mixed $request  The request.
     */
    public function before(mixed $response, mixed $handler = null, mixed $request = null): mixed
    {
        if (null !== $this->open || !$request instanceof WP_REST_Request) {
            return $response;
        }
        $route = $request->get_route();
        $family = RouteFamily::of($route);
        if (null === $family) {
            return $response;
        }
        $rate = ($this->rate)();
        if ($rate < 1 || !($this->draw)($rate)) {
            return $response;
        }
        $this->open = [
            'route' => $route,
            'metric' => UsageMetric::rest($family, RouteFamily::writes($request->get_method())),
            'rate' => $rate,
            'started' => hrtime(true),
            'queries' => ($this->queries)(),
        ];

        return $response;
    }

    /**
     * Closes the open measure when this is its request (`rest_request_after_callbacks`) and adds it to the buffer;
     * the response is returned unchanged.
     *
     * @param mixed $response The route's answer.
     * @param mixed $handler  The route's handler.
     * @param mixed $request  The request.
     */
    public function after(mixed $response, mixed $handler = null, mixed $request = null): mixed
    {
        if (null === $this->open || !$request instanceof WP_REST_Request) {
            return $response;
        }
        if ($request->get_route() !== $this->open['route']) {
            return $response;
        }
        $open = $this->open;
        $this->open = null;
        $this->buffer->add(new UsageDelta(
            $open['metric'],
            events: $open['rate'],
            samples: 1,
            timeUs: max(0, intdiv((int) (hrtime(true) - $open['started']), 1000)),
            queries: max(0, ($this->queries)() - $open['queries']),
            peak: intdiv(max(0, ($this->memory)()), 1024)
        ));
        $overdue = ($this->overdue)();
        if (null !== $overdue) {
            $this->buffer->add(new UsageDelta(UsageMetric::CRON_OVERDUE, samples: 1, units: $overdue, peak: $overdue));
        }

        return $response;
    }
}
