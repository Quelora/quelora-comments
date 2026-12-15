<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Moderation;

use Quelora\Comments\Infrastructure\Database\TableRegistry;
use WP_REST_Response;

/**
 * The moderation queue beyond the fixtures (specs/admin-api.md M1, M2): what resolving changes and what it leaves,
 * the reason's rules, the sort and pages, the reports whose documents are gone, and the queue after a moderator
 * hides a comment or bans its author (the reports screen's actions).
 */
final class ReportsTest extends ModerationTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        $this->reportScenario();
    }

    public function test_resolving_takes_the_report_out_of_the_queue_and_leaves_the_rest(): void
    {
        $this->assertSame(4, $this->queue()['pagination']['totalItems']);
        $reason = '  <b>Spam</b> & "quoted"  ';

        $response = $this->resolve('REPORT_ID', ['resolution_reason' => $reason]);

        $this->assertSame(200, $response->get_status());
        $this->assertSame('<b>Spam</b> & "quoted"', $response->get_data()['data']['resolution_reason'], 'Trimmed.');
        $this->assertSame(
            ['status' => 'resolved', 'resolution_reason' => '<b>Spam</b> & "quoted"'],
            $this->reportRow('REPORT_ID', ['status', 'resolution_reason'])
        );
        $this->assertNotContains($this->vars['REPORT_ID'], $this->queueIds());
        $this->assertCount(3, $this->queueIds());
        // The comment and its author are not touched.
        $this->assertTrue((bool) (int) $this->rowById($this->vars['COMMENT_ID_2'])['visible']);
        $this->assertFalse($this->isBanned($this->user2['profile']->id));

        // Resolving again answers the resolved report and keeps its reason.
        $again = $this->resolve('REPORT_ID', []);
        $this->assertSame(200, $again->get_status());
        $this->assertSame('<b>Spam</b> & "quoted"', $again->get_data()['data']['resolution_reason']);
    }

    public function test_the_reason_is_optional_and_at_most_300_characters(): void
    {
        $tooLong = $this->resolve('REPORT_ID', ['resolution_reason' => str_repeat('é', 301)]);

        $this->assertSame(400, $tooLong->get_status());
        $this->assertSame(
            ['success' => false, 'error' => 'Resolution reason cannot exceed 300 characters'],
            $tooLong->get_data()
        );
        $this->assertSame('pending', $this->reportRow('REPORT_ID', ['status'])['status']);

        $this->assertSame(200, $this->resolve('REPORT_ID', ['resolution_reason' => '   '])->get_status());
        $this->assertNull($this->reportRow('REPORT_ID', ['resolution_reason'])['resolution_reason']);
        $response = $this->resolve('PROFILE_REPORT_ID', ['resolution_reason' => str_repeat('é', 300)]);
        $this->assertSame(200, $response->get_status(), 'Not ASCII.');
        $this->assertSame(str_repeat('é', 300), $response->get_data()['data']['resolution_reason']);
    }

    public function test_another_cid_is_refused(): void
    {
        $other = ['cid' => 'QU-ABCDEFGH-IJKLM'];

        $list = $this->admin('GET', '/client/reports', $other);
        $resolve = $this->admin('PATCH', '/client/reports/' . $this->vars['REPORT_ID'] . '/resolve', $other, []);

        foreach ([$list, $resolve] as $response) {
            $this->assertSame(403, $response->get_status());
            $this->assertSame(['success' => false, 'error' => 'Access denied'], $response->get_data());
        }
        $this->assertSame('pending', $this->reportRow('REPORT_ID', ['status'])['status']);
    }

    public function test_sort_order_and_pages(): void
    {
        // A third member's entry on REPLY_ID's report puts it first by count.
        $member = $this->member();
        $this->newRequest();
        $this->assertSame(200, $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['REPLY_ID'] . '/report',
            ['Authorization' => 'Bearer ' . $member['token']],
            ['reason' => 'abuse']
        )->get_status());
        $replyReport = $this->reportOf($this->vars['REPLY_ID']);
        $newestFirst = [
            $this->reportOf($this->user1['profile']->id),
            $this->vars['PROFILE_REPORT_ID'],
            $this->vars['REPORT_ID'],
        ];

        $this->assertSame([$replyReport, ...$newestFirst], $this->queueIds());
        $this->assertSame([$replyReport, ...$newestFirst], $this->queueIds(['sort' => 'nope']), 'Unknown sort.');
        $this->assertSame(
            [...$newestFirst, $replyReport],
            $this->queueIds(['sort' => 'report_count', 'order' => 'asc'])
        );
        $this->assertSame(
            [$this->vars['REPORT_ID'], $replyReport, $this->vars['PROFILE_REPORT_ID'], $newestFirst[0]],
            $this->queueIds(['sort' => 'created_at', 'order' => 'asc'])
        );
        $page = $this->queue(['page' => '2', 'limit' => '3']);
        $this->assertSame([$this->vars['REPORT_ID']], array_column($page['reports'], '_id'));
        $this->assertSame(
            ['totalItems' => 4, 'totalPages' => 2, 'currentPage' => 2, 'itemsPerPage' => 3],
            $page['pagination']
        );
        $types = array_column($this->queue()['reports'], 'reports', '_id')[$replyReport];
        $this->assertSame([['report_type' => 'other'], ['report_type' => 'abuse']], $types, 'In entry order.');
    }

    public function test_the_queue_shows_what_moderators_did_and_leaves_out_what_is_gone(): void
    {
        $this->admin('PATCH', '/client/comments/' . $this->vars['COMMENT_ID_2'] . '/hide', ['cid' => self::CID]);
        $this->admin('PATCH', '/client/users/' . $this->vars['AUTHOR'] . '/ban', ['cid' => self::CID]);

        $items = array_column($this->queue()['reports'], null, '_id');
        $this->assertFalse($items[$this->vars['REPORT_ID']]['comment']['visible'], 'Hidden, still reported.');
        $this->assertSame('moderator', $items[$this->vars['REPORT_ID']]['comment']['hiddenBy'], 'D77.');
        $replyReport = $items[$this->reportOf($this->vars['REPLY_ID'])];
        $this->assertTrue($replyReport['reported_profile_doc']['isBanned']);
        $this->assertArrayNotHasKey('hiddenBy', $replyReport['comment'], 'Visible: as recorded.');

        // The second member's profile is gone: its profile report has nothing left to act on; the report of their
        // comment stays, without the profile.
        $this->db()->delete($this->table(TableRegistry::PROFILES), ['_id' => $this->user2['profile']->id]);
        $this->db()->delete($this->table(TableRegistry::COMMENTS), ['_id' => $this->vars['COMMENT_ID_2']]);

        $queue = $this->queue();
        $items = array_column($queue['reports'], null, '_id');
        $this->assertSame(3, $queue['pagination']['totalItems']);
        $this->assertArrayNotHasKey($this->vars['PROFILE_REPORT_ID'], $items);
        $this->assertArrayNotHasKey('reported_profile_doc', $items[$this->vars['REPORT_ID']]);
        $this->assertArrayNotHasKey('comment', $items[$this->vars['REPORT_ID']], 'The comment is gone too.');
        $this->assertSame($this->post->id, $items[$this->vars['REPORT_ID']]['post']['_id']);
    }

    public function test_the_queue_tells_a_comment_its_author_deleted_from_a_hidden_one(): void
    {
        $this->newRequest();
        $deleted = $this->dispatch(
            'DELETE',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['REPLY_ID'] . '/delete',
            ['Authorization' => 'Bearer ' . $this->user1['token']]
        );
        $this->assertSame(200, $deleted->get_status());

        $reply = array_column($this->queue()['reports'], null, '_id')[$this->reportOf($this->vars['REPLY_ID'])];
        $this->assertSame(
            [
                '_id' => $this->vars['REPLY_ID'],
                'text' => 'Contract fixture reply',
                'visible' => false,
                'hiddenBy' => 'author',
            ],
            $reply['comment']
        );
        $refused = $this->admin('PATCH', '/client/comments/' . $this->vars['REPLY_ID'] . '/unhide');
        $this->assertSame(409, $refused->get_status(), 'Decision D77.');
    }

    /**
     * Resolves a scenario report as the administrator.
     *
     * @param array<string, mixed> $body
     */
    private function resolve(string $name, array $body): WP_REST_Response
    {
        return $this->admin('PATCH', '/client/reports/' . $this->vars[$name] . '/resolve', [], $body);
    }

    /**
     * The M1 data, as the administrator.
     *
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function queue(array $query = []): array
    {
        $response = $this->admin('GET', '/client/reports', $query + ['cid' => self::CID]);
        $this->assertSame(200, $response->get_status());

        return $response->get_data()['data'];
    }

    /**
     * Ids of the listed reports, in order.
     *
     * @param array<string, string> $query
     * @return list<string>
     */
    private function queueIds(array $query = []): array
    {
        return array_column($this->queue($query)['reports'], '_id');
    }

    /**
     * Columns of a scenario report as stored.
     *
     * @param list<string> $columns
     * @return array<string, mixed>
     */
    private function reportRow(string $name, array $columns): array
    {
        $row = $this->db()->get_row(
            $this->db()->prepare(
                'SELECT * FROM %i WHERE _id = %s',
                $this->table(TableRegistry::REPORTS),
                $this->vars[$name]
            ),
            ARRAY_A
        );
        $this->assertIsArray($row);

        return array_map(static fn (string $column): mixed => $row[$column], array_combine($columns, $columns));
    }
}
