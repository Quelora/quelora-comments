<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Integrations\Privacy;

use Quelora\Comments\Admin\Usage\UsageServices;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Infrastructure\Database\Repository\Audio\AudioRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Integrations\Privacy\PersonalDataExporter;
use Quelora\Comments\Tests\Unit\Domain\Comments\Audio\AudioCheckTest;

/**
 * The recordings of audio comments in the personal data tools and the Usage tab (stage 11.3, plan
 * specs/audio-comments.md §10, §11): the export holds each recording as a `data:` URL, five a page; the erasure
 * deletes them with `hasAudio`, and a held comment is withdrawn so it can never be approved; the usage body counts
 * them.
 */
final class AudioPrivacyTest extends PrivacyTestCase
{
    public function test_the_export_holds_the_recordings_five_a_page(): void
    {
        $this->buildScenario();
        $audios = new AudioRepository($this->db(), $this->tables, $this->ids, $this->clock);
        $recorded = [];
        for ($i = 0; $i < 6; $i++) {
            $comment = $this->audioComment('Spoken ' . $i);
            $audio = AudioCheckTest::webm(100 + $i);
            $audios->insert($comment->id, $audio, sha1($audio . 'Spoken ' . $i), 100 + $i);
            $recorded[$comment->id] = $audio;
        }

        [$items, $pages] = $this->export('audio', self::EMAIL);

        $this->assertSame(5, PersonalDataExporter::AUDIO_PAGE);
        $this->assertSame(2, $pages);
        $this->assertCount(6, $items);
        foreach ($items as $item) {
            $this->assertSame('quelora-comments-audio', $item['group_id']);
            $values = self::values($item);
            $this->assertSame('data:audio/webm;base64,' . $recorded[$values['Comment ID']], $values['Recording']);
            $this->assertSame('First post', $values['Post']);
        }
        [$comments] = $this->export('comments', self::EMAIL);
        $marked = array_filter(
            $comments,
            static fn (array $item): bool => 'Yes' === (self::values($item)['Audio'] ?? null)
        );
        $this->assertCount(6, $marked);
        $this->assertSame([], $this->export('audio', 'otherwren@example.org')[0]);
    }

    public function test_the_erasure_deletes_the_recordings_and_withdraws_a_held_comment(): void
    {
        $this->buildScenario();
        $audios = new AudioRepository($this->db(), $this->tables, $this->ids, $this->clock);
        $published = $this->audioComment('Published voice');
        $held = $this->audioComment('Held voice', true);
        foreach ([$published, $held] as $comment) {
            $audio = AudioCheckTest::webm();
            $audios->insert($comment->id, $audio, sha1($audio . $comment->text), 2000);
        }
        $this->assertSame(['recordings' => 2, 'bytes' => 4000], $audios->totals());
        $usage = UsageServices::report(
            $this->db(),
            $this->tables,
            new JobRepository($this->db(), $this->tables),
            new CloudMode(new WordPressOptionStore())
        )->body();
        $this->assertSame(['audio' => ['recordings' => 2, 'bytes' => 4000]], $usage['storage']);

        $this->erase(self::EMAIL);

        $this->assertSame(['recordings' => 0, 'bytes' => 0], $audios->totals());
        $rows = $this->db()->get_results(
            $this->db()->prepare(
                'SELECT _id, visible, hidden_by, hasAudio FROM %i WHERE _id IN (%s, %s)',
                $this->tables->name(TableRegistry::COMMENTS),
                $published->id,
                $held->id
            ),
            ARRAY_A
        );
        foreach ($rows as $row) {
            $state = [(string) $row['visible'], $row['hidden_by'], (string) $row['hasAudio']];
            $this->assertSame(['0', 'author', '0'], $state);
        }
        $this->assertCount(2, $rows);
    }

    /**
     * A comment of the member with a recording flag: published, or held for approval.
     */
    private function audioComment(string $text, bool $held = false): CommentRecord
    {
        $base = $this->newComment($this->post1, $this->member);
        $comment = new CommentRecord(
            id: $base->id,
            post: $base->post,
            entity: $base->entity,
            profileId: $base->profileId,
            author: $base->author,
            text: $text,
            createdAt: $base->createdAt,
            updatedAt: $base->updatedAt,
            root: $base->root,
            visible: !$held,
            hasAudio: true,
            hiddenBy: $held ? CommentRecord::HIDDEN_PENDING : null
        );
        $this->comments()->insert($comment);
        $this->clock->advance(1000);

        return $comment;
    }
}
