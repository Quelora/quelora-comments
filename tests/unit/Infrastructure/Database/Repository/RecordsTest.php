<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Database\Repository;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileSettings;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportSubmission;
use Quelora\Comments\Infrastructure\Id\InvalidObjectId;

/**
 * Covers the validation records apply before anything reaches the database.
 */
final class RecordsTest extends TestCase
{
    private const ID = '6b1354000a1b2c3d4e000001';
    private const DATE = '2026-12-05 00:00:00.000';

    public function testPostRowsAreReadWithTheirTypes(): void
    {
        $post = PostRecord::fromRow([
            '_id' => self::ID,
            'entity' => self::ID,
            'reference' => null,
            'title' => 'Title',
            'link' => null,
            'type' => 'article',
            'description' => null,
            'image' => null,
            'config' => '{"limits":{"comment_text":200}}',
            'sharesCount' => '-1',
            'commentCount' => '2',
            'likesCount' => '3',
            'viewsCount' => '0',
            'moreCommentsRef' => null,
            'metadata' => '{"tags":[]}',
            'deletion_status' => 'trash',
            'deletion_movedToTrashAt' => self::DATE,
            'deletion_scheduledPurgeAt' => self::DATE,
            'deletion_movedBy' => null,
            'deletion_movedBy_wp_user_id' => '7',
            'created_at' => self::DATE,
            'updated_at' => self::DATE,
            'wp_post_id' => '34',
        ]);

        self::assertSame(['limits' => ['comment_text' => 200]], $post->config);
        self::assertSame(-1, $post->sharesCount);
        self::assertSame(['tags' => []], $post->metadata);
        self::assertNull($post->moreCommentsRef);
        self::assertSame(7, $post->deletionMovedByWpUserId);
        self::assertSame(34, $post->wpPostId);
    }

    public function testPostStatusIsAnEnum(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PostRecord(self::ID, self::ID, [], self::DATE, self::DATE, deletionStatus: 'deleted');
    }

    public function testLikeTargetsArePostsOrComments(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LikeRecord(self::ID, self::ID, self::ID, 'profile', self::DATE);
    }

    public function testReferencesMustBeObjectIds(): void
    {
        $this->expectException(InvalidObjectId::class);

        new ActivityRecord(self::ID, 'a', self::ID, self::ID, 'name', 'like', self::DATE, referencesEntity: 'post-1');
    }

    public function testActivitiesAcceptMentions(): void
    {
        $activity = new ActivityRecord(self::ID, 'a', self::ID, self::ID, 'name', 'mention', self::DATE);

        self::assertSame('mention', $activity->actionType);
    }

    public function testReportTypesAreTheOriginalEnum(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ReportSubmission(self::ID, 'comment', self::ID, null, self::ID, 'rude');
    }

    public function testProfileSettingsDefaultsAreTheMongoDefaults(): void
    {
        $columns = (new ProfileSettings())->toColumns();

        self::assertSame('everyone', $columns['settings_privacy_showActivity']);
        self::assertSame('es', $columns['settings_interface_defaultLanguage']);
        self::assertSame('system', $columns['settings_interface_defaultTheme']);
        self::assertTrue($columns['settings_notifications_web']);
        self::assertCount(12, $columns);
    }
}
