<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Comments;

use Quelora\Comments\Domain\Comments\Audio\AudioCheck;
use Quelora\Comments\Domain\Comments\Audio\AudioClip;
use Quelora\Comments\Domain\Comments\Audio\AudioSettings;
use Quelora\Comments\Domain\Comments\CommentPipeline;
use Quelora\Comments\Domain\Comments\CommentSender;
use Quelora\Comments\Domain\Comments\CommentWrites;
use Quelora\Comments\Domain\Comments\Refusal;
use Quelora\Comments\Domain\Profiles\Actors;
use Quelora\Comments\Extensions\ProfileDecorations;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use WP_REST_Response;

/**
 * `POST /comments/{entity}/comment` and `POST /comments/{entity}/comment/{comment}/reply` (specs/public-api.md §5.1,
 * §5.2). Both need an account (decision D68) and pass the captcha when the site enables it.
 *
 * Order: ban (D27), the pipeline (§5.0, with the disallowed keys and the spam filter, which get the writer and the
 * request's origin), the parent of a reply, then the writer's profile, created on first interaction. A reply's
 * parent must be visible and on the same post, the hardening §5.2 recommends (Q15); the original accepted any
 * existing comment.
 *
 * Audio comments (plan specs/audio-comments.md §4, §6): a request with `audio` is checked in the pipeline's step before
 * the spam filter and the providers (AudioCheck: offered on the post, the hash, a WebM recording, the seal, the
 * length), then stored **held** for a moderator with its recording, whoever sends it: no role and no setting skips
 * the hold. It answers 201 with `pending: true` and the comment as stored (`visible: false`).
 *
 * Without a persistent object cache, a request that stores no comment (refused by the captcha, the moderation or
 * the toxicity check, after possibly asking their providers) is counted in the rate events table (decision D88); a
 * stored comment is counted by its row.
 */
final class NewCommentsController extends Controller
{
    /**
     * @param Suspensions       $suspensions The ban check.
     * @param CommentPipeline   $pipeline    The text checks.
     * @param CommentRepository $comments    Reply parents.
     * @param Actors            $actors      The writer's profile.
     * @param CommentWrites     $writes      The write and its side effects.
     * @param ProfileDecorations|null $decorations The enabled extensions' profile fields; null for none.
     * @param SitePostConfigStore|null $postDefaults The site's post defaults, whose `audio` block holds the site
     *                                          switch; null refuses every recording (not offered).
     */
    public function __construct(
        private Suspensions $suspensions,
        private CommentPipeline $pipeline,
        private CommentRepository $comments,
        private Actors $actors,
        private CommentWrites $writes,
        private ?ProfileDecorations $decorations = null,
        private ?SitePostConfigStore $postDefaults = null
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
                '/comments/(?P<entity>[^/]+)/comment',
                fn (ApiRequest $request): WP_REST_Response => $this->create($request, false),
                auth: Route::AUTH_REQUIRED,
                captcha: true,
                rateEvents: true
            ),
            new Route(
                'POST',
                '/comments/(?P<entity>[^/]+)/comment/(?P<comment>[^/]+)/reply',
                fn (ApiRequest $request): WP_REST_Response => $this->create($request, true),
                auth: Route::AUTH_REQUIRED,
                captcha: true,
                rateEvents: true
            ),
        ];
    }

    /**
     * `addComment` and `addReply`.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function create(ApiRequest $request, bool $isReply): WP_REST_Response
    {
        $user = $request->requireUser();
        $suspended = $this->suspensions->refusal($user);
        if (null !== $suspended) {
            return $suspended;
        }
        $entity = Input::objectId(Input::path($request->wp, 'entity'));
        $parentId = $isReply ? Input::objectId(Input::path($request->wp, 'comment')) : null;
        $ids = null !== $entity && (!$isReply || null !== $parentId);
        $body = Input::body($request->wp);
        $text = $body['text'] ?? null;
        $audio = null;
        $draft = $this->pipeline->check(
            $text,
            $ids ? $entity : null,
            $isReply,
            new CommentSender(
                $user->userId,
                $request->ip,
                (string) $request->wp->get_header('user_agent'),
                (string) $request->wp->get_header('referer')
            ),
            true,
            AudioCheck::requested($body['audio'] ?? null)
                ? function (array $config) use ($body, $text, &$audio): ?Refusal {
                    $checked = AudioCheck::check(
                        $body['audio'],
                        $body['hash'] ?? null,
                        $text,
                        AudioSettings::forPost($this->postDefaults?->current() ?? [], $config)
                    );
                    if ($checked instanceof Refusal) {
                        return $checked;
                    }
                    $audio = $checked;

                    return null;
                }
                : null
        );
        if ($draft instanceof Refusal) {
            return $this->message($draft->status, $draft->message);
        }
        $parent = null;
        if (null !== $parentId) {
            $parent = $this->comments->findById($parentId);
            if (null === $parent || !$parent->visible || $parent->post !== $draft->post->id) {
                return $this->message(404, 'Parent comment not found.');
            }
        }
        $profile = $this->actors->ensure($user);
        if (null === $profile) {
            return $this->message(404, 'Profile not found.');
        }
        /** @var AudioClip|null $audio */
        if (null !== $audio && $this->writes->heldRecordings($profile->id) >= AudioSettings::heldLimit()) {
            return $this->message(429, AudioCheck::TOO_MANY_HELD);
        }
        $comment = $this->writes->create($profile, $draft, $parent, $audio);
        $written = WrittenComment::format($comment, $profile, false);
        $formatted = null === $this->decorations ? $written : $this->decorations->comment($written);
        if ($comment->pending()) {
            return $this->json([
                'message' => $isReply ? 'Reply held for moderation.' : 'Comment held for moderation.',
                'pending' => true,
                'comment' => $formatted,
            ], 201);
        }

        return $this->json([
            'message' => $isReply ? 'Reply added successfully.' : 'Comment added successfully.',
            'comment' => $formatted,
        ], 201);
    }
}
