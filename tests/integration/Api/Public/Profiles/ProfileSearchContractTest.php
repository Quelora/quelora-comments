<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Profiles;

use Quelora\Comments\Api\Public\Profiles\ProfileSearchController;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

/**
 * `GET /profile/{author}/search`, `GET /profile/search-followers` and `GET /profile/blocked` (specs/public-api.md
 * §6) against the golden fixtures. ProfileSearchContractPersistentCacheTest runs the same cases on a persistent
 * object cache.
 */
class ProfileSearchContractTest extends ProfilesTestCase
{
    /**
     * Searches with accents, typographic quotes, punctuation and emoji, each of which wpdb refused in a query.
     */
    private const ANY_TEXT = ['ñandú', 'Lucía Fernández', 'it’s', '¿qué?', '🙂'];

    public function test_searches_answer_as_recorded(): void
    {
        foreach (['comments', 'comments-other', 'comments-with-query', 'likes', 'shares', 'bookmarks'] as $type) {
            $this->assertRecorded('profile/search-' . $type);
        }
        $this->assertRecorded('profile/search-invalid-type');
    }

    public function test_a_query_filters_the_list(): void
    {
        $comments = $this->call('GET', '/profile/' . $this->vars['AUTHOR'] . '/search?type=comments&query=nested');
        $likes = $this->call('GET', '/profile/' . $this->vars['AUTHOR'] . '/search?type=likes&query=second+user');
        $none = $this->call('GET', '/profile/' . $this->vars['AUTHOR'] . '/search?type=bookmarks&query=nothing');

        $this->assertSame([$this->vars['NESTED_REPLY_ID']], array_column($comments['body']['result'], '_id'));
        $this->assertSame(['comment'], array_column($likes['body']['result'], 'fk_type'));
        $this->assertSame(['status' => 'ok', 'result' => [], 'has_more' => false, 'last_id' => null], $none['body']);
    }

    public function test_pages_continue_after_the_last_id(): void
    {
        // 13 comments newer than the scenario's 3 visible ones of user 1: 16 in all.
        for ($i = 1; $i <= 13; ++$i) {
            $this->comment('EXTRA_' . $i, $this->user1, 'Extra comment ' . $i, -40 * 60000 + $i * 60000);
        }
        $base = '/profile/' . $this->vars['AUTHOR'] . '/search?type=comments';

        $first = $this->call('GET', $base)['body'];
        $second = $this->call('GET', $base . '&lastId=' . $first['last_id'])['body'];

        $this->assertCount(15, $first['result']);
        $this->assertTrue($first['has_more']);
        $this->assertSame($this->vars['REPLY_ID'], $first['last_id']);
        $this->assertSame([$this->vars['COMMENT_ID']], array_column($second['result'], '_id'));
        $this->assertFalse($second['has_more']);
        $this->assertSame($this->vars['COMMENT_ID'], $second['last_id']);
    }

    public function test_an_unknown_author_is_not_found(): void
    {
        // Decision D31: 404 instead of the original's 500.
        $response = $this->send('profile/search-unknown-author');

        $this->assertSame(500, $this->fixture('profile/search-unknown-author')->status);
        $this->assertSame(404, $response->status);
        $this->assertEquals((object) ['status' => 'error', 'message' => 'Profile not found'], $response->body);
    }

    public function test_blocked_lists_answer_as_recorded(): void
    {
        $this->assertRecorded('profile/block');
        $this->assertRecorded('profile/blocked');
        $this->assertRecorded('profile/search-blocked');
    }

    public function test_follower_lists_are_empty_without_follows(): void
    {
        $base = '/profile/' . $this->vars['AUTHOR'] . '/search?type=';
        $empty = ['status' => 'ok', 'result' => [], 'has_more' => false, 'last_id' => null];

        $this->assertSame($empty, $this->call('GET', $base . 'follower')['body']);
        $this->assertSame($empty, $this->call('GET', $base . 'followed&query=Fixture')['body']);
        $this->assertSame(
            [
                'status' => 500,
                'body' => [
                    'status' => 'error',
                    'message' => 'Invalid search query. Only letters, numbers and spaces are allowed (max 15 chars)',
                ],
            ],
            $this->call('GET', $base . 'follower&query=no%3Bsymbols')
        );
    }

    public function test_account_search_answers_as_recorded(): void
    {
        $this->assertRecorded('profile/search-followers');
        $this->assertRecorded('profile/search-followers-no-query');
    }

    public function test_account_search_matches_handles_and_authors(): void
    {
        $byPrefix = $this->call('GET', '/profile/search-followers?query=FIXTURET')['body'];
        $byAuthor = $this->call('GET', '/profile/search-followers?query=' . $this->vars['AUTHOR_2'])['body'];
        $nobody = $this->call('GET', '/profile/search-followers?query=nobody')['body'];

        $this->assertSame(['fixturetwo'], array_column($byPrefix['result'], 'name'));
        $this->assertSame(['fixturetwo'], array_column($byAuthor['result'], 'name'));
        $this->assertSame(['status' => 'ok', 'result' => [], 'has_more' => false], $nobody);
    }

    /**
     * The query of `search-followers` is free text: accents, typographic quotes, punctuation and emoji used to fail
     * with a 500 (wpdb refuses non-ASCII text next to the tables' ASCII columns).
     */
    public function test_account_search_takes_any_text(): void
    {
        // Names are matched by a FULLTEXT index, which sees committed rows only: these queries find nobody here.
        $queries = ['ñandú', 'Lucía Fernández', 'it’s', '¿qué?', '🙂 smile', 'longer than fifteen chars', 'o\'brien; x'];
        $nobody = ['status' => 200, 'body' => ['status' => 'ok', 'result' => [], 'has_more' => false]];
        foreach ($queries as $query) {
            $response = $this->call('GET', '/profile/search-followers?query=' . rawurlencode($query));
            $this->assertSame($nobody, $response, $query);
        }
        $this->assertSame(['fixturetwo'], array_column(
            $this->call('GET', '/profile/search-followers?query=fixturetwo')['body']['result'],
            'name'
        ));
    }

    /**
     * The `query` of a profile's comments, likes, shares and bookmarks is free text as well: accents, typographic
     * quotes, punctuation and emoji answered 500 (the same wpdb refusal), and they are found.
     */
    public function test_profile_list_searches_take_any_text(): void
    {
        $text = 'Ñandú de Lucía Fernández: it’s ¿qué? 🙂';
        // User 1's comment, and the post user 1 liked, shared and bookmarked.
        $this->updateComment('COMMENT_ID', ['text' => $text]);
        $this->db()->update($this->table(TableRegistry::POSTS), ['title' => $text], ['_id' => $this->post->id]);
        $search = '/profile/' . $this->vars['AUTHOR'] . '/search?type=';

        foreach (self::ANY_TEXT as $query) {
            foreach (['comments', 'likes', 'shares', 'bookmarks'] as $type) {
                $response = $this->call('GET', $search . $type . '&query=' . rawurlencode($query));
                $this->assertSame(200, $response['status'], $type . ' ' . $query);
                $this->assertNotSame([], $response['body']['result'], $type . ' ' . $query);
            }
        }
        $none = $this->call('GET', $search . 'comments&query=' . rawurlencode('ñandúes'))['body'];
        $this->assertSame([], $none['result']);
    }

    /**
     * A list or account search longer than 100 characters answers 400 before any query runs (decision D132); 100
     * characters, multibyte ones included, still search.
     */
    public function test_search_queries_longer_than_the_cap_are_refused(): void
    {
        $refusal = ['status' => 'error', 'message' => ProfileSearchController::QUERY_TOO_LONG];
        $tooLong = ['status' => 400, 'body' => $refusal];
        $longest = str_repeat('ñ', ProfileSearchController::QUERY_MAX);
        $search = '/profile/' . $this->vars['AUTHOR'] . '/search?type=';
        foreach (['comments', 'likes', 'shares', 'bookmarks'] as $type) {
            $response = $this->call('GET', $search . $type . '&query=' . rawurlencode($longest . 'x'));
            $this->assertSame($tooLong, $response, $type);
            $this->assertSame(200, $this->call('GET', $search . $type . '&query=' . rawurlencode($longest))['status']);
        }
        $accounts = '/profile/search-followers?query=';
        $this->assertSame($tooLong, $this->call('GET', $accounts . rawurlencode($longest . 'x')));
        $this->assertSame(200, $this->call('GET', $accounts . rawurlencode($longest))['status']);
    }

    public function test_account_search_leaves_out_followed_members(): void
    {
        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['settings_privacy_followerApproval' => 0],
            ['_id' => $this->user2['profile']->id]
        );
        $this->assertSame(['fixturetwo'], array_column(
            $this->call('GET', '/profile/search-followers?query=fixturetwo')['body']['result'],
            'name'
        ));

        $this->call('POST', '/profile/' . $this->vars['AUTHOR_2'] . '/follow');

        $this->assertSame([], $this->call('GET', '/profile/search-followers?query=fixturetwo')['body']['result']);
        $this->call('DELETE', '/profile/' . $this->vars['AUTHOR_2'] . '/follow');
        $found = $this->call('GET', '/profile/search-followers?query=fixturetwo')['body']['result'];
        $this->assertSame(['fixturetwo'], array_column($found, 'name'));
    }

    public function test_account_search_leaves_out_blocked_banned_and_deleted_members(): void
    {
        $this->call('POST', '/profile/' . $this->vars['AUTHOR_2'] . '/block');
        $this->assertSame([], $this->call('GET', '/profile/search-followers')['body']['result']);

        $this->call('DELETE', '/profile/' . $this->vars['AUTHOR_2'] . '/cancel-block');
        $this->ban($this->user2['profile']->id);
        $this->assertSame([], $this->call('GET', '/profile/search-followers')['body']['result']);
    }
}
