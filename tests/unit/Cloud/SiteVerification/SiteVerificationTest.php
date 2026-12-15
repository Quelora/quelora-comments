<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\SiteVerification;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\SiteVerification\SiteVerification;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * The site verification tokens (decision D156): the token rule, which token is served, and when each stops, with an
 * injected clock.
 */
final class SiteVerificationTest extends TestCase
{
    private const NOW = 1800000000;

    private const PASTED = 'pastedTokenAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    private const RELAYED = 'relayed_Token-BBBBBBBBBBBBBBBBBBBBBBBBBBBB';

    private InMemoryOptionStore $options;

    private int $now = self::NOW;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
    }

    public function testTheTokenRuleIsTheContracts(): void
    {
        foreach ([str_repeat('a', 22), str_repeat('Z', 64), 'abc-DEF_123-abc-DEF_123', self::PASTED] as $token) {
            self::assertTrue(SiteVerification::isToken($token), $token);
        }
        $refused = [
            str_repeat('a', 21),
            str_repeat('a', 65),
            str_repeat('a', 22) . '=',
            'abc+def/ghi' . str_repeat('a', 20),
            ' ' . str_repeat('a', 22),
            str_repeat('a', 22) . "\n",
            '<script>' . str_repeat('a', 22),
            '',
            null,
            12345678901234567890123,
        ];
        foreach ($refused as $value) {
            self::assertFalse(SiteVerification::isToken($value), var_export($value, true));
        }
    }

    public function testNothingIsServedBeforeAToken(): void
    {
        $verification = $this->verification();

        self::assertNull($verification->active());
        self::assertSame('none', $verification->describe()['status']);
        self::assertFalse($this->options->has(OptionNames::SITE_VERIFICATION));
    }

    public function testAPastedTokenIsServedForThirtyDaysAndAutoloadedMeanwhile(): void
    {
        $verification = $this->verification();

        $verification->paste(self::PASTED);
        $autoloaded = $this->options->autoload[OptionNames::SITE_VERIFICATION] ?? null;
        $this->now = self::NOW + SiteVerification::PASTED_TTL - 1;
        $lastSecond = $verification->active();
        $this->now = self::NOW + SiteVerification::PASTED_TTL;
        $expired = $verification->active();

        $expiresAt = self::NOW + SiteVerification::PASTED_TTL;
        self::assertSame(
            ['token' => self::PASTED, 'source' => 'pasted', 'expiresAt' => $expiresAt],
            $lastSecond
        );
        self::assertNull($expired);
        self::assertTrue($autoloaded, 'The front page reads it from the autoloaded options.');
        self::assertFalse($this->options->has(OptionNames::SITE_VERIFICATION), 'Expired: the option is deleted.');
    }

    public function testAWriteKeepsOnlyTheLiveTokens(): void
    {
        $verification = $this->verification();
        $verification->relay(self::RELAYED, self::NOW + 60);
        $this->now = self::NOW + 60;

        $verification->paste(self::PASTED);

        self::assertSame(['pasted'], array_keys($this->options->values[OptionNames::SITE_VERIFICATION] ?? []));
        self::assertTrue($this->options->autoload[OptionNames::SITE_VERIFICATION] ?? null);
    }

    public function testRemovingThePastedTokenBesideAnExpiredRelayedOneDeletesTheOption(): void
    {
        $verification = $this->verification();
        $verification->paste(self::PASTED);
        $verification->relay(self::RELAYED, self::NOW + 60);
        $this->now = self::NOW + 60;

        $verification->removePasted();

        self::assertFalse($this->options->has(OptionNames::SITE_VERIFICATION));
    }

    public function testAReadKeepsATokenWrittenSinceTheOptionWasFoundExpired(): void
    {
        $this->options->values[OptionNames::SITE_VERIFICATION] = [
            'pasted' => ['token' => self::PASTED, 'savedAt' => self::NOW - SiteVerification::PASTED_TTL],
        ];
        // The option cache still holds the expired entry while another request has written a new token.
        $this->options->cached[OptionNames::SITE_VERIFICATION] = $this->options->values[OptionNames::SITE_VERIFICATION];
        $this->options->values[OptionNames::SITE_VERIFICATION] = [
            'pasted' => ['token' => self::PASTED, 'savedAt' => self::NOW],
        ];

        self::assertNull($this->verification()->active(), 'This read saw only the expired entry.');
        self::assertTrue($this->options->has(OptionNames::SITE_VERIFICATION), 'The new token stays.');
        self::assertSame(self::PASTED, $this->verification()->active()['token'] ?? null);
    }

    public function testPastingAgainStartsAgain(): void
    {
        $verification = $this->verification();
        $verification->paste(str_repeat('o', 30));
        $this->now = self::NOW + 1000;

        $verification->paste(self::PASTED);

        $expiresAt = self::NOW + 1000 + SiteVerification::PASTED_TTL;
        self::assertSame(
            ['token' => self::PASTED, 'source' => 'pasted', 'expiresAt' => $expiresAt],
            $verification->active()
        );
    }

    public function testRemovingThePastedTokenStopsIt(): void
    {
        $verification = $this->verification();
        $verification->paste(self::PASTED);

        $verification->removePasted();

        self::assertNull($verification->active());
        self::assertFalse($this->options->has(OptionNames::SITE_VERIFICATION), 'Nothing is left behind.');
    }

    public function testARelayedTokenWinsUntilItsExpiry(): void
    {
        $verification = $this->verification();
        $verification->paste(self::PASTED);

        $verification->relay(self::RELAYED, self::NOW + 3600);
        $relayed = $verification->active();
        $this->now = self::NOW + 3600;
        $after = $verification->active();

        self::assertSame(['token' => self::RELAYED, 'source' => 'relayed', 'expiresAt' => self::NOW + 3600], $relayed);
        self::assertSame(self::PASTED, $after['token'] ?? null, 'The pasted token is served again.');
    }

    public function testARelayedTokenIsServedThirtyDaysAtMost(): void
    {
        $verification = $this->verification();

        $verification->relay(self::RELAYED, self::NOW + 90 * 86400);

        self::assertSame(self::NOW + SiteVerification::RELAYED_MAX_TTL, $verification->active()['expiresAt'] ?? null);
    }

    public function testARelayedTokenAlreadyExpiredIsNotStored(): void
    {
        $verification = $this->verification();
        $verification->relay(self::RELAYED, self::NOW + 60);

        $verification->relay(self::RELAYED, self::NOW);

        self::assertNull($verification->active());
    }

    public function testForgettingTheRelayedTokenKeepsThePastedOne(): void
    {
        $verification = $this->verification();
        $verification->paste(self::PASTED);
        $verification->relay(self::RELAYED, self::NOW + 3600);

        $verification->forgetRelayed();

        self::assertSame(self::PASTED, $verification->active()['token'] ?? null);
    }

    public function testRemovingThePastedTokenKeepsTheRelayedOne(): void
    {
        $verification = $this->verification();
        $verification->paste(self::PASTED);
        $verification->relay(self::RELAYED, self::NOW + 3600);

        $verification->removePasted();

        self::assertSame(self::RELAYED, $verification->active()['token'] ?? null);
    }

    public function testTheDescriptionShowsBothTokens(): void
    {
        $verification = $this->verification();
        $verification->paste(self::PASTED);
        $verification->relay(self::RELAYED, self::NOW + 3600);

        self::assertSame(
            [
                'status' => 'relayed',
                'token' => self::RELAYED,
                'expiresAt' => self::NOW + 3600,
                'pasted' => [
                    'token' => self::PASTED,
                    'savedAt' => self::NOW,
                    'expiresAt' => self::NOW + SiteVerification::PASTED_TTL,
                ],
                'relayed' => ['token' => self::RELAYED, 'expiresAt' => self::NOW + 3600],
            ],
            $verification->describe()
        );
    }

    public function testAStoredValueThatIsNotATokenIsNeverServed(): void
    {
        $this->options->values[OptionNames::SITE_VERIFICATION] = [
            'pasted' => ['token' => '"><script>alert(1)</script>', 'savedAt' => self::NOW],
            'relayed' => ['token' => 'short', 'expiresAt' => self::NOW + 60],
        ];

        self::assertNull($this->verification()->active());
        self::assertFalse($this->options->has(OptionNames::SITE_VERIFICATION), 'Nothing live: the option is deleted.');
    }

    public function testOnlyATokenIsStored(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->verification()->paste('not a token');
    }

    private function verification(): SiteVerification
    {
        return new SiteVerification($this->options, fn (): int => $this->now);
    }
}
