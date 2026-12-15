<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Profiles;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Profiles\ProfilePrivacy;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileSettings;

/**
 * Covers what `showActivity` lets others see (decision D31).
 */
final class ProfilePrivacyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool, bool, bool}>
     */
    public static function audiences(): iterable
    {
        yield 'everyone, anybody' => ['everyone', false, false, true];
        yield 'everyone, nobody signed in' => ['everyone', false, true, true];
        yield 'followers, a stranger' => ['followers', false, false, false];
        yield 'followers, a follower' => ['followers', true, false, true];
        yield 'onlyme, a follower' => ['onlyme', true, false, false];
    }

    /**
     * @dataProvider audiences
     */
    public function testOthersSeeActivityAsTheOwnerChose(
        string $audience,
        bool $follows,
        bool $anonymous,
        bool $shown
    ): void {
        $owner = $this->profile('a', $audience);
        $viewer = $anonymous ? null : $this->profile('b', 'everyone');

        $this->assertSame($shown, ProfilePrivacy::showsActivity($owner, $viewer, $follows));
        $this->assertFalse(ProfilePrivacy::showsBlocked($owner, $viewer));
    }

    public function testTheOwnerSeesEverything(): void
    {
        $owner = $this->profile('a', 'onlyme');

        $this->assertTrue(ProfilePrivacy::isOwner($owner, $owner));
        $this->assertTrue(ProfilePrivacy::showsActivity($owner, $owner));
        $this->assertTrue(ProfilePrivacy::showsBlocked($owner, $owner));
    }

    private function profile(string $id, string $audience): ProfileRecord
    {
        $now = '2026-01-01 00:00:00.000';

        return new ProfileRecord(
            str_repeat($id, 24),
            str_repeat($id, 64),
            'member' . $id,
            $now,
            $now,
            $now,
            $now,
            $now,
            settings: new ProfileSettings(privacyShowActivity: $audience)
        );
    }
}
