<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Profiles;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Profiles\PicturePolicy;

/**
 * Covers which stored pictures the account's avatar replaces (`ensureProfileExists`, specs/data-model.md §4.4).
 */
final class PicturePolicyTest extends TestCase
{
    private const UPLOADS = 'https://example.org/wp-content/uploads';

    private const AVATAR = 'https://secure.gravatar.com/avatar/abc?s=96';

    /**
     * @return iterable<string, array{string|null, string|null, string|null}>
     */
    public static function cases(): iterable
    {
        yield 'no picture takes the avatar' => [null, self::AVATAR, self::AVATAR];
        yield 'an older avatar is replaced' => ['https://secure.gravatar.com/avatar/old', self::AVATAR, self::AVATAR];
        yield 'a missing avatar clears a remote picture' => ['https://example.com/a.png', null, null];
        yield 'a data URI is kept' => ['data:image/webp;base64,AAAA', self::AVATAR, 'data:image/webp;base64,AAAA'];
        yield 'an upload is kept' => [self::UPLOADS . '/a.webp', self::AVATAR, self::UPLOADS . '/a.webp'];
        yield 'the data URI check is case-sensitive, as in the original' => [
            'data:IMAGE/png;base64,AAAA',
            self::AVATAR,
            self::AVATAR,
        ];
    }

    /**
     * @dataProvider cases
     */
    public function testKeepsOnlyPicturesTheMemberChose(?string $stored, ?string $avatar, ?string $expected): void
    {
        $policy = new PicturePolicy(static fn (): string => self::UPLOADS);

        self::assertSame($expected, $policy->resolve($stored, $avatar));
    }

    public function testAnEmptyUploadsUrlMarksNothingAsLocal(): void
    {
        $policy = new PicturePolicy(static fn (): string => '');

        self::assertSame(self::AVATAR, $policy->resolve('https://example.com/a.png', self::AVATAR));
    }
}
