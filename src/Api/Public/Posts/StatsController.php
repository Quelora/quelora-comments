<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Posts;

use Closure;
use Quelora\Comments\Domain\Comments\Audio\AudioSettings;
use Quelora\Comments\Domain\Posts\PostTargets;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use WP_REST_Response;

/**
 * `GET /posts/stats` (specs/public-api.md §4.4): counters, the reader's marks and the configuration of every post on
 * the page, which drive each interaction bar. One indexed query reads the posts; nothing is counted (views are out
 * of scope) and nothing is created.
 *
 * Differences from the original, each recommended by §4.4: only active posts are listed (decision D9: a trashed
 * post's interactions stop showing), a malformed entity answers 400 instead of the database's 500, and `liveMode`
 * is the configuration's "off" object instead of the `false` the cloud's sync left in its posts.
 * `language.auto_translate` is true only while translation is set up (§5.7, decision D83): the widget offers its
 * Translate link on it, and the route would answer 503 without a provider. `audio` (stage 11.3, plan
 * specs/audio-comments.md §3.2) is the post's effective audio settings under the site's switches; the cloud's stats
 * have none.
 */
final class StatsController extends Controller
{
    /**
     * Most entities one request may ask for (`MAX_ENTITIES_LIMIT`).
     */
    public const MAX_ENTITIES = 40;

    /** @var Closure(): bool */
    private Closure $translationReady;

    /**
     * @param PostRepository  $posts            Posts by entity.
     * @param PostTargets     $targets          The configuration that applies to each post.
     * @param ViewerMarks     $marks            The reader's own marks.
     * @param Closure(): bool $translationReady Whether comments can be translated
     *                                          (TranslationProviders::translationReady()), asked once per request
     *                                          that lists a post.
     * @param SitePostConfigStore|null $siteDefaults The site's post defaults, which hold the audio switches (plan
     *                                               specs/audio-comments.md §3.2); null leaves `audio` out.
     */
    public function __construct(
        private PostRepository $posts,
        private PostTargets $targets,
        private ViewerMarks $marks,
        Closure $translationReady,
        private ?SitePostConfigStore $siteDefaults = null
    ) {
        $this->translationReady = $translationReady;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new Route(
                'GET',
                '/posts/stats',
                fn (ApiRequest $request): WP_REST_Response => $this->stats($request),
                auth: Route::AUTH_OPTIONAL,
                guestCache: true
            ),
        ];
    }

    /**
     * `getPostStats`.
     *
     * @throws DatabaseError
     */
    private function stats(ApiRequest $request): WP_REST_Response
    {
        $raw = Input::query($request->wp, 'entities');
        if (null === $raw || '' === $raw) {
            return $this->message(400, 'A valid entities array is required.');
        }
        $mapping = Input::query($request->wp, 'mapping');
        // `mapping` is parsed, as the original did, and never used.
        if (!self::isJson($raw) || (null !== $mapping && !self::isJson($mapping))) {
            return $this->message(400, 'Invalid format.');
        }
        $entities = json_decode($raw);
        if (!is_array($entities) || [] === $entities) {
            return $this->message(400, 'Array required.');
        }
        if (count($entities) > self::MAX_ENTITIES) {
            return $this->message(400, 'Limit exceeded.');
        }
        $valid = array_map([Input::class, 'objectId'], $entities);
        if (in_array(null, $valid, true)) {
            return $this->message(400, 'Invalid entity ID.');
        }
        /** @var list<string> $valid */
        $valid = array_values(array_unique($valid));

        return $this->json(['posts' => $this->items($valid, $request), 'status' => 'ok']);
    }

    /**
     * One item per active post found, in the order the entities were asked for.
     *
     * @param list<string> $entities
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function items(array $entities, ApiRequest $request): array
    {
        $byEntity = [];
        foreach ($this->posts->findActiveByEntities($entities) as $post) {
            $byEntity[$post->entity] = $post;
        }
        $posts = [];
        foreach ($entities as $entity) {
            if (isset($byEntity[$entity])) {
                $posts[] = $byEntity[$entity];
            }
        }
        $viewer = $this->marks->viewer($request->user);
        $marks = null === $viewer || [] === $posts
            ? ['liked' => [], 'bookmarked' => []]
            : $this->marks->posts($viewer, array_map(static fn (PostRecord $post): string => $post->id, $posts));
        $translates = [] !== $posts && ($this->translationReady)();
        $site = [] === $posts ? null : $this->siteDefaults?->current();

        return array_map(
            fn (PostRecord $post): array => [
                'entity' => $post->entity,
                'likesCount' => $post->likesCount,
                'sharesCount' => $post->sharesCount,
                'commentsCount' => $post->commentCount,
                'viewsCount' => $post->viewsCount,
                'authorLiked' => isset($marks['liked'][$post->id]),
                'authorBookmarked' => isset($marks['bookmarked'][$post->id]),
                'config' => self::config($this->targets->config($post), $translates, $site),
            ],
            $posts
        );
    }

    /**
     * The `config` object of an item, from the post's effective configuration (decision D19). Enterprise features
     * answer their "off" values; `allow_view_comments` is always true, because no validator keeps it.
     *
     * @param array<string, mixed>      $config
     * @param bool                      $translates Whether translation is set up.
     * @param array<mixed>|null         $site       The site's post defaults; with them, `audio` is the post's
     *                                              effective audio settings (AudioSettings::forPost()).
     * @return array<string, mixed>
     */
    private static function config(array $config, bool $translates, ?array $site = null): array
    {
        /** @var array<string, mixed> $interaction */
        $interaction = $config['interaction'];
        /** @var array<string, mixed> $limits */
        $limits = $config['limits'];
        /** @var array<string, mixed> $editing */
        $editing = $config['editing'];
        /** @var array<string, mixed> $language */
        $language = $config['language'];

        return [
            'hasActiveSurvey' => false,
            'ads' => ['hasInFeed' => false, 'hasOverlays' => false],
            'visibility' => $config['visibility'],
            'comment_status' => $config['comment_status'],
            'interaction' => [
                'allow_comments' => $interaction['allow_comments'],
                'allow_likes' => $interaction['allow_likes'],
                'allow_shares' => $interaction['allow_shares'],
                'allow_replies' => $interaction['allow_replies'],
                'allow_view_comments' => true,
                'allow_bookmarks' => $interaction['allow_bookmarks'],
                'allow_quotes' => $interaction['allow_quotes'],
            ],
            'limits' => ['comment_text' => $limits['comment_text'], 'reply_text' => $limits['reply_text']],
            'editing' => [
                'allow_edits' => $editing['allow_edits'],
                'edit_time_limit' => $editing['edit_time_limit'],
                'allow_delete' => $editing['allow_delete'],
            ],
            'language' => [
                'post_language' => $language['post_language'],
                'auto_translate' => $translates && true === $language['auto_translate'],
            ],
            'liveMode' => $config['liveMode'],
        ] + (null === $site ? [] : ['audio' => AudioSettings::forPost($site, $config)->forWidget()]);
    }

    /**
     * Whether a text is valid JSON, as `JSON.parse` would accept it.
     */
    private static function isJson(string $text): bool
    {
        json_decode($text);

        return JSON_ERROR_NONE === json_last_error();
    }
}
