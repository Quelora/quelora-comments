<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Frontend;

use Quelora\Comments\Admin\App\BuildAsset;
use Quelora\Comments\Blocks\BlockOptions;
use Quelora\Comments\Blocks\SiteBlocks;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Domain\Profiles\Social\SocialAccounts;
use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Cache\WordPressObjectCache;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\Repository\Stats\BlockListsQuery;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;

/**
 * Members' social accounts are never in what the server renders (decision D145 item 3, plan
 * specs/social-accounts.md §7): the page's latest comments, its configuration and the blocks.
 */
final class SocialLinksServerRenderedTest extends FrontendTestCase
{
    public function test_the_page_and_the_blocks_never_carry_the_accounts(): void
    {
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))->save([
            'profiles' => [
                'socialLinks' => [
                    'enabled' => true,
                    'networks' => ['instagram' => true, 'x' => true, 'website' => true, 'whatsapp' => true],
                ],
            ],
        ]);
        $userId = self::factory()->user->create(['user_url' => 'https://qlsocial-site.example/']);
        (new SocialAccountStore())->save($userId, new SocialAccounts([
            'instagram' => 'qlsocial.insta',
            'x' => 'qlsocialx',
            'website' => 'https://qlsocial-site.example/',
            'whatsapp' => '5491155550103',
        ], 'everyone'));
        $author = $this->makeProfile('Linked', $userId);
        $postId = $this->publishedPost(['post_title' => 'Linked post']);
        $post = $this->posts()->findByEntity(EntityId::fromPostId($postId));
        $this->assertNotNull($post);
        $comment = $this->newComment($post, $author);
        $comment->text = 'A comment by a member with links';
        $this->comments()->insert($comment);

        $html = $this->render($postId);
        $this->assertStringContainsString('A comment by a member with links', $html, 'The list is rendered.');
        foreach (BlockOptions::BLOCKS as $block) {
            $html .= $this->siteBlocks()->render($block, ['count' => 5]);
        }
        $this->assertStringContainsString('Linked', $html);

        $this->assertStringNotContainsString('qlsocial', $html);
        $this->assertStringNotContainsString('5491155550103', $html);
    }

    /**
     * The blocks as Plugin builds them.
     */
    private function siteBlocks(): SiteBlocks
    {
        $options = new WordPressOptionStore();

        return new SiteBlocks(
            new BlockListsQuery($this->db(), $this->tables),
            EnabledPostTypes::ofSite($options),
            new SitePostConfigStore($options),
            new CacheService(new WordPressObjectCache()),
            $this->clock,
            new BuildAsset(QUELORA_COMMENTS_DIR, 'https://example.test/plugin/'),
            QUELORA_COMMENTS_DIR,
            'https://example.test/plugin/',
            self::VERSION,
            static fn (): bool => false,
            static fn (): bool => false
        );
    }
}
