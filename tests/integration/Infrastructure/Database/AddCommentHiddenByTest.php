<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database;

use Quelora\Comments\Infrastructure\Database\Schema\AddCommentHiddenBy;
use Quelora\Comments\Infrastructure\Database\Schema\AddCommentToxicityScores;
use Quelora\Comments\Infrastructure\Database\Schema\CurrentSchema;
use Quelora\Comments\Infrastructure\Database\Schema\SchemaInstaller;
use Quelora\Comments\Infrastructure\Database\Schema\TablesV1;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use WP_UnitTestCase;

/**
 * Migration 2 on a comments table as sites had it at schema version 1, with comments already invisible (decision
 * D77): the column is added, every invisible comment counts as deleted by its author, and running it again changes
 * nothing.
 *
 * The table is a real one under its own prefix, dropped afterwards: InnoDB temporary tables cannot hold the table's
 * FULLTEXT index. Creating and altering it commits the test's transaction, so the test writes nothing else.
 */
final class AddCommentHiddenByTest extends WP_UnitTestCase
{
    /** Prefix of the scratch table, after the site's. */
    private const PREFIX = 'qlcmigration_';

    private TableRegistry $scratch;

    public function set_up(): void
    {
        parent::set_up();
        global $wpdb;
        $this->scratch = new TableRegistry($wpdb->prefix . self::PREFIX);
        remove_filter('query', [$this, '_create_temporary_tables']);
        remove_filter('query', [$this, '_drop_temporary_tables']);
        (new SchemaInstaller($wpdb, $this->scratch))->install($this->statement(TablesV1::statements()));
    }

    public function tear_down(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $this->table()));
        add_filter('query', [$this, '_drop_temporary_tables']);
        add_filter('query', [$this, '_create_temporary_tables']);
        parent::tear_down();
    }

    public function test_existing_invisible_comments_count_as_deleted_by_their_author(): void
    {
        global $wpdb;
        $visible = $this->insertComment('aaaaaaaaaaaaaaaaaaaaaaa1', true);
        $deleted = $this->insertComment('aaaaaaaaaaaaaaaaaaaaaaa2', false);
        $hidden = $this->insertComment('aaaaaaaaaaaaaaaaaaaaaaa3', false);
        $migration = new AddCommentHiddenBy($wpdb, $this->scratch);

        $this->assertSame(2, $migration->version());
        $migration->up();

        $this->assertSame([$visible => null, $deleted => 'author', $hidden => 'author'], $this->origins());
        // Migration 5 adds the table's later columns.
        (new AddCommentToxicityScores($wpdb, $this->scratch))->up();
        $this->assertSame(
            [],
            (new SchemaInstaller($wpdb, $this->scratch))->install($this->statement(CurrentSchema::statements())),
            'The column is the one the current schema declares.'
        );

        // Again, after a moderator hid a comment: nothing changes.
        $wpdb->update($this->table(), ['hidden_by' => 'moderator'], ['_id' => $hidden]);
        $migration->up();

        $this->assertSame([$visible => null, $deleted => 'author', $hidden => 'moderator'], $this->origins());
    }

    /**
     * The comments statement of a schema, for the scratch table: SchemaInstaller fills `{prefix}` with the site's.
     *
     * @param array<string, string> $statements
     * @return array<string, string>
     */
    private function statement(array $statements): array
    {
        global $wpdb;
        $statement = str_replace(
            '{prefix}',
            $wpdb->prefix . self::PREFIX,
            $statements[TableRegistry::COMMENTS]
        );

        return [TableRegistry::COMMENTS => $statement];
    }

    private function table(): string
    {
        return $this->scratch->name(TableRegistry::COMMENTS);
    }

    /**
     * Stores a version 1 comment row.
     */
    private function insertComment(string $id, bool $visible): string
    {
        global $wpdb;
        $row = [
            '_id' => $id,
            'post' => 'bbbbbbbbbbbbbbbbbbbbbbbb',
            'entity' => 'cccccccccccccccccccccccc',
            'root' => $id,
            'profile_id' => 'dddddddddddddddddddddddd',
            'author' => 'author-hash',
            'text' => 'Synthetic comment',
            'visible' => $visible ? 1 : 0,
            'created_at' => '2026-12-01 00:00:00.000',
            'updated_at' => '2026-12-01 00:00:00.000',
        ];
        $this->assertNotFalse($wpdb->insert($this->table(), $row, array_fill(0, count($row), '%s')));

        return $id;
    }

    /**
     * `hidden_by` of every row, keyed by `_id`.
     *
     * @return array<string, string|null>
     */
    private function origins(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT _id, hidden_by FROM %i ORDER BY _id', $this->table()),
            ARRAY_A
        );

        return array_column($rows, 'hidden_by', '_id');
    }
}
