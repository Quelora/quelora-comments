<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

use Quelora\Comments\Extensions\Gamification\Content\DefaultTranslations;
use Quelora\Comments\Extensions\Gamification\GamificationConfig;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\Schema\AddTranslations;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_UnitTestCase;

/**
 * The gamification migration 3 on tables from before task 7.10 (specs/gamification.md §3.13): the `translations`
 * column is added where it is missing, and default levels get the shipped translations.
 *
 * `ALTER TABLE` commits the suite's transaction, so the test writes nothing before it but rows of temporary tables
 * of its own prefix, which it drops; the settings are not written (no currency to translate). The tables are utf8mb4
 * like the plugin's (DB_CHARSET): the server's default is latin1 on MySQL 5.7 and MariaDB 10.3, where the translated
 * names would come back as question marks.
 */
final class GamificationTranslationsMigrationTest extends WP_UnitTestCase
{
    public function test_the_column_is_added_where_it_is_missing(): void
    {
        global $wpdb;
        $tables = new GamificationTables($wpdb->prefix . 'qlc710_');
        $levels = $tables->name(GamificationTables::LEVELS);
        $quests = $tables->name(GamificationTables::QUESTS);
        $items = $tables->name(GamificationTables::SHOP_ITEMS);
        try {
            $wpdb->query($wpdb->prepare(
                'CREATE TEMPORARY TABLE %i (_id char(24) NOT NULL, name varchar(64) NOT NULL, PRIMARY KEY (_id))'
                . ' DEFAULT CHARACTER SET utf8mb4',
                $levels
            ));
            $wpdb->query($wpdb->prepare(
                'CREATE TEMPORARY TABLE %i (_id char(24) NOT NULL, translations longtext NULL, PRIMARY KEY (_id))'
                . ' DEFAULT CHARACTER SET utf8mb4',
                $quests
            ));
            $wpdb->query($wpdb->prepare(
                'CREATE TEMPORARY TABLE %i (_id char(24) NOT NULL) DEFAULT CHARACTER SET utf8mb4',
                $items
            ));
            $wpdb->insert($levels, ['_id' => '6a0000000000000000007101', 'name' => 'Novice']);
            $wpdb->insert($levels, ['_id' => '6a0000000000000000007102', 'name' => 'Rookie']);
            $this->assertNull(get_option(GamificationConfig::OPTION, null));

            $migration = new AddTranslations(
                $wpdb,
                new GamificationConfig(new WordPressOptionStore()),
                static fn (): string => 'fr',
                $tables
            );
            $migration->up();
            $migration->up();

            foreach ([$levels, $quests, $items] as $table) {
                $this->assertCount(1, $wpdb->get_results(
                    $wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, 'translations')
                ), $table);
            }
            $rows = $wpdb->get_results($wpdb->prepare('SELECT name, translations FROM %i ORDER BY _id', $levels));
            $this->assertIsArray($rows);
            $this->assertSame('Novice', $rows[0]->name);
            $this->assertSame(
                DefaultTranslations::level(0, 'Novice', 'fr'),
                json_decode((string) $rows[0]->translations, true)
            );
            $this->assertNull($rows[1]->translations, 'Not a default name.');
            $this->assertNull(get_option(GamificationConfig::OPTION, null));
        } finally {
            foreach ([$levels, $quests, $items] as $table) {
                $wpdb->query($wpdb->prepare('DROP TEMPORARY TABLE IF EXISTS %i', $table));
            }
        }
    }
}
