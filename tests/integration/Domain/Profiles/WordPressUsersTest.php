<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Profiles;

use Quelora\Comments\Domain\Profiles\WordPressUsers;
use WP_UnitTestCase;

/**
 * Covers the identity read from a WordPress account.
 */
final class WordPressUsersTest extends WP_UnitTestCase
{
    public function test_the_picture_is_the_account_avatar(): void
    {
        $userId = self::factory()->user->create();
        update_option('show_avatars', '1');

        $identity = (new WordPressUsers())->identity($userId);

        $this->assertNotNull($identity);
        $this->assertSame(get_avatar_url($userId), $identity->picture);
    }

    /**
     * A site that turned avatars off must not have the widget load them (found by the end-to-end suite, which
     * allows no request to another host).
     */
    public function test_no_picture_when_the_site_shows_no_avatars(): void
    {
        $userId = self::factory()->user->create();
        update_option('show_avatars', '0');

        $identity = (new WordPressUsers())->identity($userId);

        $this->assertNotNull($identity);
        $this->assertNull($identity->picture);
    }
}
