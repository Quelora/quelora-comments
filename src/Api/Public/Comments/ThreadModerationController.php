<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Comments;

use Quelora\Comments\Domain\Identity\AuthenticatedUser;
use Quelora\Comments\Domain\Moderation\CommentModeration;
use Quelora\Comments\Domain\Moderation\MemberBans;
use Quelora\Comments\Domain\Moderation\ThreadModerators;
use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\DeletedByAuthor;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\NotPending;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\PendingApproval;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\RowNotFound;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * Moderation from the thread (specs/frontend-moderation.md §6): `POST /comments/{entity}/comment/{comment}/moderation`
 * hides, shows or approves a comment, and `.../moderation/author` bans its author or lifts the ban, or clears the
 * author's social accounts (`clearLinks`, plan specs/social-accounts.md §6.3).
 *
 * The widget calls them with the member token (§7): no cookie is read, so no nonce is needed. Every request is checked
 * in this order before anything is read or written: the token (401, by the request pipeline), the reader may
 * moderate from the thread now (ThreadModerators: the switch, `moderate_comments`, their own profile not banned; 403),
 * the input (400), the target (404), then the action's own rule (409). The effects are the admin app's: the same
 * services as M3–M6 (CommentModeration, MemberBans), so the counters, caches and domain events are identical (§8).
 * Rate limited like the other writes (the default limiters).
 */
final class ThreadModerationController extends Controller
{
    /** The comment actions and the answer of each. */
    private const COMMENT_ACTIONS = [
        'hide' => 'Comment hidden',
        'show' => 'Comment restored',
        'approve' => 'Comment approved',
    ];

    /** The author actions and the answer of each. */
    private const AUTHOR_ACTIONS = ['ban' => 'User banned', 'unban' => 'User unbanned'];

    /** The author action that clears their social accounts (decision D145), and its answer. */
    private const CLEAR_LINKS = 'clearLinks';

    private const LINKS_CLEARED = 'Profile links cleared';

    /**
     * @param ThreadModerators  $moderators Who may moderate from the thread.
     * @param CommentRepository $comments   The comment acted on.
     * @param PostRepository    $posts      Its post, which the path's entity must name.
     * @param ProfileRepository $profiles   The comment's author.
     * @param CommentModeration $moderation Hide, show and approve (M3, M4).
     * @param MemberBans        $bans       Ban and lift (M5, M6).
     * @param SocialAccountStore|null $social Members' social accounts, which `clearLinks` removes; null refuses it.
     */
    public function __construct(
        private ThreadModerators $moderators,
        private CommentRepository $comments,
        private PostRepository $posts,
        private ProfileRepository $profiles,
        private CommentModeration $moderation,
        private MemberBans $bans,
        private ?SocialAccountStore $social = null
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
                '/comments/(?P<entity>[^/]+)/comment/(?P<comment>[^/]+)/moderation',
                fn (ApiRequest $request): WP_REST_Response => $this->comment($request),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'POST',
                '/comments/(?P<entity>[^/]+)/comment/(?P<comment>[^/]+)/moderation/author',
                fn (ApiRequest $request): WP_REST_Response => $this->author($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * Hide, show or approve.
     *
     * @throws DatabaseError
     */
    private function comment(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        $target = $this->target($request, $user);
        if ($target instanceof WP_REST_Response) {
            return $target;
        }
        $action = Input::body($request->wp)['action'] ?? null;
        if (!is_string($action) || !array_key_exists($action, self::COMMENT_ACTIONS)) {
            return $this->message(400, 'Invalid moderation action.');
        }
        // A comment its author deleted is not the moderators' (decision D77): the thread shows it as a placeholder
        // without actions, and every action on it is refused, a hide too (M3 answers success and changes nothing).
        if ($target->deletedByAuthor()) {
            return $this->message(409, 'Comment deleted by its author.');
        }
        try {
            $changed = match ($action) {
                'hide' => $this->moderation->hide($target),
                'show' => $this->moderation->unhide($target),
                default => $this->moderation->approve($target),
            };
        } catch (RowNotFound) {
            return $this->message(404, 'Comment not found.');
        } catch (DeletedByAuthor) {
            return $this->message(409, 'Comment deleted by its author.');
        } catch (PendingApproval) {
            return $this->message(409, 'Comment is pending approval.');
        } catch (NotPending) {
            return $this->message(409, 'Comment is not pending approval.');
        }

        return $this->json([
            'success' => true,
            'message' => self::COMMENT_ACTIONS[$action],
            'comment' => ['_id' => $changed->id, 'state' => self::state($changed)],
        ]);
    }

    /**
     * Ban the comment's author or lift the ban.
     *
     * @throws DatabaseError
     */
    private function author(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        $target = $this->target($request, $user);
        if ($target instanceof WP_REST_Response) {
            return $target;
        }
        $action = Input::body($request->wp)['action'] ?? null;
        $clear = self::CLEAR_LINKS === $action && null !== $this->social;
        if (!$clear && (!is_string($action) || !array_key_exists($action, self::AUTHOR_ACTIONS))) {
            return $this->message(400, 'Invalid moderation action.');
        }
        $profile = $this->profiles->findById($target->profileId);
        if (null === $profile) {
            return $this->message(404, 'Profile not found.');
        }
        if ($clear) {
            if (null !== $profile->wpUserId) {
                $this->social->clear($profile->wpUserId);
            }

            return $this->json(['success' => true, 'message' => self::LINKS_CLEARED, 'author' => $profile->author]);
        }
        if ('ban' === $action && $profile->wpUserId === $user->userId) {
            return $this->message(409, 'You cannot ban yourself.');
        }
        try {
            $stored = 'ban' === $action ? $this->bans->ban($profile) : $this->bans->unban($profile);
        } catch (RowNotFound) {
            return $this->message(404, 'Profile not found.');
        }

        return $this->json([
            'success' => true,
            'message' => self::AUTHOR_ACTIONS[$action],
            'author' => $stored->author,
            'banned' => $stored->isBanned,
        ]);
    }

    /**
     * The comment acted on, or the refusal: 403 unless the reader may moderate from the thread now, 400 for an
     * invalid id, 404 for a comment that does not exist or belongs to another post.
     *
     * @throws DatabaseError
     */
    private function target(ApiRequest $request, AuthenticatedUser $user): CommentRecord|WP_REST_Response
    {
        if (!$this->moderators->allows($user)) {
            return $this->message(403, 'You are not allowed to moderate comments.');
        }
        $entity = Input::objectId(Input::path($request->wp, 'entity'));
        $id = Input::objectId(Input::path($request->wp, 'comment'));
        if (null === $entity || null === $id) {
            return $this->message(400, 'Invalid entity or comment ID.');
        }
        $comment = $this->comments->findById($id);
        $post = null === $comment ? null : $this->posts->findById($comment->post);
        if (null === $comment || null === $post || $post->entity !== $entity) {
            return $this->message(404, 'Comment not found.');
        }

        return $comment;
    }

    /**
     * The comment's state as a moderator reads it (§5.1).
     */
    private static function state(CommentRecord $comment): string
    {
        return match (true) {
            $comment->visible => 'visible',
            $comment->pending() => 'pending',
            default => 'hidden',
        };
    }
}
