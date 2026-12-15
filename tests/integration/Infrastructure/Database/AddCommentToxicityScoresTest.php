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
 * Migration 5 on a comments table as sites had it at schema version 4 (decision D25): both score columns are added,
 * the existing comments stay unscored, the table then equals the current schema, and running it again changes
 * nothing.
 *
 * The table is a real one under its own prefix, dropped afterwards: InnoDB temporary tables cannot hold the table's
 * FULLTEXT index. Creating and altering it commits the test's transaction, so the test writes nothing else.
 */
final class AddCommentToxicityScoresTest extends WP_UnitTestCase
{
    /** Prefix of the scratch table, after the site's. */
    private const PREFIX = 'qlctoxicity_';

    private TableRegistry $scratch;

    public function set_up(): void
    {
        parent::set_up();
        global $wpdb;
        $this->scratch = new TableRegistry($wpdb->prefix . self::PREFIX);
        remove_filter('query', [$this, '_create_temporary_tables']);
        remove_filter('query', [$this, '_drop_temporary_tables']);
        (new SchemaInstaller($wpdb, $this->scratch))->install($this->statement(TablesV1::statements()));
        (new AddCommentHiddenBy($wpdb, $this->scratch))->up();
    }

    public function tear_down(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $this->table()));
        add_filter('query', [$this, '_drop_temporary_tables']);
        add_filter('query', [$this, '_create_temporary_tables']);
        parent::tear_down();
    }

    public function test_the_comments_table_gets_its_score_columns_once(): void
    {
        global $wpdb;
        $wpdb->insert($this->table(), [
            '_id' => 'aaaaaaaaaaaaaaaaaaaaaaa1',
            'post' => 'bbbbbbbbbbbbbbbbbbbbbbbb',
            'entity' => 'cccccccccccccccccccccccc',
            'root' => 'aaaaaaaaaaaaaaaaaaaaaaa1',
            'profile_id' => 'dddddddddddddddddddddddd',
            'author' => 'author-hash',
            'text' => 'Synthetic comment',
            'created_at' => '2026-12-01 00:00:00.000',
            'updated_at' => '2026-12-01 00:00:00.000',
        ]);
        $migration = new AddCommentToxicityScores($wpdb, $this->scratch);

        $this->assertSame(5, $migration->version());
        $migration->up();

        $this->assertSame([1, 1], $this->counts());
        $this->assertSame(
            ['toxicity_score' => null, 'toxicity_scores' => null],
            $wpdb->get_row($wpdb->prepare('SELECT toxicity_score, toxicity_scores FROM %i', $this->table()), ARRAY_A),
            'A comment written before was not scored.'
        );
        $this->assertSame(
            [],
            (new SchemaInstaller($wpdb, $this->scratch))->install($this->statement(CurrentSchema::statements())),
            'The columns are the ones the current schema declares.'
        );

        $migration->up();

        $this->assertSame([1, 1], $this->counts(), 'Running it again adds nothing.');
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

        return [
            TableRegistry::COMMENTS => str_replace(
                '{prefix}',
                $wpdb->prefix . self::PREFIX,
                $statements[TableRegistry::COMMENTS]
            ),
        ];
    }

    private function table(): string
    {
        return $this->scratch->name(TableRegistry::COMMENTS);
    }

    /**
     * Number of `toxicity_score` and `toxicity_scores` columns.
     *
     * @return list<int>
     */
    private function counts(): array
    {
        global $wpdb;
        $count = fn (string $like): int => count(
            $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $this->table(), $like))
        );

        return [$count('toxicity\_score'), $count('toxicity\_scores')];
    }
}
