<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Posts;

use Quelora\Comments\Domain\Posts\PostProvisioner;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminResponse;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Settings\Post\EffectivePostConfig;
use Quelora\Comments\Infrastructure\Settings\Post\PostOverrides;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Text\JsString;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The routes of the post form (specs/admin-api.md P2 `GET /client/post/:cid/:entity/`, P3
 * `PUT /client/upsert-post`): one post with its comment settings, and their save.
 *
 * Both need `edit_post` on the WordPress post behind the entity (PostEditRights, decision D47). Posts come from
 * WordPress: an entity without a Quelora post that belongs to a published post of an enabled type gets its post
 * created from it, as a write to the public API would. P3 does the same for a post that is not published yet, so
 * the post editor can save a draft's settings (PostProvisioner::ensureForEditing); P2 answers 404 for it until then.
 * Only an entity without a WordPress post is created from what the request carries, as the original did for every
 * entity.
 *
 * The post stores only its own overrides of the site's post defaults and the answers carry the effective
 * configuration (decision D71, PostOverrides).
 */
final class PostFormController extends AdminController
{
    /** Longest title P3 stores (specs/admin-api.md P3: the form's limit; the original did not check it). */
    public const TITLE_MAX_LENGTH = 150;

    /** Languages P2 accepts for a post it creates from the request; others become `en`. */
    private const LANGUAGES = ['en', 'es', 'fr'];

    /** Text fields P3 copies from the body (Defect D7: the original spread every field into the post). */
    private const TEXT_FIELDS = ['reference', 'title', 'link', 'type', 'description', 'image'];

    /**
     * @param PostRepository      $posts       Quelora posts.
     * @param PostProvisioner     $provisioner Creates Quelora posts from WordPress posts.
     * @param SitePostConfigStore $defaults    The site's post defaults.
     * @param PostEditRights      $rights      Who may edit a post's settings.
     * @param ObjectIdGenerator   $ids         `_id` of the posts created here.
     * @param Clock               $clock       Their dates.
     */
    public function __construct(
        private PostRepository $posts,
        private PostProvisioner $provisioner,
        private SitePostConfigStore $defaults,
        private PostEditRights $rights,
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
                'PUT',
                '/client/upsert-post',
                AdminCapability::POST_SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->save($request),
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): bool => $this->rights->allows(
                    Input::objectId(Input::body($request)['entity'] ?? null)
                ),
                cloud: CloudPolicy::P3
            ),
            new AdminRoute(
                'GET',
                '/client/post/(?P<cid>[A-Za-z0-9_-]+)/(?P<entity>[^/]+)/?',
                AdminCapability::POST_SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->load($request),
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): bool => $this->rights->allows(
                    EntityId::fromNodeId(Input::path($request, 'entity'))
                ),
                cloud: CloudPolicy::P2
            ),
        ];
    }

    /**
     * P2: the post with its effective configuration; created when it is missing (201).
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function load(WP_REST_Request $request): WP_REST_Response
    {
        $cid = Input::path($request, 'cid');
        $raw = Input::path($request, 'entity');
        if ('' === $cid || '' === $raw) {
            return $this->error(400, 'CID and entity are required');
        }
        if (!AdminCid::accepts($cid)) {
            return AdminResponse::accessDenied();
        }
        // `generateHashIfNeeded`: an entity that is not an id is the node id it is hashed from.
        $entity = EntityId::fromNodeId($raw);

        $stored = $this->posts->findByEntity($entity);
        if (null !== $stored && PostRecord::STATUS_ACTIVE === $stored->deletionStatus) {
            return $this->json(['success' => true, 'data' => PostDocument::detail($stored, $this->config($stored))]);
        }
        $created = null === $stored ? $this->provisioner->ensureForEntity($entity) : null;
        if (null !== $created) {
            return $this->createdAnswer($created);
        }

        // A trashed post is not found either, and cannot be created again over its row.
        $description = JsString::trim((string) Input::query($request, 'description'));
        if ('' === $description || null !== $stored) {
            return $this->error(404, 'Post not found and insufficient metadata to create it');
        }
        if (null === Input::objectId($raw)) {
            return $this->error(400, 'Invalid entity ID format');
        }

        return $this->createdAnswer($this->createFromQuery($request, $entity, $description));
    }

    /**
     * P3: saves the post's text fields and configuration; creates the post when it is missing.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function save(WP_REST_Request $request): WP_REST_Response
    {
        $body = Input::body($request);
        $cid = $body['cid'] ?? null;
        if (!JsValue::truthy($cid)) {
            return AdminResponse::message(400, 'CID missing');
        }
        if (!AdminCid::accepts($cid)) {
            return AdminResponse::message(403, AdminResponse::ACCESS_DENIED);
        }
        $entity = Input::objectId($body['entity'] ?? null);
        if (null === $entity) {
            return AdminResponse::message(400, 'Invalid entity ID.');
        }
        $fields = self::textFields($body);
        if (JsString::length($fields['title'] ?? '') > self::TITLE_MAX_LENGTH) {
            return AdminResponse::message(400, 'Title cannot exceed 150 characters');
        }
        $incoming = $body['config'] ?? null;
        $incoming = JsValue::isObject($incoming) ? (array) $incoming : null;

        $post = $this->posts->findByEntity($entity);
        $created = null === $post;
        $post ??= $this->provisioner->ensureForEditing($entity);
        if (null === $post) {
            $post = $this->insert(new PostRecord(
                id: $this->ids->generate(),
                entity: $entity,
                config: $this->overrides([], $incoming ?? []),
                createdAt: $this->now(),
                updatedAt: $this->now(),
                reference: $fields['reference'] ?? null,
                title: $fields['title'] ?? null,
                link: $fields['link'] ?? null,
                type: $fields['type'] ?? null,
                description: $fields['description'] ?? null,
                image: $fields['image'] ?? null
            ));
        } else {
            $config = null === $incoming ? $post->config : $this->overrides($post->config, $incoming);
            $post = $this->posts->updateFromForm($post->id, $config, $fields) ?? $post;
        }

        return $this->json([
            'message' => $created ? 'Post successfully created.' : 'Post successfully updated.',
            'post' => PostDocument::document($post, $this->config($post)),
        ]);
    }

    /**
     * A post for an entity without a WordPress post, from the query of P2 (the original's optimistic creation):
     * title, description and link, and the category, tags and language as the post's configuration.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function createFromQuery(WP_REST_Request $request, string $entity, string $description): PostRecord
    {
        $config = [
            'language' => [
                'post_language' => self::language(Input::query($request, 'language')),
                'auto_translate' => false,
            ],
        ];
        $category = Input::query($request, 'category');
        if (null !== $category && '' !== JsString::trim($category)) {
            $config['category'] = sanitize_text_field($category);
        }
        $tags = Input::query($request, 'tags');
        $config['tags'] = null === $tags ? [] : array_values(array_filter(
            array_map(static fn (string $tag): string => sanitize_text_field($tag), explode(',', $tags)),
            static fn (string $tag): bool => '' !== $tag
        ));
        $title = Input::query($request, 'title');
        $link = Input::query($request, 'link');

        return $this->insert(new PostRecord(
            id: $this->ids->generate(),
            entity: $entity,
            config: $this->overrides([], $config),
            createdAt: $this->now(),
            updatedAt: $this->now(),
            title: null === $title ? null : sanitize_text_field($title),
            link: null === $link ? null : esc_url_raw(JsString::trim($link)),
            description: sanitize_textarea_field($description)
        ));
    }

    /**
     * Inserts a post; when another request created it first, that post is the answer.
     */
    private function insert(PostRecord $post): PostRecord
    {
        try {
            $this->posts->insert($post);

            return $post;
        } catch (DuplicateRow $duplicate) {
            return $this->posts->findByEntity($post->entity) ?? throw $duplicate;
        }
    }

    /**
     * P2's 201 answer.
     */
    private function createdAnswer(PostRecord $post): WP_REST_Response
    {
        return $this->json(
            ['success' => true, 'created' => true, 'data' => PostDocument::created($post, $this->config($post))],
            201
        );
    }

    /**
     * The post's effective configuration.
     *
     * @return array<string, mixed>
     */
    private function config(PostRecord $post): array
    {
        return EffectivePostConfig::resolve($this->defaults->current(), $post->config);
    }

    /**
     * The overrides to store after merging a request's configuration over the post's.
     *
     * @param array<mixed> $stored   The post's stored overrides.
     * @param array<mixed> $incoming The request's configuration.
     * @return array<mixed>
     */
    private function overrides(array $stored, array $incoming): array
    {
        return PostOverrides::afterSave($this->defaults->current(), $stored, $incoming);
    }

    /**
     * The text fields of P3's body that are strings, cleaned as WordPress cleans each kind.
     *
     * @param array<string, mixed> $body
     * @return array<string, string>
     */
    private static function textFields(array $body): array
    {
        $fields = [];
        foreach (self::TEXT_FIELDS as $name) {
            $value = $body[$name] ?? null;
            if (!is_string($value)) {
                continue;
            }
            switch ($name) {
                case 'description':
                    $fields[$name] = JsString::trim(sanitize_textarea_field($value));
                    break;
                case 'reference':
                case 'link':
                case 'image':
                    $fields[$name] = esc_url_raw(JsString::trim($value));
                    break;
                default:
                    $fields[$name] = JsString::trim(sanitize_text_field($value));
            }
        }

        return $fields;
    }

    /**
     * P2's language rule: the first subtag lowercased when it is one the form offers, else `en`.
     */
    private static function language(?string $language): string
    {
        $code = strtolower(explode('-', str_replace('_', '-', (string) $language))[0]);

        return in_array($code, self::LANGUAGES, true) ? $code : 'en';
    }

    /**
     * The current time as stored.
     */
    private function now(): string
    {
        return SqlDateTime::fromMilliseconds($this->clock->milliseconds());
    }
}
