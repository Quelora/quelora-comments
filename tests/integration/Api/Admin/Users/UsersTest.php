<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Users;

use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Tests\Integration\Api\Admin\Moderation\ModerationTestCase;
use WP_REST_Response;

/**
 * The users list and a member's statistics and comments (specs/admin-api.md U1–U3) beyond the recorded cases: the
 * search, the sort and its whitelist, the pages, the date range, and what counts as a member's comment.
 */
final class UsersTest extends ModerationTestCase
{
    private const DAY = 86_400_000;

    public function test_the_search_matches_part_of_any_name_ignoring_case(): void
    {
        $this->assertSame(['fixturetwo'], $this->names(['search' => 'SECOND']));
        $this->assertSame(['fixtureone'], $this->names(['search' => 'renam']));
        $this->assertSame(
            ['fixtureone', 'fixturetwo'],
            $this->names(['search' => 'fixture', 'sort' => 'name', 'order' => 'asc'])
        );
        // The phrase is text, not a pattern.
        $this->assertSame([], $this->names(['search' => '%']));
        $this->assertSame([], $this->names(['search' => 'fixture_one']));
    }

    public function test_the_searches_take_any_text(): void
    {
        // Accents, typographic quotes, punctuation and emoji used to answer 500: wpdb refused them in the query.
        $this->profileColumns($this->user2['profile']->id, [
            'given_name' => 'Lucía',
            'family_name' => 'Fernández, ñandú: it’s ¿qué? 🙂',
        ]);
        $this->updateComment('REPLY_ID', ['text' => 'Ñandú de Lucía Fernández: it’s ¿qué? 🙂']);

        foreach (['ñandú', 'Lucía Fernández', 'it’s', '¿qué?', '🙂'] as $query) {
            // The names are matched one by one: no single name holds "Lucía Fernández".
            $this->assertSame('Lucía Fernández' === $query ? [] : ['fixturetwo'], $this->names(['search' => $query]));
            $this->assertSame(
                [$this->vars['REPLY_ID']],
                array_column($this->comments(['search' => $query])['comments'], '_id'),
                $query
            );
        }
    }

    public function test_the_list_sorts_by_a_projected_field_or_by_creation(): void
    {
        $this->profileColumns($this->user2['profile']->id, ['commentsCount' => 9]);
        $this->profileColumns($this->user1['profile']->id, [
            'created_at' => SqlDateTime::fromMilliseconds($this->clock->now - 2 * self::DAY),
        ]);

        $this->assertSame(['fixturetwo', 'fixtureone'], $this->names(['sort' => 'commentsCount']));
        $this->assertSame(['fixtureone', 'fixturetwo'], $this->names(['sort' => 'commentsCount', 'order' => 'asc']));
        // `order` other than `desc` sorts ascending, as the original.
        $this->assertSame(['fixtureone', 'fixturetwo'], $this->names(['sort' => 'name', 'order' => 'up']));
        // A field outside the projection, or none, sorts by creation, newest first.
        $this->assertSame(['fixturetwo', 'fixtureone'], $this->names(['sort' => 'password']));
        $this->assertSame(['fixturetwo', 'fixtureone'], $this->names(['sort' => 'name; DROP TABLE x']));
        $this->assertSame(['fixturetwo', 'fixtureone'], $this->names([]));
    }

    public function test_the_list_has_pages(): void
    {
        $response = $this->users(['sort' => 'name', 'order' => 'asc', 'page' => '2', 'limit' => '1']);

        $this->assertSame(['fixturetwo'], array_column($response->get_data()['data']['users'], 'name'));
        $this->assertSame([
            'totalItems' => 2,
            'totalPages' => 2,
            'currentPage' => 2,
            'itemsPerPage' => 1,
            'hasNext' => false,
            'hasPrevious' => true,
        ], $response->get_data()['data']['pagination']);
        $this->assertSame(100, $this->users(['limit' => '500'])->get_data()['data']['pagination']['itemsPerPage']);
    }

    public function test_only_profiles_of_wordpress_users_are_listed(): void
    {
        // As a deleted user's profile (anonymized) or an imported one without a WordPress user (decision D2).
        $this->profileColumns($this->user2['profile']->id, ['wp_user_id' => null]);

        $response = $this->users([]);

        $this->assertSame(['fixtureone'], array_column($response->get_data()['data']['users'], 'name'));
        $this->assertSame(1, $response->get_data()['data']['pagination']['totalItems']);
    }

    public function test_a_member_banned_elsewhere_shows_as_banned(): void
    {
        $ban = $this->admin('PATCH', '/client/users/' . $this->vars['AUTHOR_2'] . '/ban', ['cid' => self::CID]);
        $this->assertSame(200, $ban->get_status());

        $users = $this->users(['search' => 'fixturetwo'])->get_data()['data']['users'];

        $this->assertTrue($users[0]['isBanned']);
        $this->assertArrayNotHasKey('password', $users[0]);
    }

    public function test_the_statistics_count_every_comment_of_the_member_on_the_sites_posts(): void
    {
        // A comment on the second post, a day earlier; the post in the trash still counts.
        $this->comment('OTHER_POST_ID', $this->user1, 'On the second post', -self::DAY, ['likes' => 3, 'replies' => 1]);
        $this->updateComment('OTHER_POST_ID', ['post' => $this->post2->id, 'entity' => $this->post2->entity]);
        $this->posts()->moveToTrash($this->post2->id, null);

        $stats = $this->stats([]);

        $this->assertSame(
            ['_id', 'totalComments', 'totalLikesReceived', 'totalRepliesReceived', 'chartData'],
            array_keys($stats)
        );
        $this->assertNull($stats['_id']);
        $this->assertSame(5, $stats['totalComments']);
        $this->assertSame(4, $stats['totalLikesReceived']);
        $this->assertSame(3, $stats['totalRepliesReceived']);
        // One entry per UTC day of the member's comments, oldest first. The days come from the stored times: the
        // test clock is the real one, so near midnight the comment of a day earlier and the scenario's comments
        // (45 to 50 minutes old) can share a day, or the scenario's can span two.
        $this->assertSame($this->commentsPerDay($this->vars['AUTHOR']), $stats['chartData']);
        $this->assertSame(5, array_sum(array_column($stats['chartData'], 'count')));
        $this->assertContains(
            gmdate('Y-m-d', intdiv($this->clock->now - self::DAY, 1000)),
            array_column($stats['chartData'], 'date'),
            'The comment of a day earlier is counted on its own day.'
        );
    }

    public function test_the_statistics_range_applies_only_with_both_dates(): void
    {
        $iso = static fn (int $ms): string => gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . '.000Z';
        $now = $this->clock->now;

        // Inclusive bounds: COMMENT_ID was written 50 minutes ago, REPLY_ID 45.
        $range = ['dateFrom' => $iso($now - 50 * 60000), 'dateTo' => $iso($now - 45 * 60000)];
        $this->assertSame(2, $this->stats($range)['totalComments']);
        $this->assertSame(4, $this->stats(['dateFrom' => $range['dateFrom']])['totalComments']);
        $this->assertSame(4, $this->stats(['dateFrom' => $range['dateFrom'], 'dateTo' => 'soon'])['totalComments']);

        $none = $this->stats(['dateFrom' => $iso($now + 60000), 'dateTo' => $iso($now + 120000)]);
        $this->assertSame(
            ['totalComments' => 0, 'totalLikesReceived' => 0, 'totalRepliesReceived' => 0, 'chartData' => []],
            $none
        );
    }

    public function test_an_unknown_members_statistics_are_empty(): void
    {
        $response = $this->admin('GET', '/client/users/' . str_repeat('f', 64) . '/stats', ['cid' => self::CID]);

        $this->assertSame(200, $response->get_status());
        $this->assertSame(0, $response->get_data()['data']['stats']['totalComments']);
    }

    public function test_the_comments_list_holds_hidden_comments_newest_first_with_a_search_and_pages(): void
    {
        $hide = $this->admin('PATCH', '/client/comments/' . $this->vars['REPLY_ID'] . '/hide', ['cid' => self::CID]);
        $this->assertSame(200, $hide->get_status());

        $all = $this->comments([]);
        $this->assertSame(
            [
                $this->vars['DELETE_ID'],
                $this->vars['NESTED_REPLY_ID'],
                $this->vars['REPLY_ID'],
                $this->vars['COMMENT_ID'],
            ],
            array_column($all['comments'], '_id')
        );
        $this->assertSame([false, true, false, true], array_column($all['comments'], 'visible'));
        $this->assertArrayNotHasKey('hidden_by', $all['comments'][0]);
        $this->assertArrayNotHasKey('hiddenBy', $all['comments'][0]);
        $this->assertSame(
            ['_id' => $this->post->id, 'title' => 'Contract fixture post', 'entity' => $this->post->entity],
            $all['comments'][0]['post']
        );

        $this->assertSame(
            [$this->vars['NESTED_REPLY_ID'], $this->vars['REPLY_ID']],
            array_column($this->comments(['search' => 'REPLY'])['comments'], '_id')
        );
        $this->assertSame([], $this->comments(['search' => '%'])['comments']);

        $page = $this->comments(['page' => '2', 'limit' => '3']);
        $this->assertSame([$this->vars['COMMENT_ID']], array_column($page['comments'], '_id'));
        $this->assertSame(
            ['totalItems' => 4, 'totalPages' => 2, 'currentPage' => 2, 'itemsPerPage' => 3],
            $page['pagination']
        );
    }

    /**
     * @param array<string, string> $query
     */
    private function users(array $query): WP_REST_Response
    {
        $response = $this->admin('GET', '/client/users', $query + ['cid' => self::CID]);
        $this->assertSame(200, $response->get_status());

        return $response;
    }

    /**
     * The listed profiles' names.
     *
     * @param array<string, string> $query
     * @return list<string>
     */
    private function names(array $query): array
    {
        return array_column($this->users($query)->get_data()['data']['users'], 'name');
    }

    /**
     * The first member's statistics.
     *
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function stats(array $query): array
    {
        $response = $this->admin(
            'GET',
            '/client/users/' . $this->vars['AUTHOR'] . '/stats',
            $query + ['cid' => self::CID]
        );
        $this->assertSame(200, $response->get_status());

        return $response->get_data()['data']['stats'];
    }

    /**
     * The first member's comments.
     *
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function comments(array $query): array
    {
        $response = $this->admin(
            'GET',
            '/client/users/' . $this->vars['AUTHOR'] . '/comments-list',
            $query + ['cid' => self::CID]
        );
        $this->assertSame(200, $response->get_status());

        return $response->get_data()['data'];
    }

    /**
     * `{count, date}` per UTC day of the member's stored comments, oldest day first.
     *
     * @return list<array{count: int, date: string}>
     */
    private function commentsPerDay(string $author): array
    {
        $created = $this->db()->get_col($this->db()->prepare(
            'SELECT created_at FROM %i WHERE author = %s',
            $this->table(TableRegistry::COMMENTS),
            $author
        ));
        $days = array_count_values(array_map(static fn (string $at): string => substr($at, 0, 10), $created));
        ksort($days);
        $perDay = [];
        foreach ($days as $date => $count) {
            $perDay[] = ['count' => $count, 'date' => (string) $date];
        }

        return $perDay;
    }

    /**
     * @param array<string, mixed> $columns
     */
    private function profileColumns(string $id, array $columns): void
    {
        $this->assertNotFalse($this->db()->update($this->table(TableRegistry::PROFILES), $columns, ['_id' => $id]));
    }
}
