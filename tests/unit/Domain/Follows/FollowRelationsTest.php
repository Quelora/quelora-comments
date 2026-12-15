<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Follows;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Follows\FollowRelations;

/**
 * Covers where FollowRelations puts the viewer's flags (decision D89): on profile shapes that carry them, and on
 * their `author` stubs, never on other items.
 */
final class FollowRelationsTest extends TestCase
{
    private const ONE = 'aaaaaaaaaaaaaaaaaaaaaaaa';

    private const TWO = 'bbbbbbbbbbbbbbbbbbbbbbbb';

    public function testFlagsGoOnProfilesAndAuthorStubsThatCarryThem(): void
    {
        $items = [
            ['_id' => self::ONE, 'name' => 'one'] + FollowRelations::NONE,
            ['_id' => 'cccccccccccccccccccccccc', 'author' => ['_id' => self::TWO] + FollowRelations::NONE],
            ['_id' => 'dddddddddddddddddddddddd', 'text' => 'Not a profile'],
            ['_id' => 'eeeeeeeeeeeeeeeeeeeeeeee', 'author' => ['_id' => self::ONE, 'name' => 'no flags']],
        ];
        $flags = [self::TWO => ['isFollowing' => true, 'isFollower' => true, 'isFollowRequestSent' => false]];

        $this->assertSame([self::ONE, self::TWO], FollowRelations::idsIn($items));
        $applied = FollowRelations::apply($items, $flags);

        $this->assertSame($items[0], $applied[0], 'Without a relation the flags stay false.');
        $this->assertSame(['_id' => self::TWO] + $flags[self::TWO], $applied[1]['author']);
        $this->assertSame([$items[2], $items[3]], [$applied[2], $applied[3]]);
        $this->assertSame(['_id', 'name', 'isFollowing', 'isFollower', 'isFollowRequestSent'], array_keys($applied[0]));
    }
}
