<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Database;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\QueryError;

/**
 * Covers the recognition of unique violations in the messages of MySQL 5.7, MySQL 8 and MariaDB.
 */
final class QueryErrorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function duplicates(): iterable
    {
        yield 'MariaDB and MySQL 5.7' => ["Duplicate entry 'abc' for key 'entity'", 'entity'];
        yield 'MySQL 8 qualifies the key' => ["Duplicate entry 'abc' for key 'wp_quelora_posts.entity'", 'entity'];
        yield 'primary key' => ["Duplicate entry '6b1354000a1b2c3d4e000001' for key 'PRIMARY'", 'PRIMARY'];
        yield 'composite value with quotes' => ["Duplicate entry 'it's-x' for key 'profile_target'", 'profile_target'];
    }

    /**
     * @dataProvider duplicates
     */
    public function testRecognisesUniqueViolations(string $message, string $key): void
    {
        $error = QueryError::from('wp_quelora_posts', 'insert into', $message);

        self::assertInstanceOf(DuplicateRow::class, $error);
        self::assertSame($key, $error->key());
        self::assertSame('wp_quelora_posts', $error->table());
    }

    public function testOtherErrorsAreDatabaseErrors(): void
    {
        $error = QueryError::from('wp_quelora_posts', 'insert into', "Table 'wp.wp_quelora_posts' doesn't exist");

        self::assertInstanceOf(DatabaseError::class, $error);
        self::assertStringContainsString("doesn't exist", $error->getMessage());
    }

    public function testAFailureWithoutAMessageIsStillAnError(): void
    {
        $error = QueryError::from('wp_quelora_posts', 'insert into', '');

        self::assertInstanceOf(DatabaseError::class, $error);
        self::assertStringContainsString('wpdb refused the values', $error->getMessage());
    }
}
