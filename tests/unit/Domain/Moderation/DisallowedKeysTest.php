<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Comments\CommentSender;
use Quelora\Comments\Domain\Moderation\DisallowedKeys;

/**
 * WordPress's Disallowed Comment Keys: WordPress's check gets the fields it checks for a logged-in commenter, its
 * answer decides, and moderators and the post's author are not checked.
 */
final class DisallowedKeysTest extends TestCase
{
    private const WRITER = 7;

    private const POST = 42;

    /** @var list<list<string>> */
    private array $checked = [];

    private bool $listed = false;

    /** @var list<array{int, ?int}> */
    private array $exemptions = [];

    /**
     * @param list<int> $exempt Users exempt from the list.
     */
    private function keys(array $exempt = []): DisallowedKeys
    {
        return new DisallowedKeys(
            static fn (int $userId): string => self::WRITER === $userId ? 'Synthetic Writer' : '',
            static fn (int $userId): string => self::WRITER === $userId ? 'writer@example.test' : '',
            function (int $userId, ?int $wpPostId) use ($exempt): bool {
                $this->exemptions[] = [$userId, $wpPostId];

                return in_array($userId, $exempt, true);
            },
            function (string ...$fields): bool {
                $this->checked[] = array_values($fields);

                return $this->listed;
            }
        );
    }

    private static function sender(int $userId = self::WRITER): CommentSender
    {
        return new CommentSender($userId, '192.0.2.10', 'Synthetic Browser/1.0', 'https://example.test/a-post/');
    }

    public function testWordPressChecksWhatItChecksForALoggedInCommenter(): void
    {
        $this->assertFalse($this->keys()->refuses('A friendly text', self::POST, self::sender()));

        $this->assertSame(
            [['Synthetic Writer', 'writer@example.test', '', 'A friendly text', '192.0.2.10', 'Synthetic Browser/1.0']],
            $this->checked
        );
        $this->assertSame([[self::WRITER, self::POST]], $this->exemptions);
    }

    public function testAMatchRefusesTheText(): void
    {
        $this->listed = true;

        $this->assertTrue($this->keys()->refuses('A listed text', self::POST, self::sender()));
    }

    public function testAnExemptWriterIsNotChecked(): void
    {
        $this->listed = true;

        $this->assertFalse($this->keys([self::WRITER])->refuses('A listed text', self::POST, self::sender()));
        $this->assertSame([], $this->checked);
    }

    public function testAPostWithoutAWordPressPostIsAskedAboutWithNull(): void
    {
        $this->keys()->refuses('A friendly text', null, self::sender(8));

        $this->assertSame([[8, null]], $this->exemptions);
        $this->assertSame([['', '', '', 'A friendly text', '192.0.2.10', 'Synthetic Browser/1.0']], $this->checked);
    }
}
