<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Api;

use Closure;
use Quelora\Comments\Extensions\Gamification\Engine\Catalog;
use Quelora\Comments\Extensions\Gamification\Engine\Members;
use Quelora\Comments\Extensions\Gamification\Engine\ProfileStore;
use Quelora\Comments\Extensions\Gamification\Engine\SiteCalendar;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use Throwable;
use WP_REST_Response;

/**
 * The members' gamification reads (specs/gamification.md §5.2, §5.3, §5.5), registered only while the extension is
 * on and the site is local (§5.1):
 *
 * - `GET /gamification/me`: the caller's state; the zero state for a member who never earned anything.
 * - `GET /gamification/leaderboard?period=monthly|lifetime&limit=10`: the first members of the month or of all time
 *   (`limit` 1–50), and the caller's own row as `userRank` when they are ranked but not listed. The list is cached
 *   60 s per period, month and limit in a persistent object cache (decision D70); `userRank` is read per request.
 * - `GET /gamification/user/{author}/public`: a member's level, streak, XP and equipped frame, cached 60 s per profile
 *   version.
 *
 * Level names are in the caller's language when they are translated (§3.13), read with the caller's profile (one
 * read by the unique `author` key), and cached per language.
 *
 * Every route requires the token (§5.1); the answers are the caller's (`Cache-Control: private, no-store`, set by the
 * pipeline for authenticated requests). Reads only: no GET writes anything (G22).
 */
final class MemberReadsController extends Controller
{
    public const ME = '/gamification/me';
    public const LEADERBOARD = '/gamification/leaderboard';
    public const PUBLIC_STATS = '/gamification/user/(?P<memberId>[^/]+)/public';

    /** Seconds the leaderboard and a member's public stats are cached (§5.3, §5.5). */
    public const TTL = 60;

    /** The tag of every cached leaderboard: bumping it drops them all (an erasure, task 7.9). */
    public const LEADERBOARD_TAG = 'gamification:leaderboard';

    /** Members listed by default and at most (§5.3; unbounded in the cloud, G18). */
    private const DEFAULT_LIMIT = 10;
    private const MAX_LIMIT = 50;

    /** The level icon the cloud answers for every level (levels have none, G17). */
    private const LEVEL_ICON = '⭐';

    /** The level name when the site has no level (the cloud's fallback). */
    private const NO_LEVEL = 'Novice';

    /** @var Closure(string): void */
    private Closure $report;

    /** @var list<array<string, mixed>>|null The levels, read once per request. */
    private ?array $levelRows = null;

    /**
     * @param Closure(string): void $report Receives a line about an unexpected failure (no personal data).
     */
    public function __construct(
        private Members $members,
        private MemberState $state,
        private Catalog $catalog,
        private ProfileStore $profiles,
        private Leaderboard $leaderboard,
        private CacheService $cache,
        private SiteCalendar $calendar,
        private Clock $clock,
        Closure $report
    ) {
        $this->report = $report;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new Route(
                'GET',
                self::ME,
                fn (ApiRequest $request): WP_REST_Response => $this->guarded(
                    'state',
                    fn (): WP_REST_Response => $this->me($request)
                ),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'GET',
                self::LEADERBOARD,
                fn (ApiRequest $request): WP_REST_Response => $this->guarded(
                    'leaderboard',
                    fn (): WP_REST_Response => $this->leaderboard($request)
                ),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'GET',
                self::PUBLIC_STATS,
                fn (ApiRequest $request): WP_REST_Response => $this->guarded(
                    'public stats',
                    fn (): WP_REST_Response => $this->publicStats($request)
                ),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `GET /gamification/me`.
     *
     * @throws DatabaseError
     */
    private function me(ApiRequest $request): WP_REST_Response
    {
        $reader = $this->members->reader($request->requireUser()->author);

        return $this->json(
            null === $reader->profileId
                ? $this->state->zero(null, $this->now(), $reader->language)
                : $this->state->of($reader->profileId, null, $this->now(), $reader->language)
        );
    }

    /**
     * `GET /gamification/leaderboard`.
     *
     * @throws DatabaseError
     */
    private function leaderboard(ApiRequest $request): WP_REST_Response
    {
        $period = Leaderboard::LIFETIME === Input::query($request->wp, 'period')
            ? Leaderboard::LIFETIME
            : Leaderboard::MONTHLY;
        $limit = self::limit(Input::query($request->wp, 'limit'));
        $month = $this->calendar->month($this->now());
        $author = $request->requireUser()->author;
        // Level names in the caller's language (§3.13): one list per language in the cache.
        $language = $this->members->reader($author)->language;
        $list = $this->cache->remember(
            sprintf('gamification:leaderboard:%s:%s:%d:%s', $period, $month, $limit, $language),
            [self::LEADERBOARD_TAG],
            self::TTL,
            fn (): array => $this->entries($this->leaderboard->top($period, $month, $limit), $language)
        );
        $body = ['leaderboard' => $list];
        foreach ($list as $entry) {
            if ($entry['profile']['author'] === $author) {
                return $this->json($body);
            }
        }
        $caller = $this->leaderboard->caller($author, $period, $month);
        if (null !== $caller) {
            $rank = $this->leaderboard->rankOf($caller, $period, $month);
            $body['userRank'] = $this->entries([$caller], $language, $rank)[0];
        }

        return $this->json($body);
    }

    /**
     * `GET /gamification/user/{author}/public`.
     *
     * @throws DatabaseError
     */
    private function publicStats(ApiRequest $request): WP_REST_Response
    {
        $author = Input::path($request->wp, 'memberId');
        // The level name in the caller's language (§3.13): one copy per language in the cache.
        $caller = $request->requireUser()->author;
        $reader = $this->members->reader($caller);
        $language = $reader->language;
        // Another member's stats only while the leaderboard would show them: not banned, activity not hidden (S-25).
        $profileId = $author === $caller ? $reader->profileId : $this->members->publicIdOf($author);
        if (null === $profileId) {
            return $this->message(404, 'User stats not found');
        }

        return $this->json($this->cache->remember(
            'gamification:public:' . $profileId . ':' . $language,
            [CacheService::profile($profileId)],
            self::TTL,
            function () use ($author, $profileId, $language): array {
                $profile = $this->profiles->find($profileId);
                $points = $profile->lifetimePoints ?? 0;
                $rows = $this->catalog->levelRows();
                $levels = Catalog::ladderOf($rows);
                $level = $levels->levelFor($points) ?? $levels->lowest();
                $frame = $profile?->frame;
                $name = self::NO_LEVEL;
                foreach ($rows as $row) {
                    if (null !== $level && (string) $row['_id'] === $level->id) {
                        $name = (string) Documents::level($row, $language)['name'];
                    }
                }

                return [
                    'userId' => $author,
                    'level' => ['icon' => self::LEVEL_ICON, 'name' => $name],
                    'streak' => $profile?->streak->current ?? 0,
                    'lifetimePoints' => $points,
                    'activeFrame' => null === $frame ? null : ['assetUrl' => $frame],
                ];
            }
        ));
    }

    /**
     * Leaderboard entries of ranked rows (Leaderboard::top()), with each member's level by their XP (the lowest
     * level below every threshold; null without levels).
     *
     * @param list<array<string, mixed>> $rows
     * @param string                     $language The caller's language, for the level names (§3.13).
     * @param int                        $first    The rank of the first row.
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function entries(array $rows, string $language, int $first = 1): array
    {
        if ([] === $rows) {
            return [];
        }
        $levels = [];
        $this->levelRows ??= $this->catalog->levelRows();
        foreach ($this->levelRows as $row) {
            $levels[(string) $row['_id']] = $row;
        }
        $ladder = Catalog::ladderOf(array_values($levels));
        $entries = [];
        foreach ($rows as $index => $row) {
            $level = $ladder->levelFor((int) $row['lifetimePoints']) ?? $ladder->lowest();
            $entry = [
                'rank' => $first + $index,
                'profile' => [
                    '_id' => (string) $row['_id'],
                    'author' => (string) $row['author'],
                    'name' => (string) $row['name'],
                    'picture' => (string) $row['picture'],
                ],
                'points' => (int) $row['points'],
                'level' => null,
            ];
            if (null !== $level) {
                $stored = $levels[$level->id];
                $entry['level'] = ['_id' => $level->id, 'name' => Documents::level($stored, $language)['name']];
                if (null !== $stored['avatarFrameUrl']) {
                    $entry['level']['avatarFrameUrl'] = (string) $stored['avatarFrameUrl'];
                }
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * The `limit` query value: a whole number clamped to 1–50, 10 when absent or not a number.
     */
    private static function limit(?string $value): int
    {
        if (null === $value || 1 !== preg_match('/^-?\d{1,9}$/D', $value)) {
            return self::DEFAULT_LIMIT;
        }

        return max(1, min(self::MAX_LIMIT, (int) $value));
    }

    /**
     * Now, in stored form.
     */
    private function now(): string
    {
        return SqlDateTime::fromMilliseconds($this->clock->milliseconds());
    }

    /**
     * Runs a read; an unexpected failure is logged (class and place) and answers `500 {"message": "Internal Server
     * Error"}` (§5.1).
     *
     * @param Closure(): WP_REST_Response $work
     */
    private function guarded(string $what, Closure $work): WP_REST_Response
    {
        try {
            return $work();
        } catch (Throwable $failure) {
            ($this->report)(sprintf(
                'Quelora Comments: gamification %s failed (%s at %s:%d)',
                $what,
                get_class($failure),
                $failure->getFile(),
                $failure->getLine()
            ));

            return $this->message(500, 'Internal Server Error');
        }
    }
}
