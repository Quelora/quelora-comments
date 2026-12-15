<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud\Import;

use Quelora\Comments\Tests\Integration\Cloud\Export\ExportSeed;

/**
 * The import of stage 5.8 end to end: a seeded site is exported (the cloud's document format), its community data is
 * removed, and the package comes back through the import's routes and jobs:
 *
 * - before the confirmation the import shows what stays behind in the cloud and writes nothing;
 * - after it every row is back as it was, but for what is the site's own (links to WordPress, moderator's hiding,
 *   toxicity) and what is recomputed (counters, the post's configuration as overrides);
 * - importing the same package again changes nothing;
 * - posts and profiles without a WordPress post or account are in the report.
 */
final class ImportFlowTest extends ImportTestCase
{
    /** Columns that are the site's own or recomputed (compared apart, or not at all). */
    private const LOCAL = [
        'posts' => [
            'wp_post_id',
            'deletion_movedBy_wp_user_id',
            'config',
            'commentCount',
            'likesCount',
            'sharesCount',
        ],
        'profiles' => [
            'wp_user_id',
            'commentsCount',
            'followersCount',
            'followingCount',
            'likesCount',
            'sharesCount',
            'bookmarksCount',
            'blockedCount',
        ],
        'comments' => ['hidden_by', 'toxicity_score', 'toxicity_scores', 'repliesCount', 'likesCount'],
    ];

    public function test_an_exported_site_comes_back_and_twice_is_once(): void
    {
        global $wpdb;
        ExportSeed::insert($wpdb);
        $files = $this->exportedFiles();
        $before = self::snapshot();
        self::emptyCommunity();
        $users = count_users()['total_users'];
        $package = $this->cloudPackage($files);

        // Checked: what stays behind is shown, nothing is written.
        $ready = $this->checked($package);
        $this->assertSame('ready', $ready['status'], (string) wp_json_encode($ready));
        $this->assertSame(['enterpriseprofiles' => 3, 'pushsubscriptions' => 2], $ready['excluded']['collections']);
        $this->assertSame(['profiles.passkeys'], $ready['excluded']['fields']);
        $this->assertSame(['Synthetic warning of the package.'], $ready['warnings']);
        $this->assertSame([], $ready['notImported']);
        $this->assertTrue($ready['users']['choiceNeeded'], 'The test site does not let visitors register.');
        $this->assertSame(2, $ready['package']['collections']['posts']);
        $this->assertFalse($ready['package']['adoptsCid']);
        foreach (self::snapshot() as $table => $rows) {
            $this->assertSame([], $rows, "{$table}: nothing imported before the confirmation");
        }
        $unchosen = $this->call('POST', '/cloud/import/confirm', []);
        $this->assertSame(409, $unchosen->get_status());
        $this->assertSame('users_choice_needed', $this->body($unchosen)['code']);

        // Imported: the rows are back.
        $done = $this->confirmed(['users' => 'unlinked']);
        $after = self::snapshot();
        $this->assertSame(self::shared($before), self::shared($after));
        $report = $done['report'];
        $this->assertSame(['read' => 2, 'imported' => 2, 'skipped' => 0], $report['collections']['posts']);
        $this->assertSame(['read' => 2, 'imported' => 2, 'skipped' => 0], $report['collections']['reports']);
        $this->assertArrayNotHasKey('profilecomments', $report['collections'], 'Derived: rebuilt, not read.');
        $this->assertSame([], $report['skipped'] ?? []);
        $this->assertSame(2, $report['posts']['unlinked'], 'No WordPress post has their entities.');
        $this->assertEqualsCanonicalizing(
            [ExportSeed::POST_FULL, ExportSeed::POST_BARE],
            array_column($report['posts']['sample'], 'id')
        );
        $this->assertSame(2, $report['profiles']['unlinked']);
        $this->assertEqualsCanonicalizing(
            ['synthuser1', 'synthuser2'],
            array_column($report['profiles']['sample'], 'name')
        );
        $this->assertFalse($report['switched'], 'The site was in local mode.');
        $this->assertSame($users, count_users()['total_users'], 'users: unlinked creates no account.');

        // The site's own and recomputed values.
        $comments = array_column($after['comments'], null, '_id');
        $this->assertSame('author', $comments[ExportSeed::COMMENT_HIDDEN]['hidden_by']);
        $this->assertNull($comments[ExportSeed::COMMENT_VISIBLE]['hidden_by']);
        $this->assertSame('0', $comments[ExportSeed::COMMENT_VISIBLE]['repliesCount'], 'Its one reply is hidden.');
        $posts = array_column($after['posts'], null, '_id');
        $this->assertSame('{}', $posts[ExportSeed::POST_BARE]['config'], 'An inherited configuration stays inherited.');
        $this->assertNull($posts[ExportSeed::POST_FULL]['wp_post_id']);
        $profiles = array_column($after['profiles'], null, '_id');
        $this->assertSame('1', $profiles[ExportSeed::PROFILE_BARE]['followersCount']);
        $this->assertSame('1', $profiles[ExportSeed::PROFILE_FULL]['followingCount']);

        // Twice is once.
        $again = $this->imported($package);
        $this->assertSame($after, self::snapshot());
        $this->assertSame($report['collections'], $again['report']['collections']);
    }

    public function test_the_import_links_posts_and_members_and_creates_accounts(): void
    {
        $postId = (int) self::factory()->post->create(['post_status' => 'publish']);
        $userId = (int) self::factory()->user->create(['user_email' => 'member@example.test']);
        $entity = substr(hash('sha256', 'post-' . $postId), 0, 24);
        $byAuthor = (int) self::factory()->user->create();
        self::emptyCommunity();
        global $wpdb;
        // The post's own sync job would create its Quelora post before the import's: the import links it here.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test clearing the plugin's own queue.
        $wpdb->query($wpdb->prepare('DELETE FROM %i', $wpdb->prefix . 'quelora_jobs'));
        $files = [
            'posts' => [
                self::post('6a0000000000000000000a11', $entity),
                self::post('6a0000000000000000000a12', '6a0000000000000000000e99'),
            ],
            'profiles' => [
                self::profile('6a0000000000000000000b11', hash('sha256', (string) $byAuthor), 'byauthor', null),
                self::profile('6a0000000000000000000b12', 'cloud-author-email', 'byemail', 'Member@Example.test'),
                self::profile('6a0000000000000000000b13', 'cloud-author-new', 'newmember', 'new@example.test'),
                self::profile('6a0000000000000000000b14', 'cloud-author-none', 'noemail', null),
            ],
        ];
        $users = count_users()['total_users'];

        $done = $this->imported($this->cloudPackage($files), ['users' => 'create']);

        $report = $done['report'];
        $this->assertSame(1, $report['posts']['linked']);
        $this->assertSame(1, $report['posts']['unlinked']);
        $this->assertSame('6a0000000000000000000a12', $report['posts']['sample'][0]['id']);
        $this->assertSame(
            ['author' => 1, 'email' => 1, 'created' => 1, 'no_email' => 1],
            $report['profiles']['outcomes']
        );
        $this->assertSame(
            [['id' => '6a0000000000000000000b14', 'name' => 'noemail', 'outcome' => 'no_email']],
            $report['profiles']['sample']
        );
        $after = self::snapshot();
        $posts = array_column($after['posts'], 'wp_post_id', '_id');
        $this->assertSame((string) $postId, $posts['6a0000000000000000000a11']);
        $profiles = array_column($after['profiles'], null, '_id');
        $this->assertSame((string) $byAuthor, $profiles['6a0000000000000000000b11']['wp_user_id']);
        $this->assertSame((string) $userId, $profiles['6a0000000000000000000b12']['wp_user_id']);
        $this->assertSame('cloud-author-email', $profiles['6a0000000000000000000b12']['author'], 'author is kept.');
        $created = get_user_by('email', 'new@example.test');
        $this->assertInstanceOf(\WP_User::class, $created);
        $this->assertSame((string) $created->ID, $profiles['6a0000000000000000000b13']['wp_user_id']);
        $this->assertSame(['subscriber'], $created->roles);
        $this->assertNull($profiles['6a0000000000000000000b14']['wp_user_id']);
        $this->assertSame($users + 1, count_users()['total_users']);

        // Again: nothing new.
        $this->imported($this->cloudPackage($files), ['users' => 'create']);
        $this->assertSame($users + 1, count_users()['total_users']);
        $this->assertSame($after, self::snapshot());
    }

    public function test_an_e_mail_never_links_a_profile_to_an_administrator_or_a_moderator(): void
    {
        self::factory()->user->create(['role' => 'administrator', 'user_email' => 'admin@example.test']);
        self::factory()->user->create(['role' => 'editor', 'user_email' => 'editor@example.test']);
        $author = (int) self::factory()->user->create(['role' => 'author', 'user_email' => 'author@example.test']);
        self::emptyCommunity();
        $files = [
            'posts' => [],
            'profiles' => [
                self::profile('6a0000000000000000000c11', 'cloud-admin', 'admin', 'Admin@example.test'),
                self::profile('6a0000000000000000000c12', 'cloud-editor', 'editor', 'editor@example.test'),
                self::profile('6a0000000000000000000c13', 'cloud-author', 'author', 'author@example.test'),
            ],
        ];
        $users = count_users()['total_users'];

        $report = $this->imported($this->cloudPackage($files), ['users' => 'create'])['report'];

        $this->assertSame(['email_taken' => 2, 'email' => 1], $report['profiles']['outcomes']);
        $profiles = array_column(self::snapshot()['profiles'], 'wp_user_id', '_id');
        $this->assertNull($profiles['6a0000000000000000000c11'], 'manage_options');
        $this->assertNull($profiles['6a0000000000000000000c12'], 'moderate_comments');
        $this->assertSame((string) $author, $profiles['6a0000000000000000000c13']);
        $this->assertSame($users, count_users()['total_users'], 'No account is created in their place.');
    }

    public function test_a_post_the_site_mapped_in_cloud_mode_takes_the_package_id(): void
    {
        $postId = (int) self::factory()->post->create(['post_status' => 'publish']);
        $entity = substr(hash('sha256', 'post-' . $postId), 0, 24);
        global $wpdb;
        self::emptyCommunity();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test's fixture row.
        $wpdb->insert($wpdb->prefix . 'quelora_posts', [
            '_id' => '6a0000000000000000000aaa',
            'entity' => $entity,
            'config' => '{}',
            'deletion_status' => 'active',
            'created_at' => '2026-01-01 00:00:00.000',
            'updated_at' => '2026-01-01 00:00:00.000',
            'wp_post_id' => $postId,
        ]);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test's fixture row.
        $wpdb->insert($wpdb->prefix . 'quelora_profile_bookmarks', [
            '_id' => '6a0000000000000000001aaa',
            'profile_id' => '6a0000000000000000000b11',
            'post_id' => '6a0000000000000000000aaa',
            'created_at' => '2099-01-01 00:00:00.000',
        ], '%s'); // WordPress formats a `post_id` column as %d by default.

        $done = $this->imported($this->cloudPackage(['posts' => [self::post('6a0000000000000000000a21', $entity)]]));
        $this->assertSame([], $done['report']['skipped'] ?? []);
        $posts = self::snapshot()['posts'];
        $this->assertCount(1, $posts);
        $this->assertSame('6a0000000000000000000a21', $posts[0]['_id']);
        $this->assertSame((string) $postId, $posts[0]['wp_post_id'], 'The link to WordPress stays.');
        $this->assertSame('6a0000000000000000000a21', self::snapshot()['profile_bookmarks'][0]['post_id']);
    }

    public function test_relations_are_replaced_up_to_the_package_and_bad_documents_are_reported(): void
    {
        global $wpdb;
        self::emptyCommunity();
        $table = $wpdb->prefix . 'quelora_profile_likes';
        foreach (
            [
                ['6a0000000000000000002001', '6a0000000000000000000c31', '2020-01-01 00:00:00.000'],
                ['6a0000000000000000002002', '6a0000000000000000000c33', '2099-01-01 00:00:00.000'],
            ] as [$id, $comment, $when]
        ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test's fixture rows.
            $wpdb->insert($table, [
                '_id' => $id,
                'profile_id' => '6a0000000000000000000b31',
                'fk_id' => $comment,
                'fk_type' => 'comment',
                'created_at' => $when,
            ]);
        }
        $profile = self::profile('6a0000000000000000000b31', str_repeat('3', 64), 'synthmember', null);
        $like = static fn (string $id, string $comment): string => (string) wp_json_encode([
            '_id' => ['$oid' => $id],
            'profile_id' => ['$oid' => '6a0000000000000000000b32'],
            'fk_id' => ['$oid' => $comment],
            'fk_type' => 'comment',
            'created_at' => ['$date' => ['$numberLong' => '1767323045678']],
        ]);

        $done = $this->imported($this->cloudPackage([
            'profiles' => [$profile],
            'profilelikes' => [
                $like('6a0000000000000000002003', '6a0000000000000000000c32'),
                '{"_id": {"$oid": "6a0000000000000000002004"}, "fk_type": "comment"}',
                'not json',
            ],
            'pushsubscriptions' => ['{"_id": {"$oid": "6a0000000000000000002005"}}'],
        ]));

        $likes = array_column(self::snapshot()['profile_likes'], '_id');
        $this->assertSame(
            ['6a0000000000000000002002', '6a0000000000000000002003'],
            $likes,
            'The like removed before the package is gone; the one after it stays.'
        );
        $report = $done['report'];
        $this->assertSame(['read' => 3, 'imported' => 1, 'skipped' => 2], $report['collections']['profilelikes']);
        $this->assertSame([2, 3], array_column($report['skipped'], 'line'));
        $this->assertSame('6a0000000000000000002004', $report['skipped'][0]['id']);
        $this->assertSame(['pushsubscriptions'], $done['notImported']);
    }

    public function test_the_relations_of_profiles_the_package_lacks_stay(): void
    {
        global $wpdb;
        self::emptyCommunity();
        $old = '2020-01-01 00:00:00.000';
        $inPackage = '6a0000000000000000000b41';
        $skipped = '6a0000000000000000000b42';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- a test's fixture rows.
        foreach (
            [
                ['6a0000000000000000003001', $inPackage, '6a0000000000000000000c41'],
                ['6a0000000000000000003002', $skipped, '6a0000000000000000000c42'],
                ['6a0000000000000000003003', $skipped, '6a0000000000000000000c43'],
            ] as [$id, $profileId, $comment]
        ) {
            $wpdb->insert($wpdb->prefix . 'quelora_profile_likes', [
                '_id' => $id,
                'profile_id' => $profileId,
                'fk_id' => $comment,
                'fk_type' => 'comment',
                'created_at' => $old,
            ]);
        }
        foreach (
            [
                ['6a0000000000000000003011', $skipped, '6a0000000000000000000b43'],
                ['6a0000000000000000003012', '6a0000000000000000000b44', $skipped],
                ['6a0000000000000000003013', '6a0000000000000000000b44', $inPackage],
            ] as [$id, $from, $to]
        ) {
            $wpdb->insert($wpdb->prefix . 'quelora_profile_follow_requests', [
                '_id' => $id,
                'profile_id' => $from,
                'target_id' => $to,
                'status' => 'pending',
                'created_at' => $old,
            ]);
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery

        // The cloud skipped the profile b42 (its `_id` is another tenant's), so its likes and follow requests never
        // reached it and are not in its package: the import back must not take them for relations removed there.
        $this->imported($this->cloudPackage([
            'profiles' => [self::profile($inPackage, str_repeat('4', 64), 'synthkept', null)],
            'profilelikes' => [],
            'profilefollowrequests' => [],
        ]));

        $snapshot = self::snapshot();
        $this->assertSame(
            ['6a0000000000000000003002', '6a0000000000000000003003'],
            array_column($snapshot['profile_likes'], '_id'),
            'The likes of the profile the package lacks stay; the stale one of its profile goes.'
        );
        $this->assertSame(
            ['6a0000000000000000003011', '6a0000000000000000003012'],
            array_column($snapshot['profile_follow_requests'], '_id'),
            'A follow request goes when either side is a profile of the package.'
        );
    }

    /**
     * A post document of the cloud.
     */
    private static function post(string $id, string $entity): string
    {
        return (string) wp_json_encode([
            '_id' => ['$oid' => $id],
            'entity' => ['$oid' => $entity],
            'title' => 'Synthetic cloud post',
            'config' => (object) [],
            'deletion' => ['status' => 'active'],
            'created_at' => ['$date' => ['$numberLong' => '1767323045678']],
            'updated_at' => ['$date' => ['$numberLong' => '1767323045678']],
        ]);
    }

    /**
     * A profile document of the cloud.
     */
    private static function profile(string $id, string $author, string $name, ?string $email): string
    {
        return (string) wp_json_encode(array_filter([
            '_id' => ['$oid' => $id],
            'author' => $author,
            'name' => $name,
            'email' => $email,
            'created_at' => ['$date' => ['$numberLong' => '1767323045678']],
            'updated_at' => ['$date' => ['$numberLong' => '1767323045678']],
        ], static fn ($value): bool => null !== $value));
    }

    /**
     * The snapshot without the site's own and recomputed columns.
     *
     * @param array<string, list<array<string, string|null>>> $snapshot
     * @return array<string, list<array<string, string|null>>>
     */
    private static function shared(array $snapshot): array
    {
        foreach (self::LOCAL as $table => $columns) {
            $snapshot[$table] = array_map(
                static fn (array $row): array => array_diff_key($row, array_flip($columns)),
                $snapshot[$table]
            );
        }

        return $snapshot;
    }
}
