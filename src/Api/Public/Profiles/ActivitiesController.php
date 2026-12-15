<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Profiles;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Quelora\Comments\Domain\Follows\FollowRelations;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRepository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Http\ApiDate;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use Quelora\Comments\Infrastructure\Text\JsDate;
use WP_REST_Response;

/**
 * `GET /profile/following/activities` (specs/public-api.md §6): the notifications feed the widget polls, the 50
 * newest activities of the last 30 days that others addressed to the caller or, while following is on, that the
 * members the caller follows did (decision D89; ActivityRepository::feed() says which).
 *
 * `since` asks for newer items, `lastActivityTime` (used only without `since`) for older ones. A date that does not
 * parse answers the original's 500. A caller without a profile has had nothing addressed to them: the feed is empty
 * (the original answered 404 for a profile it could not find).
 */
final class ActivitiesController extends Controller
{
    /**
     * @param UserProfiles       $viewers    The caller's existing profile.
     * @param ActivityRepository $activities The feed.
     * @param FollowRelations    $relations  Whether following is on.
     */
    public function __construct(
        private UserProfiles $viewers,
        private ActivityRepository $activities,
        private FollowRelations $relations
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new Route(
                'GET',
                '/profile/following/activities',
                fn (ApiRequest $request): WP_REST_Response => $this->feed($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `getActivities`.
     *
     * @throws DatabaseError
     */
    private function feed(ApiRequest $request): WP_REST_Response
    {
        $since = Input::query($request->wp, 'since');
        $before = null === $since ? Input::query($request->wp, 'lastActivityTime') : null;
        $after = null === $since ? null : self::storedDate($since);
        $until = null === $before ? null : self::storedDate($before);
        if (false === $after || false === $until) {
            return $this->json(['status' => 'error', 'message' => 'Internal server error.'], 500);
        }
        $viewer = $this->viewers->find($request->requireUser()->userId);
        $rows = null === $viewer
            ? []
            : $this->activities->feed(
                $viewer->id,
                $this->relations->enabled(),
                ActivityRepository::FEED_SIZE,
                $after,
                $until
            );
        $items = array_map(static fn (ActivityRecord $row): array => self::item($row), $rows);

        return $this->json([
            'status' => 'ok',
            'activities' => $items,
            'lastActivityTime' => [] === $items ? null : $items[count($items) - 1]['created_at'],
        ]);
    }

    /**
     * The stored `datetime(3)` of a date the client sent, or false when JavaScript's `new Date()` would not parse
     * it (Mongoose's cast error).
     */
    private static function storedDate(string $value): string|false
    {
        if (!JsDate::parses($value)) {
            return false;
        }
        try {
            $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Exception) {
            return false;
        }

        return SqlDateTime::fromMilliseconds((int) $date->format('Uv'));
    }

    /**
     * One feed item (`profileController.js:721-728`).
     *
     * @return array<string, mixed>
     */
    private static function item(ActivityRecord $row): array
    {
        $actor = null === $row->picture ? [] : ['picture' => $row->picture];
        $item = [
            '_id' => $row->id,
            'action_type' => $row->actionType,
            'author' => $actor + ['author_username' => $row->authorUsername, 'author' => $row->author],
        ];
        if (null !== $row->targetType) {
            $item['entity'] = [
                'type' => $row->targetType,
                'id' => $row->targetId,
                'preview' => $row->targetPreview ?? '',
                'author' => $row->targetAuthor,
            ];
        }

        return $item + [
            'created_at' => ApiDate::fromSql($row->createdAt),
            'references' => [
                'profileId' => $row->referencesProfileId,
                'replyId' => $row->referencesReplyId,
                'commentId' => $row->referencesCommentId,
                'entity' => $row->referencesEntity,
            ],
        ];
    }
}
