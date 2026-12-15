<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Comments;

use Quelora\Comments\Domain\Profiles\Actors;
use Quelora\Comments\Domain\Reports\CommentReports;
use Quelora\Comments\Domain\Reports\ReportForm;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportRepository;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * `POST /comments/{entity}/comment/{comment}/report` (specs/public-api.md §5.6): reports a comment of any
 * visibility and, with `blockUser`, blocks its author. The path's `entity` is ignored, as in the original.
 *
 * Input is read and validated as ReportForm does (the original's 500 on invalid input). The reporter's profile is
 * created on first interaction, like the other writes; a banned one cannot report (decision D27).
 */
final class CommentReportsController extends Controller
{
    /**
     * @param Suspensions       $suspensions The ban check.
     * @param CommentRepository $comments    The reported comment.
     * @param ProfileRepository $profiles    The reported profile.
     * @param ReportRepository  $reports     The existing report, for validation.
     * @param Actors            $actors      The reporter's profile.
     * @param CommentReports    $writes      The report and the block.
     */
    public function __construct(
        private Suspensions $suspensions,
        private CommentRepository $comments,
        private ProfileRepository $profiles,
        private ReportRepository $reports,
        private Actors $actors,
        private CommentReports $writes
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
                '/comments/(?P<entity>[^/]+)/comment/(?P<comment>[^/]+)/report',
                fn (ApiRequest $request): WP_REST_Response => $this->report($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `reportComment`.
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
        $id = Input::objectId(Input::path($request->wp, 'comment'));
        if (null === $id) {
            return $this->message(400, 'Invalid comment ID.');
        }
        $comment = $this->comments->findById($id);
        if (null === $comment) {
            return $this->message(404, 'Comment not found.');
        }
        $reporter = $this->actors->ensure($user);
        $reported = $this->profiles->findById($comment->profileId);
        if (null === $reporter || null === $reported) {
            return $this->failure('Profile not found');
        }
        $form = ReportForm::fromBody(Input::body($request->wp));
        $invalid = $form->invalidity($this->reports, $comment->id, 'comment', $reporter->id);
        if (null !== $invalid) {
            return $this->failure($invalid);
        }
        $blocked = $this->writes->report(
            $comment,
            $reporter,
            $reported,
            $form->type,
            $form->observation,
            $form->source,
            $form->block
        );

        $answer = ['message' => 'Comment reported successfully.'];
        if ($form->blockAsked) {
            $answer['blocked'] = $form->blockedField($blocked);
        }

        return $this->json($answer);
    }
}
