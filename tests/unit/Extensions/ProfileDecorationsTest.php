<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Extensions;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Extensions\ProfileDecorations;
use Quelora\Comments\Extensions\ProfileDecorator;

/**
 * The profile decorator applied to formatted responses (specs/gamification.md §8.4): every `profile` object of a
 * list, nested replies included, decorated with one call for the distinct ids; nothing at all without a decorator.
 */
final class ProfileDecorationsTest extends TestCase
{
    /** @var list<list<string>> */
    private array $calls = [];

    public function testWithoutADecoratorTheResponseIsUntouched(): void
    {
        $decorations = new ProfileDecorations(new ExtensionPoints(static function (): void {
        }));
        $comments = $this->thread();

        self::assertSame($comments, $decorations->comments($comments));
        self::assertSame(['_id' => 'a'], $decorations->profile(['_id' => 'a']));
    }

    public function testCommentsAndTheirRepliesAreDecoratedInOneCall(): void
    {
        $decorated = $this->decorations()->comments($this->thread());

        self::assertSame([['a', 'b']], $this->calls);
        self::assertSame(['_id' => 'a', 'name' => 'Ann', 'level' => 3], $decorated[0]['profile']);
        self::assertSame(['_id' => 'b', 'level' => 1], $decorated[0]['replies']['list'][0]['profile']);
        self::assertSame(['_id' => 'a', 'name' => 'Ann', 'level' => 3], $decorated[1]['profile']);
        // A removed comment's placeholder keeps its empty profile.
        self::assertSame([], $decorated[2]['profile']);
        self::assertSame('text', $decorated[0]['text']);
    }

    public function testAProfileAndOneCommentAreDecorated(): void
    {
        $decorations = $this->decorations();

        self::assertSame(['_id' => 'b', 'level' => 1], $decorations->profile(['_id' => 'b']));
        self::assertSame(
            ['_id' => 'x', 'profile' => ['_id' => 'a', 'level' => 3]],
            $decorations->comment(['_id' => 'x', 'profile' => ['_id' => 'a']])
        );
    }

    public function testAProfileTheDecoratorDoesNotKnowStaysAsItIs(): void
    {
        self::assertSame(['_id' => 'zzz'], $this->decorations()->profile(['_id' => 'zzz']));
    }

    private function decorations(): ProfileDecorations
    {
        $points = new ExtensionPoints(static function (): void {
        });
        $calls = &$this->calls;
        (new ExtensionHooks($points, 'levels'))->decorateProfiles(new class ($calls) implements ProfileDecorator {
            /**
             * @param list<list<string>> $calls
             */
            public function __construct(private array &$calls)
            {
            }

            public function decorate(array $profileIds): array
            {
                $this->calls[] = $profileIds;

                return array_intersect_key(['a' => ['level' => 3], 'b' => ['level' => 1]], array_flip($profileIds));
            }
        });

        return new ProfileDecorations($points);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function thread(): array
    {
        return [
            [
                '_id' => 'c1',
                'text' => 'text',
                'profile' => ['_id' => 'a', 'name' => 'Ann'],
                'replies' => ['list' => [['_id' => 'r1', 'profile' => ['_id' => 'b']]]],
            ],
            ['_id' => 'c2', 'profile' => ['_id' => 'a', 'name' => 'Ann']],
            ['_id' => 'c3', 'profile' => []],
        ];
    }
}
