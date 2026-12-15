<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Id;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Id\AuthorId;
use Quelora\Comments\Infrastructure\Id\EntityId;

/**
 * Covers `entity` and `author` derivation with the test vectors of specs/identifiers.md.
 */
final class DerivedIdsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function entityVectors(): iterable
    {
        yield 'post-1' => ['post-1', '38ba61681706177105d426c1'];
        yield 'post-34' => ['post-34', '75d328114978a1c1f00928d4'];
        yield 'post-123' => ['post-123', '3b97acffd5c638ce8414733d'];
        yield 'post-98765' => ['post-98765', '6c747555b48b991a5d013386'];
        yield 'already hex' => ['75D328114978A1C1F00928D4', '75d328114978a1c1f00928d4'];
        // A trailing newline makes it a node id, not an entity, so it is hashed.
        $withNewline = "75d328114978a1c1f00928d4\n";
        yield 'hex with a newline' => [$withNewline, substr(hash('sha256', $withNewline), 0, 24)];
    }

    /**
     * @dataProvider entityVectors
     */
    public function testDerivesTheEntityOfANodeId(string $nodeId, string $expected): void
    {
        self::assertSame($expected, EntityId::fromNodeId($nodeId));
    }

    public function testDerivesTheEntityOfAPostId(): void
    {
        self::assertSame('75d328114978a1c1f00928d4', EntityId::fromPostId(34));
    }

    public function testRefusesANonPositivePostId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        EntityId::fromPostId(0);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function authorVectors(): iterable
    {
        yield 'user 1' => [1, '6b86b273ff34fce19d6b804eff5a3f5747ada4eaa22f1d49c01e52ddb7875b4b'];
        yield 'user 42' => [42, '73475cb40a568e8da8a045ced110137e159f890ac4da883b6b17dc651b3a8049'];
        yield 'user 1000' => [1000, '40510175845988f13f6162ed8526f0b09f73384467fa855e1e79b44a56562a58'];
    }

    /**
     * @dataProvider authorVectors
     */
    public function testDerivesTheAuthorOfAUser(int $userId, string $expected): void
    {
        self::assertSame($expected, AuthorId::fromUserId($userId));
    }

    public function testRefusesANonPositiveUserId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AuthorId::fromUserId(-1);
    }
}
