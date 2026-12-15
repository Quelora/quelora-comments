<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Http;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Connection\SiteKey;
use Quelora\Comments\Cloud\Http\CloudSigner;
use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Domain\Identity\HmacJwt;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;

/**
 * Request tokens (specs/cloud-mode.md §4.2): HS256, 60 seconds, the site's claims, `kid` for a site key.
 */
final class CloudSignerTest extends TestCase
{
    private const NOW = 1800000000;

    public function testASiteKeyTokenCarriesTheKeyIdAndTheClaims(): void
    {
        $key = new SiteKey(MockCloud::KEY_ID, Secret::of(MockCloud::KEY_SECRET));

        $token = $this->signer()->siteKey($key, MockCloud::CID);

        self::assertSame(
            ['alg' => 'HS256', 'typ' => 'JWT', 'kid' => MockCloud::KEY_ID],
            json_decode((string) Base64Url::decode(explode('.', $token)[0]), true)
        );
        self::assertSame(
            [
                'iss' => 'https://site.example.test',
                'aud' => 'quelora-dashboard-api',
                'cid' => MockCloud::CID,
                'iat' => self::NOW,
                'exp' => self::NOW + 60,
                'jti' => str_repeat('ab', 16),
            ],
            HmacJwt::decode($token, Secret::of(MockCloud::KEY_SECRET))
        );
        self::assertStringNotContainsString(MockCloud::KEY_SECRET, $token, 'The secret never travels.');
    }

    public function testAnIntegrationTokenIsSignedWithTheWidgetSecretWithoutKid(): void
    {
        $token = $this->signer()->integration(Secret::of(MockCloud::WIDGET_SECRET), MockCloud::CID);

        self::assertSame(
            ['alg' => 'HS256', 'typ' => 'JWT'],
            json_decode((string) Base64Url::decode(explode('.', $token)[0]), true)
        );
        self::assertSame(MockCloud::CID, HmacJwt::decode($token, Secret::of(MockCloud::WIDGET_SECRET))['cid']);
    }

    public function testEachTokenHasItsOwnJti(): void
    {
        $signer = new CloudSigner(static fn (): int => self::NOW, static fn (): string => 'https://site.example.test');
        $secret = Secret::of(MockCloud::WIDGET_SECRET);

        $first = HmacJwt::decode($signer->integration($secret, MockCloud::CID), $secret)['jti'];
        $second = HmacJwt::decode($signer->integration($secret, MockCloud::CID), $secret)['jti'];

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', (string) $first);
        self::assertNotSame($first, $second);
    }

    public function testTheTestWidgetTokenNamesNoUser(): void
    {
        $secret = Secret::of(MockCloud::WIDGET_SECRET);

        $claims = HmacJwt::decode($this->signer()->testWidgetToken($secret, MockCloud::CID), $secret);

        self::assertSame(hash('sha256', 'quelora-connection-test'), $claims['author']);
        self::assertSame(self::NOW + 60, $claims['exp']);
    }

    private function signer(): CloudSigner
    {
        return new CloudSigner(
            static fn (): int => self::NOW,
            static fn (): string => 'https://site.example.test',
            static fn (int $length): string => str_repeat("\xab", $length)
        );
    }
}
