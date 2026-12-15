<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Blocks;

use DOMDocument;
use DOMXPath;
use Quelora\Comments\Admin\App\BuildAsset;
use Quelora\Comments\Blocks\BlockOptions;
use Quelora\Comments\Blocks\SiteBlocks;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Cache\WordPressObjectCache;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Stats\BlockListsQuery;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Frontend\FrontendTestCase;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryPersistentCache;
use WP_Block_Type_Registry;

/**
 * The WordPress blocks (task 11.2, specs/blocks.md): what each one lists, whom it leaves out, how it escapes, the
 * periods and avatars, the cache's lifetime, the statements a render costs, cloud mode and the registration.
 */
final class SiteBlocksTest extends FrontendTestCase
{
    /** A member name a page would read as markup if it were printed as it is stored. */
    private const HOSTILE_NAME = '<i>N</i>&"\'';

    public function tear_down(): void
    {
        update_option('show_avatars', '1');
        parent::tear_down();
    }

    public function test_the_registered_blocks_use_api_version_3_and_render_on_the_server(): void
    {
        $registry = WP_Block_Type_Registry::get_instance();
        foreach (BlockOptions::BLOCKS as $block) {
            $this->assertTrue($registry->is_registered('quelora-comments/' . $block), 'Registered on init.');
            $registry->unregister('quelora-comments/' . $block);
        }
        // Registered again here, with scripts and styles of the test's own (earlier tests may reset WordPress's).
        $GLOBALS['wp_scripts'] = null;
        $GLOBALS['wp_styles'] = null;
        $this->siteBlocks()->registerBlocks();
        foreach (BlockOptions::BLOCKS as $block) {
            $type = $registry->get_registered('quelora-comments/' . $block);
            $this->assertNotNull($type, $block);
            $this->assertSame(3, $type->api_version, $block);
            $this->assertTrue($type->is_dynamic(), $block);
            $this->assertSame([SiteBlocks::SCRIPT_HANDLE], $type->editor_script_handles, $block);
            $this->assertSame([SiteBlocks::STYLE_HANDLE], $type->style_handles, $block);
        }
        $this->assertTrue(wp_script_is(SiteBlocks::SCRIPT_HANDLE, 'registered'));
        $this->assertTrue(wp_style_is(SiteBlocks::STYLE_HANDLE, 'registered'));

        $html = do_blocks(
            '<!-- wp:quelora-comments/top-commenters {"count":2,"className":"is-style-site"} /-->'
        );

        $element = $this->parse($html)->query('//body/div')->item(0);
        $this->assertNotNull($element);
        $classes = explode(' ', (string) $element->getAttribute('class'));
        foreach (['wp-block-quelora-comments-top-commenters', 'is-style-site', SiteBlocks::CSS_CLASS] as $class) {
            $this->assertContains($class, $classes, 'The classes of the block\'s supports and its own.');
        }
    }

    public function test_recent_comments_lists_visible_comments_of_public_posts_with_the_widgets_links(): void
    {
        $public = $this->publishedPost(['post_title' => 'Public post']);
        $draft = $this->publishedPost(['post_title' => 'Draft post']);
        $locked = $this->publishedPost(['post_title' => 'Locked post', 'post_password' => 'secret']);
        $trashed = $this->publishedPost(['post_title' => 'Trashed post']);
        $closed = $this->publishedPost(['post_title' => 'Closed post']);
        $member = $this->makeProfile('MemberOne', self::factory()->user->create());
        $kept = $this->storeComment($this->record($public), $member, 'A kept comment');
        $hidden = $this->storeComment($this->record($public), $member, 'A hidden comment');
        $reply = $this->storeComment($this->record($public), $member, 'A reply', $kept);
        foreach ([$draft, $locked, $trashed, $closed] as $postId) {
            $this->storeComment($this->record($postId), $member, 'On ' . get_the_title($postId));
        }
        $this->comments()->hide($hidden->id);
        wp_update_post(['ID' => $draft, 'post_status' => 'draft']);
        $this->posts()->moveToTrash($this->record($trashed)->id, null);
        $this->db()->update(
            $this->tables->name('quelora_posts'),
            ['config' => '{"visibility":"private"}'],
            ['_id' => $this->record($closed)->id]
        );

        $xpath = $this->parse($this->siteBlocks()->render(BlockOptions::RECENT_COMMENTS, ['count' => 20]));

        $this->assertSame(['A reply', 'A kept comment'], $this->texts($xpath, 'excerpt'), 'Newest first.');
        $permalink = (string) get_permalink($public);
        $entity = EntityId::fromPostId($public);
        $this->assertSame(
            [
                $permalink . '#QUELORA-Q-' . $entity . '-' . $kept->id . '-' . $reply->id,
                $permalink . '#QUELORA-Q-' . $entity . '-' . $kept->id,
            ],
            $this->hrefs($xpath, 'link')
        );
        $this->assertSame(['Public post', 'Public post'], $this->texts($xpath, 'link'));
        $this->assertSame(['MemberOne', 'MemberOne'], $this->texts($xpath, 'author'));
        $this->assertSame(2, $xpath->query('//time[@datetime]')->length);

        $most = $this->parse($this->siteBlocks()->render(BlockOptions::MOST_COMMENTED, ['count' => 20]));
        $this->assertSame(['Public post'], $this->texts($most, 'link'));
        $this->assertSame(['2 comments'], $this->texts($most, 'count'), 'Quelora\'s count: the hidden one is out.');
        $this->assertSame([$permalink . '#QUELORA-E-' . $entity], $this->hrefs($most, 'count'));
    }

    public function test_members_who_may_not_be_listed_are_left_out(): void
    {
        $postId = $this->publishedPost(['post_title' => 'Public post']);
        $post = $this->record($postId);
        $everyone = $this->makeProfile('Everyone', self::factory()->user->create());
        $followers = $this->makeProfile('Followers', self::factory()->user->create());
        $private = $this->makeProfile('Private', self::factory()->user->create());
        $banned = $this->makeProfile('Banned', self::factory()->user->create());
        $erased = $this->makeProfile('Erased', self::factory()->user->create());
        $unlinked = $this->makeProfile('Unlinked');
        foreach ([$everyone, $followers, $private, $banned, $erased, $unlinked, $unlinked] as $author) {
            $this->storeComment($post, $author, 'By ' . $author->name);
        }
        $this->storeComment($post, $everyone, 'Again by Everyone');
        $this->setActivity($followers, 'followers');
        $this->setActivity($private, 'onlyme');
        $this->profiles()->setBanned($banned->id, true);
        $this->profiles()->markDeleted($erased->id, 'Anonymous1');

        $recent = $this->parse($this->siteBlocks()->render(BlockOptions::RECENT_COMMENTS, ['count' => 20]));
        $this->assertSame(
            ['Everyone', 'Unlinked', 'Unlinked', 'Followers', 'Everyone'],
            $this->texts($recent, 'author'),
            'Never a banned or erased member, nor one who shows their activity to nobody.'
        );

        foreach (['all', 'week'] as $period) {
            $top = $this->parse(
                $this->siteBlocks()->render(BlockOptions::TOP_COMMENTERS, ['count' => 20, 'period' => $period])
            );
            $this->assertSame(['Everyone', 'Followers'], $this->texts($top, 'author'), $period . ': members only.');
            $this->assertSame(['2 comments', '1 comment'], $this->texts($top, 'count'), $period);
        }
    }

    public function test_everything_is_escaped(): void
    {
        $postId = $this->publishedPost(['post_title' => 'Plain']);
        $this->db()->update(
            $this->db()->posts,
            ['post_title' => '<script>window.__qlTitle=1</script><b>Bold</b> title'],
            ['ID' => $postId]
        );
        clean_post_cache($postId);
        $author = $this->makeProfile('Plain', self::factory()->user->create());
        // Stored around the profile routes, which allow letters and digits only (the column holds 15 ASCII bytes).
        $this->assertSame(1, $this->db()->update(
            $this->tables->name('quelora_profiles'),
            ['name' => self::HOSTILE_NAME, 'picture' => 'https://example.test/a.png" onerror="alert(1)'],
            ['_id' => $author->id]
        ));
        $this->storeComment(
            $this->record($postId),
            $author,
            "<script>window.__qlText=1</script> & <b>bold</b> a < b \"quoted\"\nSecond line"
        );

        $html = '';
        foreach (BlockOptions::BLOCKS as $block) {
            $html .= $this->siteBlocks()->render($block, ['count' => 5]);
        }

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringNotContainsString(self::HOSTILE_NAME, $html);
        $this->assertStringNotContainsString('" onerror="', $html);
        $xpath = $this->parse($html);
        $this->assertSame(0, $xpath->query('//script|//b|//i|//*[@onerror]')->length, 'Text, not elements.');
        $this->assertSame([self::HOSTILE_NAME, self::HOSTILE_NAME], $this->texts($xpath, 'author'));
        $this->assertSame(['& bold a < b "quoted" Second line'], $this->texts($xpath, 'excerpt'));
        $this->assertSame(['Bold title', 'Bold title'], $this->texts($xpath, 'link'));
        foreach ($xpath->query('//img') as $image) {
            $this->assertStringStartsWith('https://example.test/a.png', $image->getAttribute('src'));
            $this->assertStringNotContainsString('"', $image->getAttribute('src'));
        }
    }

    public function test_avatars_follow_the_block_the_site_and_the_pictures_address(): void
    {
        $postId = $this->publishedPost();
        $pictured = $this->makeProfile('Pictured', self::factory()->user->create());
        $inline = $this->makeProfile('Inline', self::factory()->user->create());
        $table = $this->tables->name('quelora_profiles');
        $this->db()->update($table, ['picture' => 'https://example.test/pictured.png'], ['_id' => $pictured->id]);
        $this->db()->update($table, ['picture' => 'data:image/png;base64,AAAA'], ['_id' => $inline->id]);
        $this->storeComment($this->record($postId), $pictured, 'With a picture');
        $this->storeComment($this->record($postId), $inline, 'With an inline picture');

        foreach ([BlockOptions::RECENT_COMMENTS, BlockOptions::TOP_COMMENTERS] as $block) {
            $xpath = $this->parse($this->siteBlocks()->render($block, []));
            $sources = [];
            foreach ($xpath->query('//img[@class="quelora-block__avatar"]') as $image) {
                $sources[] = $image->getAttribute('src');
                $this->assertSame('', $image->getAttribute('alt'), 'The name follows the picture.');
            }
            $this->assertSame(['https://example.test/pictured.png'], $sources, $block . ': never a data: picture.');
            $this->assertSame(
                0,
                $this->parse($this->siteBlocks()->render($block, ['showAvatars' => false]))->query('//img')->length
            );
        }
        $this->assertSame(0, $this->parse($this->siteBlocks()->render(BlockOptions::MOST_COMMENTED, []))
            ->query('//img')->length);

        update_option('show_avatars', '');
        $this->assertSame(0, $this->parse($this->siteBlocks()->render(BlockOptions::RECENT_COMMENTS, []))
            ->query('//img')->length, 'Settings → Discussion → Show avatars off.');
    }

    public function test_periods_count_the_comments_made_in_them(): void
    {
        $old = $this->publishedPost(['post_title' => 'Older post']);
        $new = $this->publishedPost(['post_title' => 'Newer post']);
        $veteran = $this->makeProfile('Veteran', self::factory()->user->create());
        $newcomer = $this->makeProfile('Newcomer', self::factory()->user->create());
        for ($i = 0; $i < 3; $i++) {
            $this->storeComment($this->record($old), $veteran, 'Old comment ' . $i);
        }
        $this->clock->advance(40 * 86_400_000);
        $this->storeComment($this->record($new), $newcomer, 'New comment');
        $this->storeComment($this->record($old), $newcomer, 'New comment on the older post');

        $expected = [
            'all' => [['Older post', 'Newer post'], ['Veteran', 'Newcomer']],
            'year' => [['Older post', 'Newer post'], ['Veteran', 'Newcomer']],
            'month' => [['Newer post', 'Older post'], ['Newcomer']],
            'week' => [['Newer post', 'Older post'], ['Newcomer']],
        ];
        foreach ($expected as $period => [$posts, $members]) {
            $attributes = ['period' => $period];
            $most = $this->siteBlocks()->render(BlockOptions::MOST_COMMENTED, $attributes);
            $this->assertSame($posts, $this->texts($this->parse($most), 'link'), $period);
            $top = $this->siteBlocks()->render(BlockOptions::TOP_COMMENTERS, $attributes);
            $this->assertSame($members, $this->texts($this->parse($top), 'author'), $period);
        }
        $this->assertSame(
            ['4 comments', '1 comment'],
            $this->texts($this->parse($this->siteBlocks()->render(BlockOptions::MOST_COMMENTED, [])), 'count')
        );
        $this->assertSame(
            ['1 comment', '1 comment'],
            $this->texts(
                $this->parse($this->siteBlocks()->render(BlockOptions::MOST_COMMENTED, ['period' => 'week'])),
                'count'
            ),
            'Ties: the newest post first.'
        );
    }

    public function test_the_count_and_the_excerpt_length_hold(): void
    {
        $postId = $this->publishedPost();
        $member = $this->makeProfile('Member', self::factory()->user->create());
        for ($i = 0; $i < 4; $i++) {
            $this->storeComment($this->record($postId), $member, 'one two three four five ' . $i);
        }

        $xpath = $this->parse(
            $this->siteBlocks()->render(BlockOptions::RECENT_COMMENTS, ['count' => 2, 'excerptLength' => 3])
        );
        $this->assertSame(["one two three\u{2026}", "one two three\u{2026}"], $this->texts($xpath, 'excerpt'));

        $none = $this->parse($this->siteBlocks()->render(BlockOptions::RECENT_COMMENTS, ['excerptLength' => 0]));
        $this->assertSame([], $this->texts($none, 'excerpt'));
        $this->assertSame(4, $none->query('//li')->length);
    }

    public function test_an_empty_list_says_so(): void
    {
        $this->assertStringContainsString(
            '<p class="quelora-block__empty">No commenters to show.</p>',
            $this->siteBlocks()->render(BlockOptions::TOP_COMMENTERS, ['period' => 'week'])
        );
    }

    public function test_each_block_costs_one_statement_and_none_once_cached(): void
    {
        $postId = $this->publishedPost();
        $member = $this->makeProfile('Member', self::factory()->user->create());
        $this->storeComment($this->record($postId), $member, 'A comment');
        $backend = new InMemoryPersistentCache($this->clock);

        // Each render with a cache service of its own, as each page view has.
        foreach (BlockOptions::BLOCKS as $block) {
            foreach ([1, 0] as $expected) {
                $this->assertSame(
                    $expected,
                    $this->statements(fn () => $this->siteBlocks(new CacheService($backend))->render($block, [])),
                    $block
                );
            }
        }
        $month = ['period' => 'month'];
        $this->assertSame(
            1,
            $this->statements(fn () => $this->siteBlocks()->render(BlockOptions::TOP_COMMENTERS, $month)),
            'Without a persistent cache: the statement on every render.'
        );
    }

    public function test_a_cached_list_lives_five_minutes_when_no_write_announces_a_change(): void
    {
        $postId = $this->publishedPost();
        $member = $this->makeProfile('Member', self::factory()->user->create());
        $this->storeComment($this->record($postId), $member, 'First comment');
        $backend = new InMemoryPersistentCache($this->clock);
        // Each page view has a cache service of its own over the persistent cache.
        $cache = static fn (): CacheService => new CacheService($backend);
        $this->siteBlocks($cache())->render(BlockOptions::RECENT_COMMENTS, []);

        // Written around the services, which bump the blocks' version.
        $this->storeComment($this->record($postId), $member, 'Second comment');
        $this->clock->advance((SiteBlocks::TTL - 10) * 1000);
        $this->assertStringNotContainsString(
            'Second comment',
            $this->siteBlocks($cache())->render(BlockOptions::RECENT_COMMENTS, [])
        );

        $this->clock->advance(20_000);
        $this->assertStringContainsString(
            'Second comment',
            $this->siteBlocks($cache())->render(BlockOptions::RECENT_COMMENTS, [])
        );

        $this->storeComment($this->record($postId), $member, 'Third comment');
        $cache()->bump(CacheService::blocks());
        $this->assertStringContainsString(
            'Third comment',
            $this->siteBlocks($cache())->render(BlockOptions::RECENT_COMMENTS, []),
            'What the writes do.'
        );
    }

    public function test_in_cloud_mode_visitors_get_nothing_and_editors_a_notice(): void
    {
        $postId = $this->publishedPost();
        $member = $this->makeProfile('Member', self::factory()->user->create());
        $this->storeComment($this->record($postId), $member, 'A frozen comment');

        foreach (BlockOptions::BLOCKS as $block) {
            $this->assertSame(
                0,
                $this->statements(function () use ($block): void {
                    $this->assertSame('', $this->siteBlocks(null, true)->render($block, []));
                }),
                'The frozen tables are never read.'
            );
            $notice = $this->siteBlocks(null, true, true)->render($block, []);
            $this->assertStringContainsString('quelora-block__notice', $notice);
            $this->assertStringContainsString('Quelora Cloud', $notice);
            $this->assertStringNotContainsString('A frozen comment', $notice);
        }
    }

    /**
     * The blocks as Plugin builds them, on the test's clock.
     *
     * @param CacheService|null $cache  The versioned cache; a new one over WordPress's object cache by default.
     * @param bool              $cloud  Whether the site is in cloud mode.
     * @param bool              $editor Whether the render is the editor's preview.
     */
    private function siteBlocks(?CacheService $cache = null, bool $cloud = false, bool $editor = false): SiteBlocks
    {
        $options = new WordPressOptionStore();

        return new SiteBlocks(
            new BlockListsQuery($this->db(), $this->tables),
            EnabledPostTypes::ofSite($options),
            new SitePostConfigStore($options),
            $cache ?? new CacheService(new WordPressObjectCache()),
            $this->clock,
            new BuildAsset(QUELORA_COMMENTS_DIR, 'https://example.test/plugin/'),
            QUELORA_COMMENTS_DIR,
            'https://example.test/plugin/',
            self::VERSION,
            static fn (): bool => $cloud,
            static fn (): bool => $editor
        );
    }

    /**
     * The Quelora post the plugin provisioned for a WordPress post.
     */
    private function record(int $postId): PostRecord
    {
        $record = $this->posts()->findByEntity(EntityId::fromPostId($postId));
        $this->assertNotNull($record);

        return $record;
    }

    /**
     * Stores a comment with the given text, newer than the ones before it.
     */
    private function storeComment(
        PostRecord $post,
        ProfileRecord $author,
        string $text,
        ?CommentRecord $parent = null
    ): CommentRecord {
        $comment = $this->newComment($post, $author, $parent);
        $comment->text = $text;
        $this->comments()->insert($comment);
        $this->clock->advance(1000);

        return $comment;
    }

    /**
     * Sets who a member shows their activity to.
     */
    private function setActivity(ProfileRecord $profile, string $value): void
    {
        $this->db()->update(
            $this->tables->name('quelora_profiles'),
            ['settings_privacy_showActivity' => $value],
            ['_id' => $profile->id]
        );
    }

    /**
     * Statements on the plugin's tables while a callback runs.
     */
    private function statements(callable $run): int
    {
        $count = 0;
        $prefix = $this->db()->prefix . 'quelora_';
        $spy = static function (string $query) use (&$count, $prefix): string {
            if (str_contains($query, $prefix)) {
                $count++;
            }

            return $query;
        };
        add_filter('query', $spy);
        try {
            $run();
        } finally {
            remove_filter('query', $spy);
        }

        return $count;
    }

    /**
     * Parses markup as a browser would.
     */
    private function parse(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    /**
     * Text of each element of a part of the blocks (`author`, `link`, `excerpt`, `count`).
     *
     * @return list<string>
     */
    private function texts(DOMXPath $xpath, string $part): array
    {
        $texts = [];
        foreach ($xpath->query('//*[@class="' . SiteBlocks::CSS_CLASS . '__' . $part . '"]') as $node) {
            $texts[] = $node->textContent;
        }

        return $texts;
    }

    /**
     * Address of each link of a part of the blocks.
     *
     * @return list<string>
     */
    private function hrefs(DOMXPath $xpath, string $part): array
    {
        $hrefs = [];
        foreach ($xpath->query('//a[@class="' . SiteBlocks::CSS_CLASS . '__' . $part . '"]') as $node) {
            $hrefs[] = $node->getAttribute('href');
        }

        return $hrefs;
    }
}
