<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Profiles;

use Quelora\Comments\Api\Public\Comments\Suspensions;
use Quelora\Comments\Domain\Profiles\Actors;
use Quelora\Comments\Domain\Profiles\ProfileDirectory;
use Quelora\Comments\Domain\Reports\MemberReports;
use Quelora\Comments\Domain\Reports\ReportForm;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportRepository;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * `POST /profile/{userId}/report` (specs/public-api.md §6): reports a member and, with `blockUser`, blocks them.
 *
 * Input is validated as ReportForm does (the original's 500 on invalid input, as for comment reports). An unknown
 * member answers 404 instead of the original's 500 (decision D31). A banned member cannot report (decision D27).
 */
final class MemberReportsController extends Controller
{
    /**
     * @param Suspensions      $suspensions The ban check.
     * @param Actors           $actors      The reporter's profile, created when missing.
     * @param ProfileDirectory $directory   The reported member.
     * @param ReportRepository $reports     The existing report, for validation.
     * @param MemberReports    $writes      The report and the block.
     */
    public function __construct(
        private Suspensions $suspensions,
        private Actors $actors,
        private ProfileDirectory $directory,
        private ReportRepository $reports,
        private MemberReports $writes
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new Route(
                'POST',
                '/profile/(?P<userId>[^/]+)/report',
                fn (ApiRequest $request): WP_REST_Response => $this->report($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `reportMember`.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function report(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        $suspended = $this->suspensions->refusal($user);
        if (null !== $suspended) {
            return $suspended;
        }
        $memberId = Input::path($request->wp, 'userId');
        if ($memberId === $user->author) {
            return $this->message(400, 'Cannot report yourself.');
        }
        $reported = $this->directory->byAuthor($memberId);
        $reporter = null === $reported ? null : $this->actors->ensure($user);
        if (null === $reported || null === $reporter) {
            return $this->message(404, 'Profile not found.');
        }
        if ($reported->id === $reporter->id) {
            return $this->message(400, 'Cannot report yourself.');
        }
        $form = ReportForm::fromBody(Input::body($request->wp));
        $invalid = $form->invalidity($this->reports, $reported->id, 'profile', $reporter->id);
        if (null !== $invalid) {
            return $this->failure($invalid);
        }
        $blocked = $this->writes->report($reporter, $reported, $form);

        // `blocked` only when `blockUser` was sent (recorded: public/profile/report-with-block).
        $answer = ['message' => 'Member reported successfully.'];
        if ($form->blockAsked) {
            $answer['blocked'] = $form->blockedField($blocked);
        }

        return $this->json($answer);
    }
}
