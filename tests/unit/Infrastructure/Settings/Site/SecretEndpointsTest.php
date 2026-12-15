<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Settings\Site;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\Site\SecretEndpoints;

/**
 * Finding S-12: the mask stands for a stored key only while the URLs it is sent to are unchanged.
 */
final class SecretEndpointsTest extends TestCase
{
    private const STORED = [
        'toxicity' => [
            'provider' => 'Perspective',
            'apiKeyCipher' => 'aa:bb',
            'url' => 'https://legacy.example.test/analyze',
            'providerDetails' => [
                'Perspective' => ['apiKeyCipher' => 'cc:dd', 'url' => ''],
                'Detoxifi' => ['apiKeyCipher' => 'ee:ff', 'url' => 'http://detoxify.internal.test/moderate'],
            ],
        ],
        'giphy' => ['apiKeyCipher' => '11:22', 'searchUrl' => '', 'trendingUrl' => ''],
        'moderation' => ['apiKeyCipher' => '33:44', 'provider' => 'OpenAI'],
    ];

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function moves(): iterable
    {
        yield 'a provider URL' => [['toxicity', 'providerDetails', 'Detoxifi', 'url'], 'http://elsewhere.test/'];
        yield 'a URL where there was none' => [['toxicity', 'providerDetails', 'Perspective', 'url'], 'https://x.test'];
        yield 'the legacy URL' => [['toxicity', 'url'], 'https://elsewhere.test/analyze'];
        yield 'the Giphy search URL' => [['giphy', 'searchUrl'], 'https://gifs.elsewhere.test/search'];
        yield 'the Giphy trending URL' => [['giphy', 'trendingUrl'], 'https://gifs.elsewhere.test/trending'];
    }

    /**
     * @dataProvider moves
     * @param list<string> $path
     */
    public function testAMaskedKeyWithANewUrlIsRefused(array $path, string $url): void
    {
        $tree = self::changed(self::form(), $path, $url);

        $this->expectException(InvalidSettings::class);
        $this->expectExceptionMessage(SecretEndpoints::RETYPE);

        SecretEndpoints::check($tree, self::STORED);
    }

    public function testUnchangedUrlsKeepTheMask(): void
    {
        $tree = self::form();
        // Spaces around a URL and a missing empty one change nothing.
        $tree['toxicity']['providerDetails']['Detoxifi']['url'] = ' http://detoxify.internal.test/moderate ';
        unset($tree['giphy']['trendingUrl']);
        // A switch of provider does not move a key: each provider keeps its own URL.
        $tree['toxicity']['provider'] = 'Detoxifi';

        SecretEndpoints::check($tree, self::STORED);
        $this->addToAssertionCount(1);
    }

    public function testATypedOrClearedKeyMayGoToANewUrl(): void
    {
        $tree = self::form();
        $tree['toxicity']['providerDetails']['Detoxifi'] = ['apiKey' => 'typed', 'url' => 'http://elsewhere.test/'];
        $tree['giphy'] = ['apiKey' => '', 'searchUrl' => 'https://gifs.elsewhere.test/search', 'trendingUrl' => ''];

        SecretEndpoints::check($tree, self::STORED);
        $this->addToAssertionCount(1);
    }

    /**
     * The form as the screens send it back: every stored key masked, the URLs as stored.
     *
     * @return array<string, mixed>
     */
    private static function form(): array
    {
        return [
            'toxicity' => [
                'provider' => 'Perspective',
                'apiKey' => Secret::MASK,
                'url' => 'https://legacy.example.test/analyze',
                'providerDetails' => [
                    'Perspective' => ['apiKey' => Secret::MASK, 'url' => ''],
                    'Detoxifi' => ['apiKey' => Secret::MASK, 'url' => 'http://detoxify.internal.test/moderate'],
                ],
            ],
            'giphy' => ['apiKey' => Secret::MASK, 'searchUrl' => '', 'trendingUrl' => ''],
            'moderation' => ['apiKey' => Secret::MASK, 'provider' => 'Grok'],
        ];
    }

    /**
     * The tree with the value at the path replaced.
     *
     * @param array<mixed> $tree
     * @param list<string> $path
     * @return array<mixed>
     */
    private static function changed(array $tree, array $path, string $value): array
    {
        $key = array_shift($path);
        if (null === $key) {
            return $tree;
        }
        $child = $tree[$key] ?? [];
        $tree[$key] = [] === $path ? $value : self::changed(is_array($child) ? $child : [], $path, $value);

        return $tree;
    }
}
