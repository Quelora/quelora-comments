<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Notifications\Email;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Notifications\Email\UnsubscribeLinks;

/**
 * Covers the signed unsubscribe links of notification e-mails.
 */
final class UnsubscribeLinksTest extends TestCase
{
    private const PROFILE = '5f1a2b3c4d5e6f7a8b9c0d1e';

    public function testTheLinkCarriesTheProfileAndASignatureOnTheHomeUrl(): void
    {
        $url = self::links()->url(self::PROFILE);

        $this->assertMatchesRegularExpression(
            '#^https://example\.test/\?quelora_unsubscribe=5f1a2b3c4d5e6f7a8b9c0d1e&quelora_sig=[A-Za-z0-9_-]{43}$#',
            $url
        );
        $this->assertStringStartsWith(
            'https://example.test/?lang=es&quelora_unsubscribe=',
            self::links('secret', 'https://example.test/?lang=es')->url(self::PROFILE)
        );
    }

    public function testTheSignatureOfTheLinkVerifies(): void
    {
        $this->assertTrue(self::links()->verify(self::PROFILE, self::signature(self::links()->url(self::PROFILE))));
    }

    public function testATamperedOrBorrowedSignatureDoesNot(): void
    {
        $signature = self::signature(self::links()->url(self::PROFILE));
        $tampered = ('A' === $signature[0] ? 'B' : 'A') . substr($signature, 1);

        $this->assertFalse(self::links()->verify(self::PROFILE, $tampered));
        $this->assertFalse(self::links()->verify('5f1a2b3c4d5e6f7a8b9c0d1f', $signature), 'Another profile.');
        $this->assertFalse(self::links('another secret')->verify(self::PROFILE, $signature), 'Another site.');
        $this->assertFalse(self::links()->verify(self::PROFILE, ''));
        $this->assertFalse(self::links()->verify('', $signature));
    }

    private static function links(string $secret = 'secret', string $base = 'https://example.test/'): UnsubscribeLinks
    {
        return new UnsubscribeLinks(static fn (): string => $secret, static fn (): string => $base);
    }

    private static function signature(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $signature = $query[UnsubscribeLinks::SIGNATURE_ARG] ?? '';

        return is_string($signature) ? $signature : '';
    }
}
