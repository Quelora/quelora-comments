<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Api;

use Closure;
use Quelora\Comments\Extensions\Gamification\Claims\ClaimRefused;
use Quelora\Comments\Extensions\Gamification\Claims\Claims;
use Quelora\Comments\Extensions\Gamification\Engine\Catalog;
use Quelora\Comments\Extensions\Gamification\Engine\Members;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use Throwable;
use WP_REST_Response;

/**
 * `POST /gamification/claim` (specs/gamification.md §5.4): a member claims their streak reward or a completed quest.
 * Body `{"type": "streak"}` or `{"type": "quest", "id": "<quest _id>"}`; the answer is what was paid and the
 * member's new state (§5.2).
 *
 * The token is required (§5.1). A refusal answers `400 {"success": false, "message": <the cloud's text>}`, never
 * 401, which would log the widget out; an unexpected failure answers `500 {"message": "Internal Server Error"}`.
 */
final class ClaimController extends Controller
{
    public const PATH = '/gamification/claim';

    /** @var Closure(string): void */
    private Closure $report;

    /**
     * @param Closure(string): void $report Receives a line about an unexpected failure (no personal data).
     */
    public function __construct(
        private Members $members,
        private Catalog $catalog,
        private Claims $claims,
        private MemberState $state,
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
                'POST',
                self::PATH,
                fn (ApiRequest $request): WP_REST_Response => $this->claim($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * Pays the claim, or says why not.
     */
    private function claim(ApiRequest $request): WP_REST_Response
    {
        try {
            $reader = $this->members->reader($request->requireUser()->author);
            $profileId = $reader->profileId;
            if (null === $profileId) {
                return self::refused(ClaimRefused::NO_PROFILE);
            }
            $body = Input::body($request->wp);
            $type = $body['type'] ?? null;
            if ('streak' !== $type && 'quest' !== $type) {
                return self::refused(ClaimRefused::INVALID_TYPE);
            }
            $now = SqlDateTime::fromMilliseconds($this->clock->milliseconds());
            $levels = $this->catalog->levelRows();
            $ladder = Catalog::ladderOf($levels);
            $reward = 'streak' === $type
                ? $this->claims->streak($profileId, $ladder, $now)
                : $this->claims->quest($profileId, Input::objectId($body['id'] ?? null), $ladder, $now);

            return $this->json([
                'success' => true,
                'rewardAmount' => $reward->coins,
                'rewardXp' => $reward->xp,
                'newState' => $this->state->of($profileId, $levels, $now, $reader->language),
            ]);
        } catch (ClaimRefused $refused) {
            return self::refused($refused->getMessage());
        } catch (Throwable $failure) {
            ($this->report)(sprintf(
                'Quelora Comments: gamification claim failed (%s at %s:%d)',
                get_class($failure),
                $failure->getFile(),
                $failure->getLine()
            ));

            return $this->message(500, 'Internal Server Error');
        }
    }

    /**
     * A business refusal (§5.1).
     */
    private static function refused(string $message): WP_REST_Response
    {
        return new WP_REST_Response(['success' => false, 'message' => $message], 400);
    }
}
