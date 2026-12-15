<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Posts;

use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;

/**
 * P1 `GET /client/posts` (specs/admin-api.md §3.1): filters, sort, pages and the rows, on posts that store only their
 * overrides of the site's post defaults (decision D71).
 */
final class PostListTest extends PostRoutesTestCase
{
    /** Creation time of the first stored post; each next one is a minute later. */
    private const START = 1_765_000_000_000;

    private int $stored = 0;

    public function set_up(): void
    {
        parent::set_up();
        $this->logIn('editor');
    }

    public function test_the_rows_carry_the_effective_configuration_and_the_comment_count(): void
    {
        $entity = $this->store(['config' => ['category' => 'Sports'], 'commentCount' => 3, 'title' => 'Match report']);

        $rows = $this->rows([]);

        $this->assertCount(1, $rows);
        $this->assertSame($entity, $rows[0]['entity']);
        $this->assertSame('local', $rows[0]['cid']);
        $this->assertSame('Sports', $rows[0]['config']['category']);
        $this->assertSame('public', $rows[0]['config']['visibility'], 'Other fields are the site\'s.');
        $this->assertSame(3, $rows[0]['commentsCount']);
        $this->assertNull($rows[0]['deleted_at']);
        $this->assertSame('active', $rows[0]['deletion']['status']);
        $this->assertArrayNotHasKey('reference', $rows[0], 'Unset fields are left out.');
    }

    public function test_active_and_trashed_posts_are_listed_apart(): void
    {
        $active = $this->store(['title' => 'Still here']);
        $trashed = $this->store(['title' => 'Gone', 'trash' => true]);

        $this->assertSame([$active], $this->entities([]));
        $this->assertSame([$active], $this->entities(['deleted' => 'false']));
        $trash = $this->rows(['deleted' => 'true']);
        $this->assertSame([$trashed], array_column($trash, 'entity'));
        $this->assertNotNull($trash[0]['deleted_at']);
        $this->assertSame($trash[0]['deletion']['movedToTrashAt'], $trash[0]['deleted_at']);
    }

    public function test_search_looks_at_the_text_fields_and_the_effective_tags_and_category(): void
    {
        $byTitle = $this->store(['title' => 'Rainy WEEKEND plans']);
        $byDescription = $this->store(['description' => 'A long weekend in the mountains']);
        $byReference = $this->store(['reference' => 'https://example.test/weekend-special']);
        $byTag = $this->store(['config' => ['tags' => ['travel', 'Weekends']]]);
        $byCategory = $this->store(['config' => ['category' => 'Weekend']]);
        $this->store(['title' => 'Nothing to see']);

        $found = $this->entities(['search' => 'weekend']);

        $this->assertEqualsCanonicalizing([$byTitle, $byDescription, $byReference, $byTag, $byCategory], $found);
    }

    public function test_the_site_default_category_counts_for_posts_without_their_own(): void
    {
        (new SitePostConfigStore(new WordPressOptionStore()))->save(['category' => 'Opinion']);
        $inherits = $this->store(['title' => 'Column']);
        $this->store(['config' => ['category' => 'News']]);

        $this->assertSame([$inherits], $this->entities(['category' => 'opin']));
        $this->assertSame([$inherits], $this->entities(['search' => 'OPINION']));
    }

    public function test_configuration_filters_follow_the_effective_configuration(): void
    {
        $private = $this->store(['config' => ['visibility' => 'private']]);
        $closed = $this->store(['config' => ['interaction' => ['allow_comments' => false]]]);
        $noLikes = $this->store(['config' => ['interaction' => ['allow_likes' => false]]]);
        $plain = $this->store([]);

        $this->assertSame([$private], $this->entities(['visibility' => 'PRIVATE']));
        $this->assertSame([$closed], $this->entities(['allowComments' => 'false']));
        $this->assertEqualsCanonicalizing(
            [$private, $plain],
            $this->entities(['allowComments' => 'true', 'allowLikes' => 'true'])
        );
        $this->assertSame([$noLikes], $this->entities(['allowLikes' => '']), 'Sent empty, it asks for false.');
        $this->assertSame([], $this->entities(['isLive' => 'true']), 'No post is live.');
        $this->assertCount(4, $this->entities(['isLive' => 'false']));
    }

    public function test_creation_dates_bound_the_list_inclusively(): void
    {
        $first = $this->store([]);
        $second = $this->store([]);
        $third = $this->store([]);
        $secondAt = gmdate('Y-m-d\TH:i:s.000\Z', intdiv(self::START + 60_000, 1000));

        $this->assertEqualsCanonicalizing([$second, $third], $this->entities(['dateFrom' => $secondAt]));
        $this->assertEqualsCanonicalizing([$first, $second], $this->entities(['dateTo' => $secondAt]));
        $this->assertCount(3, $this->entities(['dateFrom' => 'not a date']), 'An invalid bound is ignored.');
    }

    public function test_the_whitelisted_fields_sort_with_the_id_as_tie_breaker(): void
    {
        $a = $this->store(['title' => 'Banana', 'likesCount' => 5, 'commentCount' => 1, 'sharesCount' => 2]);
        $b = $this->store(['title' => 'apple', 'likesCount' => 1, 'commentCount' => 7, 'sharesCount' => 2]);
        $c = $this->store(['title' => 'Cherry', 'likesCount' => 3, 'commentCount' => 4, 'sharesCount' => 9]);

        $this->assertSame([$c, $b, $a], $this->entities([]), 'Newest first by default.');
        $this->assertSame([$a, $b, $c], $this->entities(['sort' => 'created_at', 'order' => 'asc']));
        $this->assertSame([$b, $a, $c], $this->entities(['sort' => 'title', 'order' => 'asc']));
        $this->assertSame([$a, $c, $b], $this->entities(['sort' => 'likesCount', 'order' => 'desc']));
        $this->assertSame([$a, $c, $b], $this->entities(['sort' => 'commentsCount', 'order' => 'asc']));
        $this->assertSame([$c, $b, $a], $this->entities(['sort' => 'sharesCount']), 'Equal shares: newest id first.');
        $this->assertSame([$c, $b, $a], $this->entities(['sort' => 'category', 'order' => 'asc']), 'Unknown: by id.');
    }

    public function test_a_filtered_list_is_sorted_and_paged_like_an_unfiltered_one(): void
    {
        $a = $this->store(['title' => 'Banana tree']);
        $b = $this->store(['title' => 'apple tree']);
        $this->store(['title' => 'Bush']);
        $c = $this->store(['title' => 'Cherry tree']);

        $this->assertSame(
            [$b, $a],
            $this->entities(['sort' => 'title', 'order' => 'asc', 'search' => 'tree', 'limit' => '2'])
        );
        $second = $this->list(['sort' => 'title', 'order' => 'asc', 'search' => 'tree', 'limit' => '2', 'page' => '2']);
        $this->assertSame([$c], array_column($second['posts'], 'entity'));
        $this->assertSame(3, $second['pagination']['totalItems']);
        $this->assertSame(2, $second['pagination']['totalPages']);
        $this->assertFalse($second['pagination']['hasNext']);
        $this->assertTrue($second['pagination']['hasPrevious']);
    }

    public function test_pages_count_the_whole_list(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->store([]);
        }

        $page = $this->list(['page' => '2', 'limit' => '2']);

        $this->assertCount(2, $page['posts']);
        $this->assertSame(
            [
                'totalItems' => 5,
                'totalPages' => 3,
                'currentPage' => 2,
                'itemsPerPage' => 2,
                'hasNext' => true,
                'hasPrevious' => true,
                'filters' => ['page' => '2', 'limit' => '2'],
            ],
            $page['pagination']
        );
        $this->assertCount(1, $this->list(['page' => '3', 'limit' => '2'])['posts']);
        $this->assertSame([], $this->list(['page' => '4', 'limit' => '2'])['posts']);
    }

    public function test_invalid_pages_fall_back_and_sizes_stop_at_one_hundred(): void
    {
        $this->store([]);

        $odd = $this->list(['page' => '0', 'limit' => 'many']);
        $large = $this->list(['limit' => '500']);

        $this->assertSame(1, $odd['pagination']['currentPage']);
        $this->assertSame(10, $odd['pagination']['itemsPerPage']);
        $this->assertSame(100, $large['pagination']['itemsPerPage']);
    }

    public function test_the_filters_echo_the_query_without_the_transport_parameters(): void
    {
        $page = $this->list(['cid' => 'local', 'search' => '', 'rest_route' => '/quelora/v1/admin/client/posts']);

        $this->assertSame(['cid' => 'local', 'search' => ''], $page['pagination']['filters']);
        $this->assertSame([], $this->list([])['pagination']['filters'], 'An empty query is an empty object.');
    }

    public function test_another_cid_is_refused(): void
    {
        $response = $this->call('GET', '/client/posts', null, ['cid' => 'QU-ABCDEFGH-IJKLM']);

        $this->assertSame(403, $response->get_status());
        $this->assertSame(['success' => false, 'error' => 'Access denied'], $response->get_data());
        foreach (['', 'all', 'null', 'local'] as $cid) {
            $this->assertSame(200, $this->call('GET', '/client/posts', null, ['cid' => $cid])->get_status());
        }
    }

    /**
     * Stores a post created a minute after the previous one.
     *
     * @param array<string, mixed> $fields `config`, `title`, `description`, `reference`, counters, `trash`.
     * @return string Its entity.
     */
    private function store(array $fields): string
    {
        $milliseconds = self::START + 60_000 * $this->stored++;
        $at = SqlDateTime::fromMilliseconds($milliseconds);
        $id = self::idAt($milliseconds);
        $entity = substr(hash('sha256', 'list-' . $id), 0, 24);
        $this->posts()->insert(new PostRecord(
            id: $id,
            entity: $entity,
            config: $fields['config'] ?? [],
            createdAt: $at,
            updatedAt: $at,
            reference: $fields['reference'] ?? null,
            title: $fields['title'] ?? null,
            description: $fields['description'] ?? null,
            sharesCount: $fields['sharesCount'] ?? 0,
            commentCount: $fields['commentCount'] ?? 0,
            likesCount: $fields['likesCount'] ?? 0
        ));
        if (true === ($fields['trash'] ?? false)) {
            $this->posts()->moveToTrash($id, get_current_user_id());
        }

        return $entity;
    }

    /**
     * P1's `data` for this query.
     *
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function list(array $query): array
    {
        $response = $this->call('GET', '/client/posts', null, $query);
        $this->assertSame(200, $response->get_status());

        return $this->body($response)['data'];
    }

    /**
     * @param array<string, string> $query
     * @return list<array<string, mixed>>
     */
    private function rows(array $query): array
    {
        return $this->list($query)['posts'];
    }

    /**
     * @param array<string, string> $query
     * @return list<string>
     */
    private function entities(array $query): array
    {
        return array_column($this->rows($query), 'entity');
    }
}
