<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Import;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Import\InvalidPackage;
use Quelora\Comments\Cloud\Import\PackageManifest;

/**
 * The manifest of a package exported from Quelora Cloud (specs/migration-format.md "Manifest", "Import" step 1).
 */
final class PackageManifestTest extends TestCase
{
    public function testAValidManifestIsRead(): void
    {
        $manifest = PackageManifest::parse((string) json_encode(self::manifest()));

        $this->assertSame('QU-SYNTHETI-CSITE', $manifest->cid);
        $this->assertSame(1767323045678, $manifest->createdAt);
        $this->assertSame(
            ['file' => 'posts.jsonl', 'count' => 2, 'sha256' => str_repeat('a', 64)],
            $manifest->collections['posts']
        );
        $this->assertSame(['file' => 'client.json', 'sha256' => str_repeat('b', 64)], $manifest->client);
        $this->assertSame(['enterpriseprofiles' => 3], $manifest->excluded, 'Zero counts are left out.');
        $this->assertSame(['profiles.passkeys'], $manifest->fields);
        $this->assertSame(['Synthetic warning.'], $manifest->warnings);
        $this->assertEquals($manifest, PackageManifest::fromArray($manifest->toArray()));
    }

    public function testAFolderIsRead(): void
    {
        $manifest = PackageManifest::parse((string) json_encode(array_merge(self::manifest(), ['collections' => [
            'posts' => ['file' => 'posts.jsonl', 'count' => 2, 'sha256' => str_repeat('a', 64)],
            'gamificationassets' => ['dir' => 'gamification/assets/', 'count' => 3, 'sha256' => str_repeat('C', 64)],
        ]])));

        $this->assertSame(['posts'], array_keys($manifest->collections));
        $this->assertSame(
            ['gamificationassets' => ['dir' => 'gamification/assets/', 'count' => 3, 'sha256' => str_repeat('c', 64)]],
            $manifest->directories
        );
        $this->assertEquals($manifest, PackageManifest::fromArray($manifest->toArray()));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusals(): iterable
    {
        yield 'another format' => [['format' => 'zip'], 'format'];
        yield 'a newer version' => [['schema_version' => 2], 'schema_version'];
        yield 'no version' => [['schema_version' => '1'], 'invalid_manifest'];
        yield 'the other direction' => [['direction' => 'self-hosted-to-cloud'], 'direction'];
        yield 'no cid' => [['site' => ['url' => 'https://example.test']], 'invalid_manifest'];
        yield 'a malformed cid' => [['site' => ['cid' => 'QU-1']], 'invalid_manifest'];
        yield 'no date' => [['created_at' => 'yesterday'], 'invalid_manifest'];
        yield 'a file under another name' => [
            ['collections' => ['posts' => ['file' => '../posts.jsonl', 'count' => 1, 'sha256' => str_repeat('a', 64)]]],
            'invalid_manifest',
        ];
        yield 'a bad checksum' => [
            ['collections' => ['posts' => ['file' => 'posts.jsonl', 'count' => 1, 'sha256' => 'abc']]],
            'invalid_manifest',
        ];
        yield 'a folder outside the package' => [
            ['collections' => ['assets' => ['dir' => '../assets/', 'count' => 1, 'sha256' => str_repeat('a', 64)]]],
            'invalid_manifest',
        ];
        yield 'a folder without its slash' => [
            ['collections' => ['assets' => ['dir' => 'assets', 'count' => 1, 'sha256' => str_repeat('a', 64)]]],
            'invalid_manifest',
        ];
        yield 'a bad collection name' => [
            ['collections' => ['Posts' => ['file' => 'Posts.jsonl', 'count' => 1, 'sha256' => str_repeat('a', 64)]]],
            'invalid_manifest',
        ];
    }

    /**
     * @param array<string, mixed> $override
     * @dataProvider refusals
     */
    public function testRefusals(array $override, string $reason): void
    {
        try {
            PackageManifest::parse((string) json_encode(array_merge(self::manifest(), $override)));
            $this->fail('Refused');
        } catch (InvalidPackage $invalid) {
            $this->assertSame($reason, $invalid->reason);
        }
    }

    public function testNotJson(): void
    {
        $this->expectException(InvalidPackage::class);
        PackageManifest::parse('[1, 2');
    }

    /**
     * @return array<string, mixed>
     */
    private static function manifest(): array
    {
        return [
            'format' => 'quelora-migration',
            'schema_version' => 1,
            'direction' => 'cloud-to-self-hosted',
            'generator' => ['name' => 'quelora-cloud', 'version' => '1.0.0'],
            'created_at' => '2026-01-02T03:04:05.678Z',
            'site' => ['cid' => 'QU-SYNTHETI-CSITE', 'url' => 'https://example.test'],
            'collections' => [
                'posts' => ['file' => 'posts.jsonl', 'count' => 2, 'sha256' => str_repeat('a', 64)],
            ],
            'client' => ['file' => 'client.json', 'sha256' => str_repeat('b', 64)],
            'excluded' => ['enterpriseprofiles' => 3, 'pushsubscriptions' => 0, 'fields' => ['profiles.passkeys']],
            'warnings' => ['Synthetic warning.'],
        ];
    }
}
