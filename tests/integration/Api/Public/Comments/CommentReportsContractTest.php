<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Infrastructure\Database\TableRegistry;

/**
 * `POST .../report`, `GET .../translate` and `GET /comments/audio/{comment}` (specs/public-api.md §5.6-§5.8)
 * against the golden fixtures. CommentReportsContractPersistentCacheTest runs the same cases on a persistent object
 * cache.
 */
class CommentReportsContractTest extends CommentsTestCase
{
    public function test_reports_answer_as_recorded(): void
    {
        $this->assertRecorded('comments/report-invalid-reason');
        $this->assertRecorded('comments/report');
        $this->assertRecorded('comments/report-repeat');
        $this->assertRecorded('comments/report-by-second-user');

        // The invalid one left nothing; the repeat added nothing.
        $this->assertSame(['other', 'spam'], $this->entryTypes());
    }

    public function test_report_errors_answer_as_recorded(): void
    {
        foreach (['report-invalid-id', 'report-unknown-comment'] as $case) {
            $this->assertRecorded('comments/' . $case);
        }
        $this->assertSame([], $this->entryTypes());
    }

    public function test_a_report_may_block_the_author(): void
    {
        $response = $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['COMMENT_ID_2'] . '/report',
            ['Authorization' => 'Bearer ' . $this->user1['token']],
            ['reason' => 'abuse', 'blockUser' => true]
        );

        $this->assertSame(['message' => 'Comment reported successfully.', 'blocked' => true], $this->body($response));
        $this->assertSame(1, $this->profileCounter($this->user1['profile']->id, 'blockedCount'));
    }

    public function test_an_observation_longer_than_500_characters_is_refused(): void
    {
        $observation = str_repeat('a', 501);
        $response = $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['COMMENT_ID_2'] . '/report',
            ['Authorization' => 'Bearer ' . $this->user1['token']],
            ['reason' => 'spam', 'observation' => $observation]
        );

        $this->assertSame(500, $response->get_status());
        $this->assertSame(
            'Report validation failed: reports.0.reason: Path `reason` (`' . $observation
            . '`) is longer than the maximum allowed length (500).',
            $this->body($response)['error']['message']
        );
    }

    public function test_translation_is_not_available(): void
    {
        // The recorded stack had no provider either and failed with a 500; §5.7 recommends 503 for the port.
        $response = $this->send('comments/translate');

        $this->assertSame(500, $this->fixture('comments/translate')->status);
        $this->assertSame(503, $response->status);
        $this->assertEquals((object) ['message' => 'Translation is not available.'], $response->body);
    }

    public function test_translate_errors_answer_as_recorded(): void
    {
        foreach (['translate-invalid-id', 'translate-unknown-comment'] as $case) {
            $this->assertRecorded('comments/' . $case);
        }
    }

    public function test_audio_answers_as_recorded(): void
    {
        foreach (['audio-no-audio', 'audio-invalid-id', 'audio-unknown-comment'] as $case) {
            $this->assertRecorded('comments/' . $case);
        }
    }

    /**
     * `report_type` of every stored report entry, sorted.
     *
     * @return list<string>
     */
    private function entryTypes(): array
    {
        $types = $this->db()->get_col(
            $this->db()->prepare('SELECT report_type FROM %i', $this->table(TableRegistry::REPORT_ENTRIES))
        );
        sort($types);

        return $types;
    }
}
