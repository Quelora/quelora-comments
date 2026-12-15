<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Admin;

use DateTimeImmutable;
use DateTimeZone;
use Quelora\Comments\Extensions\Gamification\Api\MemberState;
use Quelora\Comments\Extensions\Gamification\Engine\SiteCalendar;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\ApiDate;
use Quelora\Comments\Infrastructure\Http\Input;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET /gamification/economy?from=&to=` (specs/gamification.md §6.3): coins in circulation and XP earned overall,
 * then the coins minted and burned over a range of whole site days (default: the last 30 days and today; at most
 * 366), in total and per day. Every negative movement counts as burned and every positive one as minted (the cloud
 * counted only some types and mixed time zones, G21). Two statements whatever the range.
 */
final class EconomyController extends AdminController
{
    public const PATH = '/gamification/economy';

    /** Days of the default range before today. */
    private const DEFAULT_DAYS = 30;

    /** Days a range may span. */
    private const MAX_DAYS = 366;

    public function __construct(
        private AdminTables $tables,
        private MemberState $state,
        private SiteCalendar $calendar,
        private DateTimeZone $zone,
        private Clock $clock
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                self::PATH,
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->economy($request)
            ),
        ];
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function economy(WP_REST_Request $request): WP_REST_Response
    {
        try {
            $today = $this->calendar->day(SqlDateTime::fromMilliseconds($this->clock->milliseconds()));
            $to = $this->day(Input::query($request, 'to')) ?? $today;
            $from = $this->day(Input::query($request, 'from')) ?? $this->daysBefore($to, self::DEFAULT_DAYS);
            $days = [];
            for ($day = $from; $day <= $to; $day = $this->calendar->nextDay($day)) {
                if (count($days) >= self::MAX_DAYS) {
                    throw new Invalid('Date range too long');
                }
                $days[$day] = ['date' => $day, 'minted' => 0, 'burned' => 0];
            }
            if ([] === $days) {
                throw new Invalid('Invalid date range');
            }
        } catch (Invalid $invalid) {
            return $invalid->response();
        }
        [$circulation, $minted] = $this->tables->totals();
        $flow = ['minted_period' => 0, 'burned_period' => 0, 'transactions_period' => 0];
        $start = $this->calendar->bounds($from)[0];
        $end = $this->calendar->bounds($to)[1];
        foreach ($this->tables->flows($start, $end) as $bucket) {
            $day = $this->calendar->day(SqlDateTime::fromMilliseconds($bucket['start'] * 1000));
            if (!isset($days[$day])) {
                continue;
            }
            $days[$day]['minted'] += $bucket['minted'];
            $days[$day]['burned'] += $bucket['burned'];
            $flow['minted_period'] += $bucket['minted'];
            $flow['burned_period'] += $bucket['burned'];
            $flow['transactions_period'] += $bucket['count'];
        }

        return $this->json([
            'success' => true,
            'stats' => [
                'currency' => $this->state->currency(),
                'totalCirculation' => $circulation,
                'totalLifetimeMinted' => $minted,
                'flowStats' => $flow,
                'dailyStats' => array_values($days),
            ],
        ]);
    }

    /**
     * The site day a `from` or `to` value names: a `YYYY-MM-DD` day as it is, an instant by its site day; null when
     * absent.
     *
     * @throws Invalid When it is not a date.
     */
    private function day(?string $value): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (1 === preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $this->zone);
            if (false !== $date && $date->format('Y-m-d') === $value) {
                return $value;
            }
            throw new Invalid('Invalid date range');
        }
        $instant = ApiDate::toSql($value);
        if (null === $instant) {
            throw new Invalid('Invalid date range');
        }

        return $this->calendar->day($instant);
    }

    /**
     * The site day a number of days before another.
     */
    private function daysBefore(string $day, int $days): string
    {
        for ($i = 0; $i < $days; ++$i) {
            $day = $this->calendar->previousDay($day);
        }

        return $day;
    }
}
