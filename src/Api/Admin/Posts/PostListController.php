<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Posts;

use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostListing;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminResponse;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Admin\ListPage;
use Quelora\Comments\Infrastructure\Http\ApiDate;
use Quelora\Comments\Infrastructure\Settings\Post\EffectivePostConfig;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use stdClass;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The posts and trash lists of the admin app (specs/admin-api.md P1 `GET /client/posts`): one page of the posts of a
 * deletion status, filtered, sorted and counted. Moderators may read it (`moderate_comments`, decision D47).
 *
 * Filters on the configuration (`category`, `visibility`, `allowComments`, `allowLikes`, `isLive`, and the tags and
 * category `search` looks at) apply to each post's effective configuration, the one the rows show: a post stores
 * only its overrides of the site's post defaults (decision D71), as the original stored the whole tree.
 *
 * Differences from the original:
 * - Sort fields are whitelisted (spec P1, Defect D2): `commentsCount` and `deleted_at` sort by the fields they name,
 *   which the original did not have, and `sharesCount` and `description`, which the screens' column headers also
 *   send, sort by theirs. Any other field orders by `_id` alone, as a missing field did in the original.
 * - Rows carry `commentsCount` and `deleted_at` (D2) and the effective configuration (D71).
 * - `search` and `category` are plain substrings, not regular expressions (spec P1).
 * - Pages hold at most 100 posts, as every list of the plugin; invalid page numbers and sizes take the defaults.
 */
final class PostListController extends AdminController
{
    /** Sort fields the screens send, and the columns they sort by (specs/admin-api.md P1, Defect D2). */
    private const SORTS = [
        'created_at' => 'created_at',
        'title' => 'title',
        'description' => 'description',
        'likesCount' => 'likesCount',
        'sharesCount' => 'sharesCount',
        'commentsCount' => 'commentCount',
        'deleted_at' => 'deletion_movedToTrashAt',
    ];

    /** Query parameters that carry the request rather than the list (plain permalinks, the nonce). */
    private const TRANSPORT_PARAMS = ['rest_route', '_wpnonce'];

    /**
     * Effective configurations by the JSON of the overrides they come from, during one request.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $configs = [];

    /**
     * @param PostRepository      $posts    Quelora posts.
     * @param SitePostConfigStore $defaults The site's post defaults.
     */
    public function __construct(private PostRepository $posts, private SitePostConfigStore $defaults)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/client/posts',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->list($request),
                cloud: CloudPolicy::P1
            ),
        ];
    }

    /**
     * P1.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function list(WP_REST_Request $request): WP_REST_Response
    {
        $query = array_diff_key($request->get_query_params(), array_flip(self::TRANSPORT_PARAMS));
        if (!AdminCid::accepts($query['cid'] ?? null)) {
            return AdminResponse::accessDenied();
        }
        $page = ListPage::of($query);
        $sort = is_string($query['sort'] ?? null) ? $query['sort'] : 'created_at';
        $listing = new PostListing(
            'true' === ($query['deleted'] ?? null) ? PostRecord::STATUS_TRASH : PostRecord::STATUS_ACTIVE,
            self::SORTS[$sort] ?? '_id',
            isset(self::SORTS[$sort]) && 'asc' === ($query['order'] ?? null),
            ApiDate::toSql($query['dateFrom'] ?? null),
            ApiDate::toSql($query['dateTo'] ?? null)
        );
        $this->configs = [];

        $matches = $this->configFilter($query);
        if (null === $matches) {
            $total = $this->posts->countListed($listing);
            $posts = $this->posts->listed($listing, $page->offset(), $page->limit);
        } else {
            $ids = [];
            foreach ($this->posts->listedFields($listing) as $fields) {
                if ($matches($fields, $this->effective($fields['config']))) {
                    $ids[] = $fields['_id'];
                }
            }
            $total = count($ids);
            $posts = $this->posts->findByIds(array_slice($ids, $page->offset(), $page->limit));
        }

        return $this->json([
            'success' => true,
            'data' => [
                'posts' => array_map(
                    fn (PostRecord $post): array => PostDocument::row($post, $this->effective($post->config)),
                    $posts
                ),
                'pagination' => $page->pagination($total) + [
                    'filters' => [] === $query ? new stdClass() : $query,
                ],
            ],
        ]);
    }

    /**
     * The test the request's text and configuration filters make of a post, or null when it makes none (the
     * listing is then counted and paged by the database alone).
     *
     * @param array<mixed> $query
     * @return (callable(array<string, mixed>, array<string, mixed>): bool)|null
     */
    private function configFilter(array $query): ?callable
    {
        $tests = [];
        $search = self::nonEmpty($query['search'] ?? null);
        if (null !== $search) {
            $tests[] = static fn (array $fields, array $config): bool => self::contains($fields['reference'], $search)
                || self::contains($fields['title'], $search)
                || self::contains($fields['description'], $search)
                || self::contains($config['category'] ?? null, $search)
                || [] !== array_filter(
                    (array) ($config['tags'] ?? []),
                    static fn (mixed $tag): bool => self::contains($tag, $search)
                );
        }
        $category = self::nonEmpty($query['category'] ?? null);
        if (null !== $category) {
            $tests[] = static fn (array $fields, array $config): bool => self::contains(
                $config['category'] ?? null,
                $category
            );
        }
        $visibility = self::nonEmpty($query['visibility'] ?? null);
        if (null !== $visibility) {
            $tests[] = static fn (array $fields, array $config): bool => is_string($config['visibility'] ?? null)
                && self::lower($config['visibility']) === self::lower($visibility);
        }
        // Present, even empty: the original compared `value === 'true'` whenever the parameter was sent.
        foreach (['allowComments' => 'allow_comments', 'allowLikes' => 'allow_likes'] as $param => $key) {
            if (array_key_exists($param, $query)) {
                $wanted = 'true' === $query[$param];
                $tests[] = static fn (array $fields, array $config): bool =>
                    $wanted === ($config['interaction'][$key] ?? null);
            }
        }
        if ('true' === ($query['isLive'] ?? null)) {
            $tests[] = static fn (array $fields, array $config): bool =>
                true === ($config['liveMode']['isLiveActive'] ?? null);
        }
        if ([] === $tests) {
            return null;
        }

        return static function (array $fields, array $config) use ($tests): bool {
            foreach ($tests as $test) {
                if (!$test($fields, $config)) {
                    return false;
                }
            }

            return true;
        };
    }

    /**
     * The effective configuration of stored overrides; posts with the same overrides (most store none) share it.
     *
     * @param array<mixed> $overrides
     * @return array<string, mixed>
     */
    private function effective(array $overrides): array
    {
        $key = (string) wp_json_encode($overrides);
        if (!isset($this->configs[$key])) {
            $this->configs[$key] = EffectivePostConfig::resolve($this->defaults->current(), $overrides);
        }

        return $this->configs[$key];
    }


    /**
     * A text parameter that filters (`if (search)` in the original), or null.
     */
    private static function nonEmpty(mixed $value): ?string
    {
        return is_string($value) && '' !== $value ? $value : null;
    }

    /**
     * Whether a value is text that contains the needle, ignoring case.
     */
    private static function contains(mixed $haystack, string $needle): bool
    {
        return is_string($haystack) && str_contains(self::lower($haystack), self::lower($needle));
    }

    private static function lower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }
}
