<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Package;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages for JSON and logs, not HTML.

use Closure;
use DateTimeImmutable;
use Quelora\Comments\Cloud\Import\ImportedPackage;
use Quelora\Comments\Cloud\Import\ImportJson as J;
use Quelora\Comments\Cloud\Import\SkippedDocument;
use Quelora\Comments\Cloud\Import\TableWriter;
use Quelora\Comments\Extensions\Gamification\Api\MemberReadsController;
use Quelora\Comments\Extensions\Gamification\Assets\AssetFolder;
use Quelora\Comments\Extensions\Gamification\Content\ContentTranslations;
use Quelora\Comments\Extensions\Gamification\Engine\Catalog;
use Quelora\Comments\Extensions\Gamification\Engine\SiteCalendar;
use Quelora\Comments\Extensions\Gamification\GamificationConfig;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\TableAccess;
use Quelora\Comments\Extensions\PackageImporter;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use RuntimeException;
use wpdb;

/**
 * The gamification part of an import from Quelora Cloud (specs/gamification.md §10.2, §10.3), one bounded step at a
 * time (PackageImporter::importStep()), after the core's collections, so the members are in:
 *
 * 1. `config`: the settings (`effects` stays the site's); `enabled` decides the switch at the end.
 * 2. `assets`: the images into the asset folder, under their own name when it is one the folder makes and is free
 *    (a round trip keeps every path), or the same file is there already; otherwise under a new name. A file that is
 *    not an accepted image is skipped and reported.
 * 3. `levels`, `rules`, `quests`, `shopitems`, then `profiles`, `inventories`, `progress`, `ledger`, a batch of
 *    documents per step, upserted by `_id`. A level or rule the site holds under another `_id` with the same
 *    threshold or action type gives way to the package's (in the package, the first one wins); a member's points row,
 *    item or quest progress the site holds under another `_id` takes the package's values. Rows of a member, item or
 *    quest that is not on the site are skipped and reported. Image paths take this site's form; a path whose image is
 *    not in the package is kept and counted.
 * 4. `finish`: for the imported members, the level from their points, the worn frame from their active frame item and
 *    this month's points from their history; the totals are not recomputed (the cloud's may disagree with its history,
 *    G7, G14), and the members whose totals differ from their history are counted in the report's notes.
 * 5. `switch`: on when the package's settings say `enabled: true` (tables and defaults where none are stored), as
 *    they were otherwise; the leaderboard cache is dropped.
 *
 * Every write is keyed (by `_id` or a unique key), so a step run again after a failure part-way changes nothing more.
 */
final class CloudPackageImport extends TableAccess
{
    /** The package's collections and folder, in the order they are read. */
    public const COLLECTIONS = [
        ConfigDocument::COLLECTION => PackageImporter::FILE,
        AssetFiles::COLLECTION => PackageImporter::DIRECTORY,
        'gamificationlevels' => PackageImporter::FILE,
        'gamificationrules' => PackageImporter::FILE,
        'gamificationquests' => PackageImporter::FILE,
        'gamificationshopitems' => PackageImporter::FILE,
        'gamificationprofiles' => PackageImporter::FILE,
        'gamificationinventories' => PackageImporter::FILE,
        'gamificationquestprogresses' => PackageImporter::FILE,
        'gamificationledgers' => PackageImporter::FILE,
    ];

    /** The phases, in order. */
    private const PHASES = [
        ConfigDocument::COLLECTION,
        AssetFiles::COLLECTION,
        'gamificationlevels',
        'gamificationrules',
        'gamificationquests',
        'gamificationshopitems',
        'gamificationprofiles',
        'gamificationinventories',
        'gamificationquestprogresses',
        'gamificationledgers',
        'finish',
        'switch',
    ];

    /** The table of each collection of documents. */
    private const TABLES = [
        'gamificationlevels' => GamificationTables::LEVELS,
        'gamificationrules' => GamificationTables::RULES,
        'gamificationquests' => GamificationTables::QUESTS,
        'gamificationshopitems' => GamificationTables::SHOP_ITEMS,
        'gamificationprofiles' => GamificationTables::PROFILES,
        'gamificationinventories' => GamificationTables::INVENTORIES,
        'gamificationquestprogresses' => GamificationTables::QUEST_PROGRESSES,
        'gamificationledgers' => GamificationTables::LEDGERS,
    ];

    /** Documents per step. */
    private const BATCH = 1000;

    /** Images per step. */
    private const IMAGES = 25;

    /** Members recomputed per step. */
    private const FINISH = 500;

    /** Members named in the note about totals that differ from the history. */
    private const SAMPLE = 20;

    /** @var Closure(): CacheService */
    private Closure $cache;

    /**
     * @param Closure(): CacheService $cache A cache service (the leaderboard and the members' profile fields).
     */
    public function __construct(
        wpdb $db,
        GamificationTables $tables,
        private GamificationConfig $config,
        private AssetFolder $assets,
        private SiteCalendar $calendar,
        private Clock $clock,
        Closure $cache
    ) {
        parent::__construct($db, $tables);
        $this->cache = $cache;
    }

    /**
     * One step; the state of the next one, or null when the import is done.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>|null
     * @throws DatabaseError
     * @throws RuntimeException When an image cannot be written (the step runs again).
     */
    public function step(ImportedPackage $package, array $state): ?array
    {
        $phase = is_string($state['phase'] ?? null) ? $state['phase'] : self::PHASES[0];
        // A collection the package does not list is passed over.
        while (isset(self::COLLECTIONS[$phase]) && null === $package->count($phase)) {
            $phase = $this->after($phase);
        }
        $state['phase'] = $phase;
        switch ($phase) {
            case ConfigDocument::COLLECTION:
                return $this->config($package, $state);
            case AssetFiles::COLLECTION:
                return $this->images($package, $state);
            case 'finish':
                return $this->finish($package, $state);
            case 'switch':
                $this->conclude($package, $state);

                return null;
            default:
                return $this->documents($package, $state, $phase);
        }
    }

    /**
     * The settings: one document.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function config(ImportedPackage $package, array $state): array
    {
        $collection = ConfigDocument::COLLECTION;
        $read = $package->lines($collection, 0, 1);
        $line = $read['lines'][0] ?? null;
        if (null !== $line) {
            try {
                $document = J::document($line);
                $currency = is_array($document['currency'] ?? null) ? $document['currency'] : [];
                $stored = $this->config->read();
                $effects = is_array($stored['effects'] ?? null) ? $stored['effects'] : ['gifRequiresItem' => false];
                $settings = [
                    '_id' => J::oid($document['_id'] ?? null, '_id'),
                    'currency' => [
                        'name' => self::label($currency['name'] ?? null, 'currency.name', 32),
                        'singularName' => self::label($currency['singularName'] ?? null, 'currency.singularName', 32),
                        'symbol' => self::label($currency['symbol'] ?? null, 'currency.symbol', 8),
                    ] + self::currencyTranslations($currency, $stored),
                    'resetStrategy' => J::enum(
                        $document['resetStrategy'] ?? null,
                        'resetStrategy',
                        ['NEVER', 'MONTHLY', 'YEARLY'],
                        'NEVER'
                    ),
                    'updated_at' => J::dateOr($document['updated_at'] ?? null, 'updated_at', $this->now()),
                    'effects' => $effects,
                ];
                $enabled = J::bool($document['enabled'] ?? null, 'enabled', false);
                $this->config->save($settings);
                $this->config->forget();
                $state['enabled'] = $enabled;
                $package->tally($collection, 1, 1, 0);
            } catch (SkippedDocument $skipped) {
                $package->skip($collection, 1, self::idOf($line), $skipped->getMessage());
                $package->tally($collection, 1, 0, 1);
            }
        }

        return $this->next($state);
    }

    /**
     * The next images into the asset folder.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     * @throws RuntimeException
     */
    private function images(ImportedPackage $package, array $state): array
    {
        $collection = AssetFiles::COLLECTION;
        $files = $package->files($collection);
        $at = (int) ($state['cursor'] ?? 0);
        /** @var array<string, string|null> $images */
        $images = is_array($state['images'] ?? null) ? $state['images'] : [];
        $stored = 0;
        $refused = 0;
        foreach (array_slice($files, $at, self::IMAGES) as $offset => $file) {
            $path = $this->storeImage($file['name'], $file['path']);
            $images[$file['name']] = $path;
            if (null === $path) {
                ++$refused;
                $package->skip($collection, $at + $offset + 1, null, "{$file['name']}: not an image the site accepts");
            } else {
                ++$stored;
            }
        }
        $package->tally($collection, $stored + $refused, $stored, $refused);
        $state['images'] = $images;
        $state['cursor'] = $at + self::IMAGES;
        if ($at + self::IMAGES < count($files)) {
            return $state;
        }

        return $this->next($state);
    }

    /**
     * Stores one image of the package; returns its path on this site, or null when it is not an accepted image.
     *
     * @throws RuntimeException
     */
    private function storeImage(string $name, string $source): ?string
    {
        $own = AssetFolder::FOLDER . '/' . $name;
        if (1 === preg_match(AssetFolder::PATH, $own)) {
            if ($this->assets->exists($own)) {
                $digest = hash_file('sha256', $source);
                if (false !== $digest && $this->assets->sha256($own) === $digest) {
                    return $own;
                }
            } else {
                $stored = $this->assets->storeAs($source, $name);
                if (null !== $stored) {
                    return $stored;
                }
            }
        }

        return $this->assets->storeCopy($source);
    }

    /**
     * A batch of documents of one collection.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    private function documents(ImportedPackage $package, array $state, string $collection): array
    {
        $read = $package->lines($collection, (int) ($state['cursor'] ?? 0), self::BATCH);
        $line = (int) ($state['line'] ?? 0);
        /** @var array<string, string|null> $images */
        $images = is_array($state['images'] ?? null) ? $state['images'] : [];
        $missing = (int) ($state['missing'] ?? 0);
        $counted = in_array($collection, ['gamificationlevels', 'gamificationshopitems'], true);
        $rows = new ImportRows(
            $this->now(),
            static function (string $path) use ($images, &$missing, $counted): string {
                $file = AssetPaths::fileOf($path);
                $local = null === $file ? null : ($images[$file] ?? null);
                if (null === $local && $counted) {
                    ++$missing;
                }

                // A path of the site's own folder stays; anything else (a remote address) is dropped (S-26).
                return $local ?? (AssetFolder::isPath($path) ? $path : '');
            },
            $this->month()
        );
        $mapped = [];
        $skipped = 0;
        foreach ($read['lines'] as $text) {
            ++$line;
            try {
                $mapped[] = ['line' => $line, 'row' => $this->rowOf($rows, $collection, J::document($text))];
            } catch (SkippedDocument $failure) {
                $package->skip($collection, $line, self::idOf($text), $failure->getMessage());
                ++$skipped;
            }
        }
        [$kept, $refused] = $this->kept($package, $collection, $mapped);
        $this->store($collection, $kept);
        $skipped += $refused;
        $package->tally($collection, count($read['lines']), count($read['lines']) - $skipped, $skipped);
        $state['missing'] = $missing;
        if (!$read['eof']) {
            $state['cursor'] = $read['next'];
            $state['line'] = $line;

            return $state;
        }

        return $this->next($state);
    }

    /**
     * The row of a document.
     *
     * @param array<string, mixed> $document
     * @return array<string, string|int|float|null>
     * @throws SkippedDocument
     */
    private function rowOf(ImportRows $rows, string $collection, array $document): array
    {
        return match ($collection) {
            'gamificationlevels' => $rows->level($document),
            'gamificationrules' => ImportRows::rule($document),
            'gamificationquests' => $rows->quest($document),
            'gamificationshopitems' => $rows->shopItem($document),
            'gamificationprofiles' => $rows->profile($document),
            'gamificationinventories' => $rows->inventory($document),
            'gamificationquestprogresses' => $rows->progress($document),
            default => $rows->ledger($document),
        };
    }

    /**
     * The rows of a batch the site can hold: a member, item or quest it names exists; in the batch, the first level of
     * a threshold, rule of an action type, points row of a member, and one row per member and item (quantities added,
     * in use if either is). The others are reported.
     *
     * @param list<array{line: int, row: array<string, string|int|float|null>}> $mapped
     * @return array{list<array<string, string|int|float|null>>, int} The rows and the number refused.
     * @throws DatabaseError
     */
    private function kept(ImportedPackage $package, string $collection, array $mapped): array
    {
        $members = $this->existing(
            null,
            array_map(static fn (array $item): string => (string) ($item['row']['profile_id'] ?? ''), $mapped)
        );
        $items = 'gamificationinventories' === $collection
            ? $this->existing(GamificationTables::SHOP_ITEMS, array_column(array_column($mapped, 'row'), 'item_id'))
            : [];
        $quests = 'gamificationquestprogresses' === $collection
            ? $this->existing(GamificationTables::QUESTS, array_column(array_column($mapped, 'row'), 'quest_id'))
            : [];
        $unique = match ($collection) {
            'gamificationlevels' => 'minPoints',
            'gamificationrules' => 'actionType',
            'gamificationprofiles' => 'profile_id',
            default => null,
        };
        $kept = [];
        $seen = [];
        $refused = 0;
        foreach ($mapped as ['line' => $line, 'row' => $row]) {
            $id = (string) $row['_id'];
            $reason = null;
            if (isset($row['profile_id']) && !isset($members[(string) $row['profile_id']])) {
                $reason = 'no such member on the site';
            } elseif ('gamificationinventories' === $collection && !isset($items[(string) $row['item_id']])) {
                $reason = 'no such shop item';
            } elseif ('gamificationquestprogresses' === $collection && !isset($quests[(string) $row['quest_id']])) {
                $reason = 'no such quest';
            } elseif (null !== $unique && isset($seen[(string) $row[$unique]])) {
                $reason = "{$unique} of an earlier document";
            }
            if (null !== $reason) {
                $package->skip($collection, $line, $id, $reason);
                ++$refused;
                continue;
            }
            if ('gamificationinventories' === $collection) {
                $pair = $row['profile_id'] . ':' . $row['item_id'];
                if (isset($seen[$pair])) {
                    // A member holds an item once (§3.10): the cloud's duplicates are merged.
                    $first = $seen[$pair];
                    $quantity = (int) $kept[$first]['quantity'] + (int) $row['quantity'];
                    $kept[$first]['quantity'] = min(2_147_483_647, $quantity);
                    $kept[$first]['isActive'] = max((int) $kept[$first]['isActive'], (int) $row['isActive']);
                    continue;
                }
                $seen[$pair] = count($kept);
            } elseif (null !== $unique) {
                $seen[(string) $row[$unique]] = count($kept);
            }
            $kept[] = $row;
        }

        return [$kept, $refused];
    }

    /**
     * The ids among these that exist: core profiles (`$base` null) or rows of an extension table.
     *
     * @param list<string|int|float|null> $ids
     * @return array<string, true>
     * @throws DatabaseError
     */
    private function existing(?string $base, array $ids): array
    {
        $ids = array_map('strval', $ids);
        $ids = array_values(array_unique(array_filter($ids, static fn (string $id): bool => '' !== $id)));
        if ([] === $ids) {
            return [];
        }
        $writer = null === $base
            ? new TableWriter($this->db, new TableRegistry($this->db->prefix))
            : $this->writer();
        $found = [];
        $table = null === $base ? TableRegistry::PROFILES : $base;
        foreach ($writer->rowsWhereIn($table, '_id', $ids, ['_id']) as $row) {
            $found[(string) $row['_id']] = true;
        }

        return $found;
    }

    /**
     * Writes a batch: a row of the site with the same threshold, action type or member under another `_id` gives way
     * first; the others are upserted (a member's item or quest progress held under another `_id` is updated in place).
     *
     * @param list<array<string, string|int|float|null>> $rows
     * @throws DatabaseError
     */
    private function store(string $collection, array $rows): void
    {
        if ([] === $rows) {
            return;
        }
        $base = self::TABLES[$collection];
        $unique = match ($collection) {
            'gamificationlevels' => 'minPoints',
            'gamificationrules' => 'actionType',
            'gamificationprofiles' => 'profile_id',
            default => null,
        };
        if (null !== $unique) {
            $this->giveWay($base, $unique, $rows);
        }
        // A document without translations keeps the site's (§3.13): the cloud has none to give.
        $expressions = array_key_exists('translations', $rows[0])
            ? ['translations' => 'COALESCE(VALUES(translations), translations)']
            : [];
        $this->writer()->upsert($base, $rows, [], $expressions);
    }

    /**
     * Deletes the site's rows that hold a unique value of the batch under another `_id`.
     *
     * @param list<array<string, string|int|float|null>> $rows
     * @throws DatabaseError
     */
    private function giveWay(string $base, string $column, array $rows): void
    {
        $table = $this->table($base);
        $wpdb = $this->db;
        foreach (array_chunk($rows, 500) as $part) {
            $values = array_map(static fn (array $row): string => (string) $row[$column], $part);
            $ids = array_map(static fn (array $row): string => (string) $row['_id'], $part);
            $this->write(
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one per value and id.
                $wpdb->prepare(
                    'DELETE FROM %i WHERE %i IN (' . implode(', ', array_fill(0, count($values), '%s')) . ') '
                    . 'AND _id NOT IN (' . implode(', ', array_fill(0, count($ids), '%s')) . ')',
                    array_merge([$table, $column], $values, $ids)
                ),
                $table,
                'make way in'
            );
        }
    }

    /**
     * Recomputes a batch of the imported members: level, worn frame, this month's points; counts the totals that
     * differ from the history.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    private function finish(ImportedPackage $package, array $state): array
    {
        $read = $package->lines('gamificationprofiles', (int) ($state['cursor'] ?? 0), self::FINISH);
        $members = [];
        foreach ($read['lines'] as $text) {
            try {
                $members[] = J::oid(J::document($text)['profile_id'] ?? null, 'profile_id');
            } catch (SkippedDocument) {
                continue;
            }
        }
        if ([] !== $members) {
            $differ = $this->recompute(array_values(array_unique($members)));
            $state['differ'] = (int) ($state['differ'] ?? 0) + count($differ);
            $sample = is_array($state['sample'] ?? null) ? $state['sample'] : [];
            $state['sample'] = array_slice(array_merge($sample, $differ), 0, self::SAMPLE);
        }
        if (!$read['eof']) {
            $state['cursor'] = $read['next'];

            return $state;
        }

        return $this->next($state);
    }

    /**
     * Sets the level, frame and monthly points of these members' rows; returns the members whose coins or points
     * differ from the sums of their history.
     *
     * @param list<string> $members Core profile ids.
     * @return list<string>
     * @throws DatabaseError
     */
    private function recompute(array $members): array
    {
        $wpdb = $this->db;
        $profiles = $this->table(GamificationTables::PROFILES);
        $ledgers = $this->table(GamificationTables::LEDGERS);
        $rows = $this->rows(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one per member.
            $wpdb->prepare(
                'SELECT _id, profile_id, walletBalance, lifetimePoints FROM %i WHERE profile_id IN ('
                . implode(', ', array_fill(0, count($members), '%s')) . ')',
                array_merge([$profiles], $members)
            ),
            $profiles
        );
        $sums = [];
        foreach (
            $this->rows(
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one per member.
                $wpdb->prepare(
                    'SELECT profile_id, SUM(amount) AS coins, SUM(xpAmount) AS points FROM %i '
                    . 'WHERE profile_id IN (' . implode(', ', array_fill(0, count($members), '%s')) . ') '
                    . 'GROUP BY profile_id',
                    array_merge([$ledgers], $members)
                ),
                $ledgers
            ) as $sum
        ) {
            $sums[(string) $sum['profile_id']] = $sum;
        }
        [$start, $end] = $this->monthBounds();
        $monthly = [];
        foreach (
            $this->rows(
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one per member.
                $wpdb->prepare(
                    'SELECT profile_id, SUM(xpAmount) AS points FROM %i WHERE profile_id IN ('
                    . implode(', ', array_fill(0, count($members), '%s')) . ') '
                    . 'AND created_at >= %s AND created_at < %s GROUP BY profile_id',
                    array_merge([$ledgers], $members, [$start, $end])
                ),
                $ledgers
            ) as $sum
        ) {
            $monthly[(string) $sum['profile_id']] = (int) $sum['points'];
        }
        $frames = $this->frames($members);
        $ladder = (new Catalog($this->db, $this->tables))->ladder();
        $month = $this->month();
        $cache = ($this->cache)();
        $differ = [];
        foreach ($rows as $row) {
            $member = (string) $row['profile_id'];
            $sum = $sums[$member] ?? ['coins' => 0, 'points' => 0];
            $coins = (int) $sum['coins'];
            if ($coins !== (int) $row['walletBalance'] || (int) $sum['points'] !== (int) $row['lifetimePoints']) {
                $differ[] = $member;
            }
            $frame = $frames[$member] ?? null;
            $this->updateRow(GamificationTables::PROFILES, (string) $row['_id'], [
                'currentLevel' => $ladder->levelFor((int) $row['lifetimePoints'])?->id,
                'monthlyPoints' => max(0, $monthly[$member] ?? 0),
                'monthly_period' => $month,
                'equippedFrame_assetUrl' => $frame[0] ?? null,
                'equippedFrame_shape' => $frame[1] ?? 'CIRCULAR',
            ]);
            $cache->bump(CacheService::profile($member));
        }

        return $differ;
    }

    /**
     * The frame each member wears: the image and shape of their active frame item, the newest when several are.
     *
     * @param list<string> $members
     * @return array<string, array{0: string|null, 1: string}>
     * @throws DatabaseError
     */
    private function frames(array $members): array
    {
        $wpdb = $this->db;
        $inventories = $this->table(GamificationTables::INVENTORIES);
        $rows = $this->rows(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one per member.
            $wpdb->prepare(
                'SELECT i.profile_id, s.metadata FROM %i i INNER JOIN %i s ON s._id = i.item_id '
                . 'WHERE i.profile_id IN (' . implode(', ', array_fill(0, count($members), '%s')) . ') '
                . 'AND i.isActive = 1 AND s.effectType = %s '
                . 'ORDER BY i.created_at, i._id',
                array_merge([$inventories, $this->table(GamificationTables::SHOP_ITEMS)], $members, ['PROFILE_FRAME'])
            ),
            $inventories
        );
        $frames = [];
        foreach ($rows as $row) {
            $metadata = json_decode((string) $row['metadata'], true);
            $metadata = is_array($metadata) ? $metadata : [];
            $frames[(string) $row['profile_id']] = [
                AssetFolder::isPath($metadata['assetUrl'] ?? null) ? $metadata['assetUrl'] : null,
                'SQUARED' === ($metadata['shape'] ?? null) ? 'SQUARED' : 'CIRCULAR',
            ];
        }

        return $frames;
    }

    /**
     * The end of the import: the notes, the switch, the leaderboard.
     *
     * @param array<string, mixed> $state
     */
    private function conclude(ImportedPackage $package, array $state): void
    {
        $missing = (int) ($state['missing'] ?? 0);
        if ($missing > 0) {
            $package->note(sprintf(
                'Gamification: %d image paths of levels or shop items name an image that is not in the package; '
                . 'they were left out unless the site has the image, and those images will not show.',
                $missing
            ));
        }
        $differ = (int) ($state['differ'] ?? 0);
        if ($differ > 0) {
            $sample = is_array($state['sample'] ?? null) ? $state['sample'] : [];
            $package->note(sprintf(
                'Gamification: the coins or points of %1$d members differ from the sum of their history; their '
                . 'balances were kept as the cloud had them. Members (profile ids): %2$s',
                $differ,
                implode(', ', array_map('strval', $sample))
            ));
        }
        if (true === ($state['enabled'] ?? null)) {
            $package->turnOn();
        }
        ($this->cache)()->bump(MemberReadsController::LEADERBOARD_TAG);
    }

    /**
     * The state of the phase after the current one.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function next(array $state): array
    {
        $state['phase'] = $this->after((string) $state['phase']);
        $state['cursor'] = 0;
        $state['line'] = 0;

        return $state;
    }

    private function after(string $phase): string
    {
        $at = array_search($phase, self::PHASES, true);

        return self::PHASES[false === $at ? count(self::PHASES) - 1 : min(count(self::PHASES) - 1, $at + 1)];
    }

    /**
     * The writes of the extension's tables.
     */
    private function writer(): TableWriter
    {
        $tables = $this->tables;

        return new TableWriter(
            $this->db,
            new TableRegistry($this->db->prefix),
            static fn (string $base): string => $tables->name($base)
        );
    }

    /**
     * The currency's `translations` after an import (§3.13): the package's when it has them, else the site's.
     *
     * @param array<string, mixed> $currency The package's currency.
     * @param array<string, mixed> $stored   The site's settings.
     * @return array<string, array<string, array<string, string>>> `['translations' => …]`, or nothing.
     */
    private static function currencyTranslations(array $currency, array $stored): array
    {
        $kept = is_array($stored['currency'] ?? null) ? ($stored['currency']['translations'] ?? null) : null;
        $translations = ContentTranslations::read(
            ContentTranslations::CURRENCY,
            array_key_exists('translations', $currency) ? $currency['translations'] : $kept
        );

        return [] === $translations ? [] : ['translations' => $translations];
    }

    /**
     * A currency name or symbol: 1 to `$max` UTF-16 units.
     *
     * @throws SkippedDocument
     */
    private static function label(mixed $value, string $field, int $max): string
    {
        $text = J::text($value, $field);
        $units = intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
        if ('' === trim($text) || $units > $max) {
            throw new SkippedDocument($field, "not 1 to {$max} characters");
        }

        return $text;
    }

    /**
     * The `_id` of a document's line, when it can be read.
     */
    private static function idOf(string $line): ?string
    {
        try {
            return J::oid(J::document($line)['_id'] ?? null, '_id');
        } catch (SkippedDocument) {
            return null;
        }
    }

    private function now(): string
    {
        return SqlDateTime::fromMilliseconds($this->clock->milliseconds());
    }

    private function month(): string
    {
        return $this->calendar->month($this->now());
    }

    /**
     * The instants the site's current month spans, `[start, end)` in stored form.
     *
     * @return array{string, string}
     */
    private function monthBounds(): array
    {
        $month = $this->month();
        $next = (new DateTimeImmutable($month . '-01'))->modify('+1 month')->format('Y-m-d');

        return [$this->calendar->bounds($month . '-01')[0], $this->calendar->bounds($next)[0]];
    }
}
