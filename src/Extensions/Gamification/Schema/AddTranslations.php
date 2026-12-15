<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Schema;

use Closure;
use Quelora\Comments\Extensions\Gamification\Content\ContentTranslations;
use Quelora\Comments\Extensions\Gamification\Content\DefaultTranslations;
use Quelora\Comments\Extensions\Gamification\GamificationConfig;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Migration;
use Quelora\Comments\Infrastructure\Database\Repository\SearchText;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a migration of the extension's own tables.

/**
 * The gamification extension's migration 3 (task 7.10, specs/gamification.md §3.13, decision D138): the
 * `translations` column of levels, quests and shop items, and the translations of the defaults a site already has.
 *
 * - The column (`longtext NULL`) is added to each table that lacks it; tables created since this migration exist
 *   already have it (CreateGamificationTables). An `ALTER TABLE` commits any open transaction, so it runs only where
 *   the column is missing.
 * - Default levels still named as the plugin wrote them in English (`Novice` … `Oracle`) and without translations
 *   get the twelve languages' names the defaults now ship with, as does the currency while it is still `Coins` /
 *   `Coin` without translations. Texts an administrator changed are left alone.
 *
 * Safe to run again: nothing is added twice and only rows without translations are filled.
 */
final class AddTranslations implements Migration
{
    /** The tables that get the column. */
    public const TABLES = [GamificationTables::LEVELS, GamificationTables::QUESTS, GamificationTables::SHOP_ITEMS];

    /** @var Closure(): string */
    private Closure $siteLanguage;

    private GamificationTables $tables;

    /**
     * @param wpdb                    $db           Database access.
     * @param GamificationConfig      $config       The settings, for the currency's translations.
     * @param Closure(): string       $siteLanguage The site's widget language.
     * @param GamificationTables|null $tables       The table names; null for the site prefix's.
     */
    public function __construct(
        private wpdb $db,
        private GamificationConfig $config,
        Closure $siteLanguage,
        ?GamificationTables $tables = null
    ) {
        $this->siteLanguage = $siteLanguage;
        $this->tables = $tables ?? new GamificationTables($db->prefix);
    }

    public function version(): int
    {
        return 3;
    }

    /**
     * @throws DatabaseError When a statement fails.
     */
    public function up(): void
    {
        foreach (self::TABLES as $base) {
            $this->addColumn($this->tables->name($base));
        }
        $this->translateDefaultLevels($this->tables->name(GamificationTables::LEVELS));
        $this->translateDefaultCurrency();
    }

    /**
     * @throws DatabaseError
     */
    private function addColumn(string $table): void
    {
        $wpdb = $this->db;
        $found = $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, 'translations'));
        $this->failOn(is_array($found), 'Reading the columns of ' . $table . ' failed');
        if (is_array($found) && [] !== $found) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the migration's purpose.
        $added = $wpdb->query($wpdb->prepare('ALTER TABLE %i ADD COLUMN translations longtext NULL', $table));
        $this->failOn($added, 'Adding the translations of ' . $table . ' failed');
    }

    /**
     * Gives the default levels the site still has, untranslated and with their English names, the shipped
     * translations.
     *
     * @throws DatabaseError
     */
    private function translateDefaultLevels(string $table): void
    {
        $english = array_column(DefaultTranslations::LEVELS, 'en');
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT _id, name FROM %i WHERE translations IS NULL AND name IN ('
                . implode(', ', array_fill(0, count($english), '%s')) . ') LIMIT %d',
                array_merge([$table], $english, [count($english) * 10])
            ),
            ARRAY_A
        );
        $this->failOn(is_array($rows), 'Reading the default levels failed');
        foreach (is_array($rows) ? $rows : [] as $row) {
            $order = array_search((string) $row['name'], $english, true);
            if (false === $order) {
                continue;
            }
            $translations = DefaultTranslations::level((int) $order, (string) $row['name'], ($this->siteLanguage)());
            $written = $wpdb->query($wpdb->prepare(
                // Hex-encoded: wpdb refuses non-ASCII text in a plain query on a table with ASCII columns.
                'UPDATE %i SET translations = CONVERT(UNHEX(%s) USING utf8mb4) WHERE _id = %s AND translations IS NULL',
                $table,
                SearchText::hex((string) ContentTranslations::encode($translations)),
                (string) $row['_id']
            ));
            $this->failOn($written, 'Translating the default levels failed');
        }
    }

    /**
     * Gives the default currency, untranslated, the shipped translations.
     */
    private function translateDefaultCurrency(): void
    {
        $settings = $this->config->read();
        $currency = $settings['currency'] ?? null;
        $english = DefaultTranslations::CURRENCY['en'];
        if (
            !is_array($currency) || isset($currency['translations'])
            || $english['name'] !== ($currency['name'] ?? null)
            || $english['singularName'] !== ($currency['singularName'] ?? null)
        ) {
            return;
        }
        $currency['translations'] = DefaultTranslations::currency($english['name'], ($this->siteLanguage)());
        $settings['currency'] = $currency;
        $this->config->save($settings);
    }

    /**
     * @throws DatabaseError When the statement failed.
     */
    private function failOn(int|bool|null $result, string $what): void
    {
        if (false === $result || '' !== $this->db->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; logged.
            throw new DatabaseError(sprintf('%1$s: %2$s', $what, $this->db->last_error));
        }
    }
}
// phpcs:enable
