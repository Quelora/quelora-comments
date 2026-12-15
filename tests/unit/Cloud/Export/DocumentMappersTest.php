<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Export;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Export\Documents\ActivityMapper;
use Quelora\Comments\Cloud\Export\Documents\CommentMapper;
use Quelora\Comments\Cloud\Export\Documents\FlatMapper;
use Quelora\Comments\Cloud\Export\Documents\PostMapper;
use Quelora\Comments\Cloud\Export\Documents\ProfileCommentMapper;
use Quelora\Comments\Cloud\Export\Documents\ProfileFollowingMapper;
use Quelora\Comments\Cloud\Export\Documents\ProfileMapper;
use Quelora\Comments\Cloud\Export\Documents\ReportMapper;
use Quelora\Comments\Cloud\Export\ExtendedJson;
use UnexpectedValueException;

/**
 * Row → document (specs/data-model.md §15.1): Mongo names and nesting, NULL as null or omitted per field, defaults
 * of the fields the plugin does not store, and never a local-only column or `cid`.
 */
final class DocumentMappersTest extends TestCase
{
    private const A = 'aaaaaaaaaaaaaaaaaaaaaaa1';
    private const B = 'bbbbbbbbbbbbbbbbbbbbbbb2';
    private const C = 'ccccccccccccccccccccccc3';
    private const D = 'ddddddddddddddddddddddd4';
    private const T = '2026-12-05 10:00:00.250';
    private const MS = '1796464800250';

    public function testAPostRebuildsDeletionAndDefaultsItsEmptyColumns(): void
    {
        $document = (new PostMapper())->document($this->post(), []);
        $config = (string) json_encode($document['config']);
        $document['config'] = new \stdClass();

        $this->assertSame(
            '{"_id":{"$oid":"' . self::A . '"},"entity":{"$oid":"' . self::B . '"},"reference":"https://x.test/1",'
            . '"title":"T","link":"https://x.test/1","type":"article","description":"D","image":null,'
            . '"config":{},'
            . '"sharesCount":{"$numberInt":"1"},"commentCount":{"$numberInt":"-1"},"likesCount":{"$numberInt":"0"},'
            . '"viewsCount":{"$numberInt":"7"},"moreCommentsRef":[],"metadata":{},'
            . '"deletion":{"status":"trash","movedToTrashAt":{"$date":{"$numberLong":"' . self::MS . '"}},'
            . '"scheduledPurgeAt":null,"movedBy":null},'
            . '"created_at":{"$date":{"$numberLong":"' . self::MS . '"}},'
            . '"updated_at":{"$date":{"$numberLong":"' . self::MS . '"}}}' . "\n",
            ExtendedJson::line($document)
        );
        // The effective configuration, whole: the post's override over the defaults (no site layer given).
        $this->assertStringStartsWith('{"visibility":"public","comment_status":"open","interaction":{', $config);
        $this->assertStringContainsString('"allow_likes":true', $config);
        $this->assertStringContainsString('"limits":{"post_text":{"$numberInt":"1000"},"comment_text":'
            . '{"$numberInt":"200"},"reply_text":{"$numberInt":"200"}}', $config);
        $this->assertStringContainsString('"tags":[]', $config);
        $this->assertStringContainsString('"startTime":null', $config);
    }

    public function testAPostCarriesTheSiteConfigurationItInherits(): void
    {
        $site = ['interaction' => ['allow_likes' => false], 'limits' => ['comment_text' => 300]];
        $row = array_merge($this->post(), ['config' => '{"limits":{"comment_text":150}}']);

        $config = json_encode((new PostMapper(static fn (): array => $site))->document($row, [])['config']);

        $this->assertStringContainsString('"allow_likes":false', (string) $config);
        $this->assertStringContainsString('"comment_text":{"$numberInt":"150"}', (string) $config);
        $this->assertSame('{}', json_encode((new PostMapper())->document($this->post(), [])['metadata']));
    }

    public function testAPostWithoutOptionalTextOmitsThem(): void
    {
        $row = array_merge($this->post(), [
            'reference' => null,
            'title' => null,
            'link' => null,
            'type' => null,
            'description' => null,
            'metadata' => '{"tags":["x"]}',
            'moreCommentsRef' => '["r"]',
        ]);

        $document = (new PostMapper())->document($row, []);

        foreach (['reference', 'title', 'link', 'type', 'description'] as $field) {
            $this->assertArrayNotHasKey($field, $document);
        }
        $this->assertSame('{"tags":["x"]}', json_encode($document['metadata']));
        $this->assertSame(['r'], $document['moreCommentsRef']);
    }

    public function testAProfileNestsItsSettingsAndAddsTheOutOfScopeDefaults(): void
    {
        $document = (new ProfileMapper())->document($this->profile(), []);

        $this->assertSame(
            [
                '_id', 'author', 'name', 'given_name', 'email', 'bookmarksCount', 'commentsCount', 'followersCount',
                'followingCount', 'blockedCount', 'likesCount', 'sharesCount', 'isBanned', 'isDeleted', 'isVerified',
                'lastActivityDate', 'trust', 'pushSubscriptions', 'settings', 'location', 'geohash', 'geoHistory',
                'lastActivityViewed', 'created_at', 'updated_at',
            ],
            array_keys($document)
        );
        $this->assertSame(
            [
                'score' => ['$numberDouble' => '0.75'],
                'level' => ['$numberInt' => '2'],
                'last_calc' => ['$date' => ['$numberLong' => self::MS]],
            ],
            $document['trust']
        );
        $this->assertSame(
            [
                'notifications' => [
                    'web' => true,
                    'email' => false,
                    'push' => true,
                    'newFollowers' => true,
                    'postLikes' => true,
                    'comments' => true,
                    'newPost' => true,
                ],
                'privacy' => ['followerApproval' => false, 'showActivity' => 'followers'],
                'interface' => ['defaultLanguage' => 'en', 'defaultTheme' => 'dark'],
                'session' => ['rememberSession' => true],
            ],
            $document['settings']
        );
        $this->assertTrue($document['isBanned']);
        $this->assertSame([], $document['pushSubscriptions']);
        $this->assertNull($document['location']);
        $this->assertNull($document['geohash']);
        $this->assertSame([], $document['geoHistory']);
    }

    public function testACommentCarriesItsTranslationsInOrderAndNoLocalColumn(): void
    {
        $translations = [
            ['_id' => self::C, 'comment_id' => self::A, 'position' => '0', 'language' => 'en', 'text' => 'Hi',
                'created_at' => self::T],
            ['_id' => self::D, 'comment_id' => self::A, 'position' => '1', 'language' => 'fr', 'text' => 'Salut',
                'created_at' => self::T],
        ];

        $document = (new CommentMapper())->document($this->comment(), $translations);

        $this->assertNull($document['parent']);
        $this->assertSame(['$oid' => self::A], $document['root']);
        $this->assertSame(
            [
                ['_id' => ['$oid' => self::C], 'language' => 'en', 'text' => 'Hi',
                    'created_at' => ['$date' => ['$numberLong' => self::MS]]],
                ['_id' => ['$oid' => self::D], 'language' => 'fr', 'text' => 'Salut',
                    'created_at' => ['$date' => ['$numberLong' => self::MS]]],
            ],
            $document['translates']
        );
        $this->assertSame(
            ['level' => ['$numberInt' => '1'], 'initial_score' => ['$numberInt' => '0']],
            $document['trust_snapshot']
        );
        $this->assertSame(['$numberDouble' => '0.0625'], $document['ranking_score']);
        $this->assertFalse($document['visible']);
        foreach (['hidden_by', 'toxicity_score', 'toxicity_scores', 'cid', 'reference'] as $local) {
            $this->assertArrayNotHasKey($local, $document);
        }
        $this->assertSame([], (new CommentMapper())->document($this->comment(), [])['translates']);
    }

    public function testDerivedCollectionsReuseTheirRowsIds(): void
    {
        $this->assertSame(
            [
                '_id' => ['$oid' => self::A],
                'profile_id' => ['$oid' => self::C],
                'post_id' => ['$oid' => self::B],
                'comment_id' => ['$oid' => self::A],
                'created_at' => ['$date' => ['$numberLong' => self::MS]],
            ],
            (new ProfileCommentMapper())->document($this->comment(), [])
        );
        $follower = ['_id' => self::A, 'profile_id' => self::B, 'follower_id' => self::C, 'created_at' => self::T];
        $this->assertSame(
            [
                '_id' => ['$oid' => self::A],
                'profile_id' => ['$oid' => self::C],
                'following_id' => ['$oid' => self::B],
                'created_at' => ['$date' => ['$numberLong' => self::MS]],
            ],
            (new ProfileFollowingMapper())->document($follower, [])
        );
    }

    public function testAReportNestsItsEntriesWithNullDefaults(): void
    {
        $report = [
            '_id' => self::A, 'target_id' => self::B, 'target_type' => 'profile', 'reported_profile' => self::B,
            'context_id' => null, 'status' => 'pending', 'resolution_reason' => null, 'created_at' => self::T,
            'updated_at' => self::T,
        ];
        $entry = [
            '_id' => self::C, 'report_id' => self::A, 'position' => '0', 'profile_id' => self::D,
            'report_type' => 'spam', 'reason' => null, 'source' => 'community', 'created_at' => self::T,
        ];

        $document = (new ReportMapper())->document($report, [$entry]);

        $this->assertNull($document['context_id']);
        $this->assertNull($document['resolution_reason']);
        $this->assertSame(
            [[
                '_id' => ['$oid' => self::C],
                'profile_id' => ['$oid' => self::D],
                'report_type' => 'spam',
                'reason' => null,
                'source' => 'community',
                'created_at' => ['$date' => ['$numberLong' => self::MS]],
            ]],
            $document['reports']
        );
    }

    public function testAnActivityOmitsAnEmptyTargetAndKeepsNullReferences(): void
    {
        $row = [
            '_id' => self::A, 'author' => 'h', 'target_profile_id' => self::B, 'profile_id' => self::C,
            'author_username' => 'user1', 'picture' => null, 'action_type' => 'follower', 'target_type' => null,
            'target_id' => null, 'target_preview' => null, 'target_author' => null, 'created_at' => self::T,
            'references_profileId' => self::C, 'references_replyId' => null, 'references_commentId' => null,
            'references_entity' => null,
        ];

        $document = (new ActivityMapper())->document($row, []);

        $this->assertArrayNotHasKey('target', $document);
        $this->assertArrayNotHasKey('picture', $document);
        $this->assertSame(
            ['profileId' => ['$oid' => self::C], 'replyId' => null, 'commentId' => null, 'entity' => null],
            $document['references']
        );

        $row['target_type'] = 'comment';
        $row['target_id'] = self::D;
        $this->assertSame(
            ['type' => 'comment', 'id' => ['$oid' => self::D]],
            (new ActivityMapper())->document($row, [])['target']
        );
    }

    public function testFlatCollectionsCopyTheirFields(): void
    {
        $request = [
            '_id' => self::A, 'profile_id' => self::B, 'target_id' => self::C, 'status' => 'pending',
            'created_at' => self::T, 'responded_at' => null,
        ];
        $this->assertArrayNotHasKey('responded_at', FlatMapper::followRequests()->document($request, []));
        $request['responded_at'] = self::T;
        $this->assertSame(
            ['$date' => ['$numberLong' => self::MS]],
            FlatMapper::followRequests()->document($request, [])['responded_at']
        );

        $block = [
            '_id' => self::A, 'blocker_id' => self::B, 'blocked_id' => self::C, 'blocked_author' => 'h',
            'created_at' => self::T, 'reason' => 'other',
        ];
        $this->assertSame(
            ['_id', 'blocker_id', 'blocked_id', 'blocked_author', 'created_at', 'reason'],
            array_keys(FlatMapper::blocks()->document($block, []))
        );
    }

    public function testAMissingColumnFailsInsteadOfExportingLess(): void
    {
        $row = $this->post();
        unset($row['image']);

        $this->expectException(UnexpectedValueException::class);
        (new PostMapper())->document($row, []);
    }

    /**
     * @return array<string, string|null>
     */
    private function post(): array
    {
        return [
            '_id' => self::A, 'entity' => self::B, 'reference' => 'https://x.test/1', 'title' => 'T',
            'link' => 'https://x.test/1', 'type' => 'article', 'description' => 'D', 'image' => null,
            'config' => '{"limits":{"comment_text":200},"tags":[]}', 'sharesCount' => '1', 'commentCount' => '-1',
            'likesCount' => '0', 'viewsCount' => '7', 'moreCommentsRef' => null, 'metadata' => null,
            'deletion_status' => 'trash', 'deletion_movedToTrashAt' => self::T, 'deletion_scheduledPurgeAt' => null,
            'deletion_movedBy' => null, 'deletion_movedBy_wp_user_id' => '3', 'created_at' => self::T,
            'updated_at' => self::T, 'wp_post_id' => '12',
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function profile(): array
    {
        $row = [
            '_id' => self::A, 'author' => 'hash', 'name' => 'user1', 'given_name' => 'Ana', 'family_name' => null,
            'email' => 'ana@example.test', 'picture' => null, 'background' => null, 'locale' => null,
            'bookmarksCount' => '1', 'commentsCount' => '2', 'followersCount' => '3', 'followingCount' => '4',
            'blockedCount' => '5', 'likesCount' => '6', 'sharesCount' => '7', 'isBanned' => '1', 'isDeleted' => '0',
            'isVerified' => '0', 'lastActivityDate' => self::T, 'trust_score' => '0.75', 'trust_level' => '2',
            'trust_last_calc' => self::T, 'settings_privacy_followerApproval' => '0',
            'settings_privacy_showActivity' => 'followers', 'settings_interface_defaultLanguage' => 'en',
            'settings_interface_defaultTheme' => 'dark', 'settings_session_rememberSession' => '1',
            'lastActivityViewed' => self::T, 'created_at' => self::T, 'updated_at' => self::T, 'wp_user_id' => '9',
        ];
        foreach (['web', 'email', 'push', 'newFollowers', 'postLikes', 'comments', 'newPost'] as $key) {
            $row['settings_notifications_' . $key] = 'email' === $key ? '0' : '1';
        }

        return $row;
    }

    /**
     * @return array<string, string|null>
     */
    private function comment(): array
    {
        return [
            '_id' => self::A, 'post' => self::B, 'entity' => self::D, 'parent' => null, 'root' => self::A,
            'profile_id' => self::C, 'author' => 'hash', 'text' => 'Hello', 'reference' => null, 'language' => 'en',
            'repliesCount' => '0', 'likesCount' => '2', 'visible' => '0', 'trust_snapshot_level' => '1',
            'trust_snapshot_initial_score' => '0', 'hasAudio' => '0', 'ranking_score' => '0.0625',
            'created_at' => self::T, 'updated_at' => self::T, 'hidden_by' => 'author', 'toxicity_score' => '0.1',
            'toxicity_scores' => '{"toxicity":0.1}',
        ];
    }
}
