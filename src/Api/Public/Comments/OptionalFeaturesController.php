<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Comments;

use Quelora\Comments\Domain\Moderation\ThreadModerators;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Audio\AudioRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostVisibility;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use Quelora\Comments\Integrations\Translation\CommentTranslator;
use Quelora\Comments\Integrations\Translation\TranslationFailure;
use Quelora\Comments\Integrations\Translation\TranslationUnavailable;
use WP_REST_Response;

/**
 * `GET /comments/{entity}/comment/{comment}/translate` and `GET /comments/audio/{comment}` (specs/public-api.md
 * §5.7, §5.8): features that need a provider or stored data.
 *
 * Translation (decision D83) answers `{translation}` in the reader's language (ReaderLanguage) through the site's
 * provider, stored per comment and language. Without a provider set up it answers 503 "Translation is not
 * available." (§5.7's recommendation; the recorded 500 was the reference stack's missing provider); a provider
 * failure is the original's 500 in shape C, with a fixed message instead of the provider's. A comment that is not
 * visible is not found: the original translated deleted and hidden comments too, which would give their text away.
Neither is a comment of a post that is not public (trashed, draft, private or password-protected), which the thread
routes do not show either.
 *
 * A translation is a read that may cost a provider call and stores no row of the reader's (a failed one stores
 * nothing and is asked again): without a persistent object cache each request is counted in the rate events table
 * (decision D88).
 *
 * Audio (plan specs/audio-comments.md §8.1) answers `{audio, commentId}`, the recording as the widget sent it, for a
 * visible comment of a public post, to any member (the route needs an account, as the original's did). A held or
 * hidden comment's recording is served only to a reader who may moderate from the thread now (ThreadModerators:
 * the switch, `moderate_comments`, an unbanned profile); a comment its author deleted has none. Everyone else gets
 * the original's 404 bodies, which do not tell a held comment from a missing one.
 */
final class OptionalFeaturesController extends Controller
{
    /** Shape C message of a provider failure. */
    public const TRANSLATION_FAILED = 'Translation failed.';

    /**
     * @param CommentRepository $comments   The comment.
     * @param PostRepository    $posts      The comment's post, which must be public.
     * @param CommentTranslator $translator Translations through the site's provider.
     * @param ReaderLanguage    $readers    The language a reader gets.
     * @param AudioRepository|null  $audios     The recordings; null answers the original's 404 for every comment.
     * @param ThreadModerators|null $moderators Who may hear held and hidden recordings; null for nobody.
     */
    public function __construct(
        private CommentRepository $comments,
        private PostRepository $posts,
        private CommentTranslator $translator,
        private ReaderLanguage $readers,
        private ?AudioRepository $audios = null,
        private ?ThreadModerators $moderators = null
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
                '/comments/(?P<entity>[^/]+)/comment/(?P<comment>[^/]+)/translate',
                fn (ApiRequest $request): WP_REST_Response => $this->translate($request),
                auth: Route::AUTH_REQUIRED,
                rateEvents: true
            ),
            new Route(
                'GET',
                '/comments/audio/(?P<comment>[^/]+)',
                fn (ApiRequest $request): WP_REST_Response => $this->audio($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `translateComment`.
     *
     * @throws DatabaseError
     */
    private function translate(ApiRequest $request): WP_REST_Response
    {
        $id = Input::objectId(Input::path($request->wp, 'comment'));
        if (null === $id) {
            return $this->message(400, 'Invalid comment ID.');
        }
        $comment = $this->comments->findById($id);
        $post = null === $comment || !$comment->visible ? null : $this->posts->findById($comment->post);
        if (null === $post || !PostVisibility::isPublic($post)) {
            return $this->message(404, 'Comment not found.');
        }
        try {
            $translation = $this->translator->translate($comment, $this->readers->of($request->requireUser()));
        } catch (TranslationUnavailable) {
            return $this->message(503, 'Translation is not available.');
        } catch (TranslationFailure) {
            return $this->failure(self::TRANSLATION_FAILED);
        }

        return $this->json(['translation' => $translation]);
    }

    /**
     * `getCommentAudio`.
     *
     * @throws DatabaseError
     */
    private function audio(ApiRequest $request): WP_REST_Response
    {
        $id = Input::objectId(Input::path($request->wp, 'comment'));
        if (null === $id) {
            return $this->message(400, 'Invalid comment ID.');
        }
        $comment = $this->comments->findById($id);
        $post = null === $comment ? null : $this->posts->findById($comment->post);
        if (
            null === $comment
            || null === $post
            || !PostVisibility::isPublic($post)
            || $comment->deletedByAuthor()
            || (!$comment->visible && !$this->moderates($request))
        ) {
            return $this->message(404, 'Comment not found or not visible.');
        }
        if (!$comment->hasAudio) {
            return $this->message(404, 'This comment does not have an audio.');
        }
        $recording = $this->audios?->find($comment->id);
        if (null === $recording) {
            return $this->message(404, 'Audio not found for this comment.');
        }

        return $this->json(['audio' => $recording->audioData, 'commentId' => $comment->id]);
    }

    /**
     * Whether the reader may hear a held or hidden recording: a moderator in the thread, read now.
     *
     * @throws DatabaseError
     */
    private function moderates(ApiRequest $request): bool
    {
        return null !== $this->moderators && $this->moderators->allows($request->user);
    }
}
