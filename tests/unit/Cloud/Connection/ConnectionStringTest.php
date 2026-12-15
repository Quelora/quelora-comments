<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Connection;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Connection\ConnectionString;
use Quelora\Comments\Cloud\Connection\InvalidConnectionString;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;

/**
 * The connection string (decision D95, specs/cloud-mode.md §4.3): version 2 with a site key, and the older
 * `URL:CID:SECRET`, split from the right.
 */
final class ConnectionStringTest extends TestCase
{
    public function testAVersion2StringGivesTheDashboardApiTheCidAndTheSiteKey(): void
    {
        $parsed = ConnectionString::parse('  ' . MockCloud::v2String() . "\n", false);

        self::assertSame(ConnectionString::VERSION_2, $parsed->version);
        self::assertSame(MockCloud::CID, $parsed->cid);
        self::assertSame(MockCloud::DASHBOARD, $parsed->url);
        self::assertNotNull($parsed->siteKey);
        self::assertSame(MockCloud::KEY_ID, $parsed->siteKey->keyId);
        self::assertSame(MockCloud::KEY_SECRET, $parsed->siteKey->secret->reveal());
        self::assertFalse($parsed->widgetSecret->hasValue());
    }

    public function testAVersion2PortIsKeptUnlessItIsHttpsDefault(): void
    {
        $key = '?k=' . MockCloud::KEY_ID . '.' . MockCloud::KEY_SECRET;

        self::assertSame(
            'https://cloud.example.test:8443',
            ConnectionString::parse('quelora://Cloud.Example.test:8443/' . MockCloud::CID . $key, false)->url
        );
        self::assertSame(
            'https://cloud.example.test',
            ConnectionString::parse('QUELORA://cloud.example.test:443/' . MockCloud::CID . '/' . $key, false)->url
        );
    }

    public function testTheOlderStringIsSplitFromTheRight(): void
    {
        $parsed = ConnectionString::parse('https://Cloud.example.test:8080/api/:qu-mockcld1-test1:s3cr3t-Value', false);

        self::assertSame(ConnectionString::LEGACY, $parsed->version);
        self::assertSame('https://cloud.example.test:8080/api', $parsed->url);
        self::assertSame(MockCloud::CID, $parsed->cid);
        self::assertNull($parsed->siteKey);
        self::assertSame('s3cr3t-Value', $parsed->widgetSecret->reveal());
    }

    public function testHttpIsAcceptedOnlyWhereAllowed(): void
    {
        $string = 'http://cloud.example.test:' . MockCloud::CID . ':secret';

        self::assertSame('http://cloud.example.test', ConnectionString::parse($string, true)->url);
        $this->assertRefused($string, InvalidConnectionString::URL, false);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidStrings(): array
    {
        $cid = MockCloud::CID;
        $v2 = 'quelora://cloud.example.test/';
        $key = 'mock-key-0001.' . MockCloud::KEY_SECRET;
        $url = 'https://cloud.example.test';

        return [
            'empty' => ['   ', InvalidConnectionString::EMPTY],
            'two parts' => ["{$cid}:secret", InvalidConnectionString::FORMAT],
            'bad cid' => ["{$url}:QU-SHORT:secret", InvalidConnectionString::CID],
            'no host' => ["https://:{$cid}:secret", InvalidConnectionString::URL],
            'credentials in url' => ["https://u:p@cloud.example.test:{$cid}:secret", InvalidConnectionString::URL],
            'query in url' => ["{$url}/?a=b:{$cid}:secret", InvalidConnectionString::URL],
            'other scheme' => ["ftp://cloud.example.test:{$cid}:secret", InvalidConnectionString::URL],
            'empty secret' => ["{$url}:{$cid}:", InvalidConnectionString::KEY],
            'v2 bad cid' => ["{$v2}QU-1?k={$key}", InvalidConnectionString::CID],
            'v2 no key' => ["{$v2}{$cid}?x=1", InvalidConnectionString::KEY],
            'v2 short key id' => ["{$v2}{$cid}?k=short." . MockCloud::KEY_SECRET, InvalidConnectionString::KEY],
            'v2 short secret' => ["{$v2}{$cid}?k=mock-key-0001.abcd", InvalidConnectionString::KEY],
            'v2 padded secret' => ["{$v2}{$cid}?k={$key}=", InvalidConnectionString::KEY],
            'v2 credentials' => ["quelora://u:p@cloud.example.test/{$cid}?k={$key}", InvalidConnectionString::FORMAT],
            'v2 fragment' => ["{$v2}{$cid}?k={$key}#x", InvalidConnectionString::FORMAT],
            'v2 bad host' => ["quelora://cloud_example.test/{$cid}?k={$key}", InvalidConnectionString::URL],
        ];
    }

    /**
     * @dataProvider invalidStrings
     */
    public function testInvalidStringsAreRefusedWithTheirReason(string $string, string $reason): void
    {
        $this->assertRefused($string, $reason, false);
    }

    public function testTheMessageNeverQuotesTheString(): void
    {
        try {
            ConnectionString::parse('https://cloud.example.test:QU-SHORT:very-secret-value', false);
            self::fail('Refused.');
        } catch (InvalidConnectionString $invalid) {
            self::assertStringNotContainsString('very-secret-value', $invalid->getMessage());
        }
    }

    private function assertRefused(string $string, string $reason, bool $allowHttp): void
    {
        try {
            ConnectionString::parse($string, $allowHttp);
            self::fail('The string is refused.');
        } catch (InvalidConnectionString $invalid) {
            self::assertSame($reason, $invalid->reason);
        }
    }
}
