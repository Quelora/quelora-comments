<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Admin;

use Quelora\Comments\Extensions\Gamification\Api\Documents;
use Quelora\Comments\Extensions\Gamification\Api\MemberState;
use Quelora\Comments\Extensions\Gamification\Engine\Catalog;
use Quelora\Comments\Extensions\Gamification\Engine\Changes;
use Quelora\Comments\Extensions\Gamification\Engine\Ledger;
use Quelora\Comments\Extensions\Gamification\Engine\LedgerRow;
use Quelora\Comments\Extensions\Gamification\Engine\Members;
use Quelora\Comments\Extensions\Gamification\Engine\ProfileStore;
use Quelora\Comments\Extensions\Gamification\Engine\SiteCalendar;
use Quelora\Comments\Extensions\Gamification\Engine\Totals;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\ListPage;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Throwable;
use WP_REST_Request;
use WP_REST_Response;

/**
 * One member's gamification, for the administrator (specs/gamification.md §6.7–§6.10). A member is named by profile
 * `_id` or `author`; only members of a WordPress account who were not erased exist here (the only ones who earn).
 *
 * - `GET /gamification/ledger/{author}?page=1&limit=20`: the member's ledger, newest first.
 * - `POST /gamification/adjustment` `{profileId, amount, description}`: adds or takes coins (an `ADJUSTMENT` row for
 *   both signs, G20); the balance may go negative.
 * - `POST /gamification/level/assign` `{profileId, levelId, reason}`: moves the member's XP into the level's range
 *   with an `ADJUSTMENT` row of the difference, so the level follows from the points and the engine keeps it (G14).
 * - `GET /gamification/status/{author}`: the member's state as `/gamification/me` answers it (§5.2).
 *
 * The writes run in one transaction that locks the member's gamification row first, as the tick and the claims do
 * (§4.4), so they serialize with them; the row is created when the member never earned anything.
 */
final class MembersController extends AdminController
{
    public const LEDGER = '/gamification/ledger/(?P<author>[^/]+)';
    public const ADJUSTMENT = '/gamification/adjustment';
    public const ASSIGN = '/gamification/level/assign';
    public const STATUS = '/gamification/status/(?P<author>[^/]+)';

    /** Largest adjustment either way (§6.8). */
    private const MAX_AMOUNT = 1_000_000_000;

    private const DEFAULT_DESCRIPTION = 'Manual Balance Adjustment';

    public function __construct(
        private Members $members,
        private AdminTables $tables,
        private MemberState $state,
        private Catalog $catalog,
        private ProfileStore $profiles,
        private Ledger $ledger,
        private Totals $totals,
        private Transaction $transaction,
        private SiteCalendar $calendar,
        private ObjectIdGenerator $ids,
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
                self::LEDGER,
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->ledger($request)
            ),
            new AdminRoute(
                'POST',
                self::ADJUSTMENT,
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->adjust($request)
            ),
            new AdminRoute(
                'POST',
                self::ASSIGN,
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->assign($request)
            ),
            new AdminRoute(
                'GET',
                self::STATUS,
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->status($request)
            ),
        ];
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function ledger(WP_REST_Request $request): WP_REST_Response
    {
        $member = $this->members->named(Input::path($request, 'author'));
        if (null === $member) {
            return Invalid::notFound('Profile not found')->response();
        }
        $page = ListPage::of($request->get_query_params(), 20);
        $total = $this->tables->ledgerCount($member['_id']);
        $rows = $total > $page->offset()
            ? $this->tables->ledgerPage($member['_id'], $page->offset(), $page->limit)
            : [];

        return $this->json([
            'data' => array_map(static fn (array $row): array => Documents::ledgerRow($row, $member), $rows),
            'pagination' => [
                'total' => $total,
                'page' => $page->page,
                'limit' => $page->limit,
                'pages' => $page->totalPages($total),
            ],
        ]);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws Throwable
     */
    private function adjust(WP_REST_Request $request): WP_REST_Response
    {
        $body = Input::body($request);
        try {
            $amount = Fields::integer($body['amount'] ?? null, -self::MAX_AMOUNT, self::MAX_AMOUNT, 'Invalid amount');
            if (0 === $amount) {
                throw new Invalid('Invalid amount');
            }
            $description = Fields::optionalText($body['description'] ?? null, 191, 'Invalid description')
                ?? self::DEFAULT_DESCRIPTION;
            $member = $this->member($body['profileId'] ?? null);
        } catch (Invalid $invalid) {
            return $invalid->response();
        }
        $profileId = $member['_id'];
        $now = $this->now();
        $levels = $this->catalog->ladder();
        $this->transaction->run(function () use ($profileId, $amount, $description, $levels, $now): void {
            $profile = $this->profiles->lock($profileId, $this->calendar->month($now), $now);
            $row = new LedgerRow(
                $this->ids->generate(),
                $profileId,
                $amount,
                0,
                LedgerRow::ADJUSTMENT,
                LedgerRow::SOURCE_ADMIN,
                null,
                $description,
                $now
            );
            $this->ledger->insert($row);
            $changes = new Changes($profile->streak);
            $changes->add($row, true);
            $this->totals->settle($profile, $changes, $now, $this->calendar->month($now), $levels);
        });

        return $this->json(['success' => true]);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws Throwable
     */
    private function assign(WP_REST_Request $request): WP_REST_Response
    {
        $body = Input::body($request);
        try {
            $reason = Fields::optionalText($body['reason'] ?? null, 150, 'Invalid reason') ?? 'Admin Override';
            $member = $this->member($body['profileId'] ?? null);
            $levels = $this->catalog->ladder();
            $level = $levels->byId(Input::objectId($body['levelId'] ?? null));
            if (null === $level) {
                throw Invalid::notFound('Level not found');
            }
        } catch (Invalid $invalid) {
            return $invalid->response();
        }
        $profileId = $member['_id'];
        $now = $this->now();
        $this->transaction->run(function () use ($profileId, $level, $levels, $reason, $now): void {
            $month = $this->calendar->month($now);
            $profile = $this->profiles->lock($profileId, $month, $now);
            $next = null;
            foreach ($levels->all() as $candidate) {
                if ($candidate->minPoints > $level->minPoints) {
                    $next = $candidate;
                    break;
                }
            }
            $points = $profile->lifetimePoints;
            $target = match (true) {
                $points < $level->minPoints => $level->minPoints,
                null !== $next && $points >= $next->minPoints => $next->minPoints - 1,
                default => $points,
            };
            $changes = new Changes($profile->streak);
            if ($target !== $points) {
                $row = new LedgerRow(
                    $this->ids->generate(),
                    $profileId,
                    0,
                    $target - $points,
                    LedgerRow::ADJUSTMENT,
                    LedgerRow::SOURCE_ADMIN,
                    $level->id,
                    'Level Changed manually: ' . $reason,
                    $now
                );
                $this->ledger->insert($row);
                $changes->add($row, true);
            }
            $this->totals->settle($profile, $changes, $now, $month, $levels);
        });

        return $this->json(['success' => true]);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function status(WP_REST_Request $request): WP_REST_Response
    {
        $member = $this->members->named(Input::path($request, 'author'));
        if (null === $member) {
            return $this->json(['message' => 'User not found'], 404);
        }

        return $this->json(['success' => true, 'status' => $this->state->of($member['_id'], null, $this->now())]);
    }

    /**
     * The member a body's `profileId` names.
     *
     * @return array{_id: string, name: string, picture: string}
     * @throws Invalid 404 when it names nobody.
     * @throws DatabaseError
     */
    private function member(mixed $profileId): array
    {
        $member = is_string($profileId) && '' !== $profileId ? $this->members->named($profileId) : null;
        if (null === $member) {
            throw Invalid::notFound('User not found');
        }

        return $member;
    }

    /**
     * Now, in stored form.
     */
    private function now(): string
    {
        return SqlDateTime::fromMilliseconds($this->clock->milliseconds());
    }
}
