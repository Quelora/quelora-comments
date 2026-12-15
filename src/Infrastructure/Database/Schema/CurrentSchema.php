<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Schema;

use LogicException;

/**
 * The tables as the migrations leave them: the version 1 statements (TablesV1, migration 1) with the columns later
 * migrations add, and the tables they create. Fresh installs and upgraded sites end with the same tables, since both
 * run every migration in order; this is what they are checked against, and what restores them after a test drops
 * them. Keep it equal to the design schema (specs/schema.sql).
 *
 * A column added by a migration (ALTER TABLE ... ADD COLUMN) goes after the existing ones, so it is listed last;
 * an index added by one is listed after the table's other indexes.
 */
final class CurrentSchema
{
    /**
     * CREATE TABLE statements keyed by base table name, in creation order.
     *
     * @return array<string, string>
     */
    public static function statements(): array
    {
        $statements = TablesV1::statements();
        $statements['quelora_comments'] = self::withColumns(
            $statements['quelora_comments'],
            [AddCommentHiddenBy::DEFINITION, ...AddCommentToxicityScores::DEFINITIONS] // Migrations 2 and 5.
        );
        foreach (AddStatsIndexes::TABLES as $base) {
            $statements[$base] = self::withKeys($statements[$base], [AddStatsIndexes::DEFINITION]); // Migration 3.
        }
        $statements['quelora_jobs'] = self::withKeys(
            self::withColumns($statements['quelora_jobs'], [AddJobStartedAt::DEFINITION]),
            [AddJobStartedAt::KEY]
        ); // Migration 4.
        $statements[CreateCommentTranslates::TABLE] = CreateCommentTranslates::STATEMENT; // Migration 6.
        $statements[CreateCommentImports::TABLE] = CreateCommentImports::STATEMENT; // Migration 7.
        $statements[CreateRateEvents::TABLE] = CreateRateEvents::STATEMENT; // Migration 8.
        $statements[CreateFollowerTables::FOLLOWERS] = CreateFollowerTables::FOLLOWERS_STATEMENT; // Migration 9.
        $statements[CreateFollowerTables::REQUESTS] = CreateFollowerTables::REQUESTS_STATEMENT;
        $statements[CreateUsageTable::TABLE] = CreateUsageTable::STATEMENT; // Migration 10.
        $statements['quelora_profiles'] = str_replace(
            CreatePushSubscriptions::PUSH_COLUMN_BEFORE,
            CreatePushSubscriptions::PUSH_COLUMN_AFTER,
            $statements['quelora_profiles']
        ); // Migration 11.
        $statements[CreatePushSubscriptions::TABLE] = CreatePushSubscriptions::STATEMENT;
        foreach (AddCounterIndexes::DEFINITIONS as $base => $definition) {
            $statements[$base] = self::withKeys($statements[$base], [$definition]); // Migration 12.
        }
        $statements[CreateCommentAudios::TABLE] = CreateCommentAudios::STATEMENT; // Migration 13.

        return $statements;
    }

    /**
     * A statement with index definitions added after its last index.
     *
     * @param list<string> $definitions
     * @throws LogicException When the statement has no single closing line to insert before.
     */
    private static function withKeys(string $statement, array $definitions): string
    {
        $marker = "\n) ENGINE=";
        if (1 !== substr_count($statement, $marker)) {
            throw new LogicException('The statement has no single closing line.');
        }
        $keys = '';
        foreach ($definitions as $definition) {
            $keys .= ",\n  {$definition}";
        }

        return str_replace($marker, $keys . $marker, $statement);
    }

    /**
     * A statement with column definitions added after its last column.
     *
     * @param list<string> $definitions
     * @throws LogicException When the statement has no primary key line to insert before.
     */
    private static function withColumns(string $statement, array $definitions): string
    {
        $marker = "\n  PRIMARY KEY  (";
        if (1 !== substr_count($statement, $marker)) {
            throw new LogicException('The statement has no single PRIMARY KEY line.');
        }
        $columns = '';
        foreach ($definitions as $definition) {
            $columns .= "\n  {$definition},";
        }

        return str_replace($marker, $columns . $marker, $statement);
    }
}
