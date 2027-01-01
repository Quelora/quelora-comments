<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

use Quelora\Comments\Infrastructure\Database\Data\DropModerationApiKey;
use Quelora\Comments\Infrastructure\Database\Data\DropPerspective;
use Quelora\Comments\Infrastructure\Database\Schema\AddCommentHiddenBy;
use Quelora\Comments\Infrastructure\Database\Schema\AddCommentToxicityScores;
use Quelora\Comments\Infrastructure\Database\Schema\AddCounterIndexes;
use Quelora\Comments\Infrastructure\Database\Schema\AddJobStartedAt;
use Quelora\Comments\Infrastructure\Database\Schema\AddStatsIndexes;
use Quelora\Comments\Infrastructure\Database\Schema\CreateCommentAudios;
use Quelora\Comments\Infrastructure\Database\Schema\CreateCommentImports;
use Quelora\Comments\Infrastructure\Database\Schema\CreateCommentTranslates;
use Quelora\Comments\Infrastructure\Database\Schema\CreateFollowerTables;
use Quelora\Comments\Infrastructure\Database\Schema\CreatePushSubscriptions;
use Quelora\Comments\Infrastructure\Database\Schema\CreateRateEvents;
use Quelora\Comments\Infrastructure\Database\Schema\CreateTablesV1;
use Quelora\Comments\Infrastructure\Database\Schema\CreateUsageTable;
use Quelora\Comments\Infrastructure\Database\Schema\SchemaInstaller;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use wpdb;

/**
 * The list of migrations the plugin ships.
 *
 * Append new migrations with the next version number; never renumber or remove a released one.
 */
final class Migrations
{
    /**
     * Every migration, in version order.
     *
     * @param wpdb             $db      Database access handed to the migrations that need it.
     * @param OptionStore|null $options The site's options, for the migrations of stored data; WordPress's when null.
     * @return list<Migration>
     */
    public static function all(wpdb $db, ?OptionStore $options = null): array
    {
        $tables = new TableRegistry($db->prefix);
        $installer = new SchemaInstaller($db, $tables);

        return [
            new CreateTablesV1($installer),
            new AddCommentHiddenBy($db, $tables),
            new AddStatsIndexes($db, $tables),
            new AddJobStartedAt($db, $tables),
            new AddCommentToxicityScores($db, $tables),
            new CreateCommentTranslates($installer),
            new CreateCommentImports($installer),
            new CreateRateEvents($installer),
            new CreateFollowerTables($installer),
            new CreateUsageTable($installer),
            new CreatePushSubscriptions($installer, $db, $tables),
            new AddCounterIndexes($db, $tables),
            new CreateCommentAudios($installer),
            new DropModerationApiKey($options ?? new WordPressOptionStore()),
            new DropPerspective($options ?? new WordPressOptionStore()),
        ];
    }
}
