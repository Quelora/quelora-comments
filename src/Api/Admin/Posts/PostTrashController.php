<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Posts;

use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminResponse;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Settings\Post\EffectivePostConfig;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The trash of Quelora posts (specs/admin-api.md P4 `PATCH /client/trash`, P5 `PATCH /client/restore`), for
 * moderators (`moderate_comments`, decision D47).
 *
 * Trashing a Quelora post hides its comments: every public read filters on active posts (decision D9). It does not
 * touch the WordPress post, whose page stays as it is, nor the comments themselves; restoring shows them again. The
 * other way round, the WordPress trash drives the Quelora one (D9, PostSync): a post whose WordPress post is in the
 * trash is restored with it, from the WordPress trash, so P5 refuses it (409) rather than show the comments of a
 * post WordPress no longer publishes.
 *
 * Both answer the post after the change; the original answered it as read before (specs/admin-api.md P4, P5). Both
 * bump the WordPress blocks' lists (task 11.2), which leave out the comments of trashed posts.
 */
final class PostTrashController extends AdminController
{
    /**
     * @param PostRepository      $posts    Quelora posts.
     * @param SitePostConfigStore $defaults The site's post defaults, for the answer's configuration.
     * @param CacheService|null   $cache    Versions to bump; null where nothing caches the blocks' lists.
     */
    public function __construct(
        private PostRepository $posts,
        private SitePostConfigStore $defaults,
        private ?CacheService $cache = null
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'PATCH',
                '/client/trash',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->trash($request),
                cloud: CloudPolicy::P4
            ),
            new AdminRoute(
                'PATCH',
                '/client/restore',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->restore($request),
                cloud: CloudPolicy::P5
            ),
        ];
    }

    /**
     * P4: an active post goes to the trash.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function trash(WP_REST_Request $request): WP_REST_Response
    {
        $post = $this->target($request, PostRecord::STATUS_ACTIVE);
        if ($post instanceof WP_REST_Response) {
            return $post;
        }
        if (null === $post) {
            return AdminResponse::message(404, 'Post not found');
        }
        $trashed = $this->posts->moveToTrash($post->id, get_current_user_id() ?: null) ?? $post;
        $this->cache?->bump(CacheService::blocks());

        return $this->json([
            'success' => true,
            'message' => 'Post moved to trash successfully.',
            'postObject' => $this->document($trashed),
        ]);
    }

    /**
     * P5: a trashed post is active again, unless its WordPress post is in the WordPress trash.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function restore(WP_REST_Request $request): WP_REST_Response
    {
        $post = $this->target($request, PostRecord::STATUS_TRASH);
        if ($post instanceof WP_REST_Response) {
            return $post;
        }
        if (null === $post) {
            return AdminResponse::message(404, 'Post not found in trash');
        }
        if (null !== $post->wpPostId && 'trash' === get_post_status($post->wpPostId)) {
            return AdminResponse::message(
                409,
                'Restore the post from the WordPress trash: its comments come back with it.'
            );
        }
        $restored = $this->posts->restoreFromTrash($post->id) ?? $post;
        $this->cache?->bump(CacheService::blocks());

        return $this->json([
            'success' => true,
            'message' => 'Post successfully restored.',
            'postObject' => $this->document($restored),
        ]);
    }

    /**
     * The post a request names, if it has the status; or the answer to a request that names none (400) or names
     * another site (403), checked in the original's order.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function target(WP_REST_Request $request, string $status): PostRecord|WP_REST_Response|null
    {
        $body = Input::body($request);
        $entity = Input::objectId($body['entity'] ?? null);
        if (null === $entity) {
            return AdminResponse::message(400, 'Invalid entity ID.');
        }
        if (!AdminCid::accepts($body['cid'] ?? null)) {
            return AdminResponse::message(403, AdminResponse::ACCESS_DENIED);
        }
        $post = $this->posts->findByEntity($entity);

        return null !== $post && $status === $post->deletionStatus ? $post : null;
    }

    /**
     * The stored document with the post's effective configuration (decision D71).
     *
     * @return array<string, mixed>
     */
    private function document(PostRecord $post): array
    {
        return PostDocument::document(
            $post,
            EffectivePostConfig::resolve($this->defaults->current(), $post->config)
        );
    }
}
