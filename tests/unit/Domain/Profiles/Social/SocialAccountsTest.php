<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Profiles\Social;

use LogicException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Profiles\Social\SocialAccounts;
use Quelora\Comments\Domain\Profiles\Social\SocialEligibility;
use Quelora\Comments\Domain\Profiles\Social\SocialNetworks;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Settings\Site\ProfilesSettings;

/**
 * Covers a member's stored social accounts, who may show them and the `profiles` module's reads (decision D145, plan
 * specs/social-accounts.md §3, §4, §5).
 */
final class SocialAccountsTest extends TestCase
{
    public function testReadsBackOnlyWhatTheRulesAccept(): void
    {
        $accounts = SocialAccounts::fromStored([
            'accounts' => [
                'whatsapp' => '541155551234',
                'instagram' => 'ana.lopez',
                'x' => 'https://evil.example',
                'website' => 'javascript:alert(1)',
                'facebook' => 'ana',
                'tiktok' => 5,
            ],
            'whatsappAudience' => 'everyone',
        ]);

        self::assertSame(['instagram' => 'ana.lopez', 'whatsapp' => '541155551234'], $accounts->accounts);
        self::assertSame('everyone', $accounts->whatsappAudience);
    }

    public function testAnythingElseReadsAsNoAccounts(): void
    {
        foreach ([false, '', 'a:1:{}', ['accounts' => 'x'], ['whatsappAudience' => 'public']] as $stored) {
            $accounts = SocialAccounts::fromStored($stored);
            self::assertTrue($accounts->isEmpty());
            self::assertSame(SocialAccounts::DEFAULT_AUDIENCE, $accounts->whatsappAudience);
        }
        self::assertSame('followers', SocialAccounts::DEFAULT_AUDIENCE);
    }

    public function testChangesSetAndRemoveInTheNetworksOrder(): void
    {
        $accounts = (new SocialAccounts(['x' => 'ana', 'tiktok' => 'ana']))
            ->with(['website' => 'https://ana.example', 'tiktok' => '', 'instagram' => 'ana'], null);

        self::assertSame(
            ['instagram' => 'ana', 'x' => 'ana', 'website' => 'https://ana.example'],
            $accounts->accounts
        );
        self::assertSame('followers', $accounts->whatsappAudience);
        self::assertSame('onlyme', $accounts->with([], 'onlyme')->whatsappAudience);
        self::assertSame(
            ['accounts' => $accounts->accounts, 'whatsappAudience' => 'followers', 'updatedAt' => 'now'],
            $accounts->toStored('now')
        );
    }

    public function testRefusesAnOverlongValueBeforeAnyRule(): void
    {
        self::assertSame(SocialNetworks::TOO_LONG, SocialAccounts::refusal('website', str_repeat('a', 201)));
        self::assertSame(SocialNetworks::INVALID, SocialAccounts::refusal('website', 'http://ana.example'));
        self::assertNull(SocialAccounts::refusal('whatsapp', ''));
        self::assertNull(SocialAccounts::refusal('linkedin', 'ana-lopez'));
    }

    public function testTheAdministratorsRuleDecidesWhoMayShowThem(): void
    {
        $owner = $this->profile(3);

        self::assertTrue(SocialEligibility::qualifies('everyone', 1, 5, $owner, null));
        self::assertTrue(SocialEligibility::qualifies('comments', 1, 3, $owner, null));
        self::assertFalse(SocialEligibility::qualifies('comments', 1, 4, $owner, null));
        self::assertTrue(SocialEligibility::qualifies('level', 2, 5, $owner, 2));
        self::assertFalse(SocialEligibility::qualifies('level', 2, 5, $owner, 1));
        // No level, as while gamification is off: nobody qualifies.
        self::assertFalse(SocialEligibility::qualifies('level', 0, 0, $owner, null));
    }

    public function testWhatsAppsOwnAudience(): void
    {
        self::assertTrue(SocialEligibility::audienceAllows('everyone', false));
        self::assertTrue(SocialEligibility::audienceAllows('followers', true));
        self::assertFalse(SocialEligibility::audienceAllows('followers', false));
        self::assertFalse(SocialEligibility::audienceAllows('onlyme', true));
    }

    public function testTheModuleIsOffUntilTurnedOnWithANetwork(): void
    {
        self::assertFalse($this->settings([])->socialLinksOn());
        self::assertFalse($this->settings(['enabled' => true])->socialLinksOn());
        self::assertFalse($this->settings(['networks' => ['x' => true]])->socialLinksOn());

        $on = $this->settings(['enabled' => true, 'networks' => ['whatsapp' => true, 'x' => true, 'tiktok' => false]]);
        self::assertTrue($on->socialLinksOn());
        self::assertSame(['x', 'whatsapp'], $on->networks());
        self::assertSame('everyone', $on->eligibility());
        self::assertSame(1, $on->minLevel());
        self::assertSame(5, $on->minComments());

        $odd = $this->settings(['eligibility' => 'followers', 'minLevel' => -3, 'minComments' => 'many']);
        self::assertSame('everyone', $odd->eligibility());
        self::assertSame(1, $odd->minLevel());
        self::assertSame(5, $odd->minComments());
    }

    /**
     * @param array<string, mixed> $socialLinks
     */
    private function settings(array $socialLinks): ProfilesSettings
    {
        return new ProfilesSettings(
            ['socialLinks' => $socialLinks],
            static fn (string ...$path): Secret => throw new LogicException('No secret here.')
        );
    }

    private function profile(int $comments): ProfileRecord
    {
        $now = '2026-01-01 00:00:00.000';

        return new ProfileRecord(
            str_repeat('a', 24),
            str_repeat('a', 64),
            'membera',
            $now,
            $now,
            $now,
            $now,
            $now,
            commentsCount: $comments
        );
    }
}
