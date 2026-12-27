<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database;

use Quelora\Comments\Infrastructure\Database\Migration;
use Quelora\Comments\Infrastructure\Database\Migrations;
use Quelora\Comments\Infrastructure\Database\Schema\CreateCommentAudios;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use WP_UnitTestCase;

/**
 * Migration 13 (stage 11.3, plan specs/audio-comments.md §7): the recordings table is the last migration of the
 * schema, InnoDB, with one recording per comment.
 */
final class CreateCommentAudiosTest extends WP_UnitTestCase
{
    public function test_the_table_is_the_last_migration_of_the_schema(): void
    {
        global $wpdb;
        $schema = array_values(array_filter(
            Migrations::all($wpdb),
            static fn (Migration $migration): bool => str_contains($migration::class, '\\Schema\\')
        ));
        $last = end($schema);

        $this->assertInstanceOf(CreateCommentAudios::class, $last);
        $this->assertSame(13, $last->version());
        $this->assertSame(TableRegistry::COMMENT_AUDIOS, CreateCommentAudios::TABLE);
        $this->assertSame(
            'InnoDB',
            $wpdb->get_var($wpdb->prepare(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
                $wpdb->prefix . CreateCommentAudios::TABLE
            ))
        );
    }

    public function test_a_comment_has_one_recording(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . CreateCommentAudios::TABLE;
        $row = [
            '_id' => str_repeat('a', 24),
            'comment_id' => str_repeat('b', 24),
            'audioData' => base64_encode("\x1A\x45\xDF\xA3webm"),
            'audioHash' => sha1('x'),
            'bytes' => 8,
            'created_at' => '2026-12-11 10:00:00.000',
        ];
        $this->assertSame(1, $wpdb->insert($table, $row));

        $suppress = $wpdb->suppress_errors(true);
        try {
            $again = $wpdb->insert($table, ['_id' => str_repeat('c', 24)] + $row);
        } finally {
            $wpdb->suppress_errors($suppress);
        }

        $this->assertFalse($again);
    }
}
