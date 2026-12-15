<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

use Quelora\Comments\Cloud\Export\FileDigests;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Extensions\ExtensionRegistry;
use Quelora\Comments\Extensions\Gamification\Assets\AssetFolder;
use Quelora\Comments\Extensions\Gamification\GamificationConfig;
use Quelora\Comments\Extensions\Gamification\GamificationExtension;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Integration\Cloud\Export\ExportSeed;
use Quelora\Comments\Tests\Integration\Cloud\Import\ImportTestCase;

/**
 * The gamification part of the migration package (specs/gamification.md §10.2, §10.3) through the loaded plugin: a
 * site with gamification on is exported (its collections and the images they name, in a folder of the package), its
 * data and images are removed and the extension turned off, and the package comes back through the import of stage
 * 5.8: balances, history, items (the worn frame among them), levels, rules, quests, shop items, settings and images
 * are as they were, the extension is on again, and a second import changes nothing. A folder that does not match the
 * manifest refuses the package.
 */
final class GamificationPackageTest extends ImportTestCase
{
    private const MEMBER = ExportSeed::PROFILE_FULL;

    private const LEVEL = '6a0000000000000000001a01';

    private const QUEST = '6a0000000000000000001b01';

    private const FRAME = '6a0000000000000000001c01';

    private const POINTS = '6a0000000000000000001d01';

    private const INVENTORY = '6a0000000000000000001e01';

    private const PROGRESS = '6a0000000000000000001f01';

    /** The collections of the extension, in the package. */
    private const COLLECTIONS = [
        'gamificationconfigs',
        'gamificationprofiles',
        'gamificationlevels',
        'gamificationrules',
        'gamificationledgers',
        'gamificationquests',
        'gamificationquestprogresses',
        'gamificationshopitems',
        'gamificationinventories',
    ];

    /** The extension's tables but the event queue. */
    private const BASES = [
        GamificationTables::PROFILES,
        GamificationTables::LEVELS,
        GamificationTables::RULES,
        GamificationTables::LEDGERS,
        GamificationTables::QUESTS,
        GamificationTables::QUEST_PROGRESSES,
        GamificationTables::SHOP_ITEMS,
        GamificationTables::INVENTORIES,
    ];

    private ExtensionRegistry $registry;

    private AssetFolder $assets;

    private string $framePath = '';

    private string $levelPath = '';

    private string $unusedPath = '';

    public function set_up(): void
    {
        parent::set_up();
        $this->assets = AssetFolder::ofUploads();
        $this->assets->removeAll();
        $this->registry = $this->registry();
        $this->registry->enable(GamificationExtension::ID);
        self::reloadPlugin();
        self::bootExtensions();
    }

    /**
     * Registers the points of the extensions that are on with the reloaded plugin, as its `plugins_loaded` callback
     * does in a request (that action ran before the test).
     */
    private static function bootExtensions(): void
    {
        global $wp_filter;
        foreach ($wp_filter['plugins_loaded']->callbacks as $callbacks) {
            foreach ($callbacks as $callback) {
                $function = $callback['function'];
                if (is_array($function) && $function[0] instanceof Plugin && 'bootExtensions' === $function[1]) {
                    $function[0]->bootExtensions();
                }
            }
        }
    }

    /**
     * The extensions' registry Plugin builds, reading the switches anew.
     */
    private function registry(): ExtensionRegistry
    {
        global $wpdb;

        return Plugin::extensions(
            $wpdb,
            new WordPressOptionStore(),
            new ExtensionPoints(static function (string $line): void {
            })
        );
    }

    public function tear_down(): void
    {
        $this->assets->removeAll();
        parent::tear_down();
    }

    public function test_the_gamification_data_and_its_images_survive_a_round_trip(): void
    {
        global $wpdb;
        ExportSeed::insert($wpdb);
        $this->seed();
        $before = self::gamification();
        $config = get_option(GamificationConfig::OPTION);
        $images = $this->images();
        // The image nothing names is not shipped, so it does not come back.
        unset($images[$this->unusedPath]);
        $this->assertCount(2, $images);

        // Exported: the collections, and the images they name in a folder of their own.
        $state = $this->exportAll();
        $this->assertSame('done', $state['status'], (string) wp_json_encode($state));
        $files = self::packageFiles(self::packagePath());
        $manifest = json_decode($files['manifest.json'], true);
        $this->assertIsArray($manifest);
        foreach (self::COLLECTIONS as $collection) {
            $this->assertArrayHasKey($collection, $manifest['collections'], $collection);
        }
        $folder = $manifest['collections']['gamificationassets'];
        $shipped = [basename($this->framePath), basename($this->levelPath)];
        sort($shipped);
        $this->assertSame('gamification/assets/', $folder['dir']);
        $this->assertSame(2, $folder['count'], 'Only the images the data names.');
        $this->assertSame(FileDigests::of(array_map(
            fn (string $name): string => hash('sha256', $files['gamification/assets/' . $name]),
            $shipped
        )), $folder['sha256']);
        $this->assertArrayNotHasKey('gamification/assets/' . basename($this->unusedPath), $files);
        $this->assertStringContainsString(
            '"assetUrl":"/assets/gamification/' . self::siteCid() . '/' . basename($this->framePath) . '"',
            $files['gamificationshopitems.jsonl']
        );
        $this->assertStringContainsString('"enabled":true', $files['gamificationconfigs.jsonl']);

        // Removed: the community, the extension's rows, settings and images; the extension is off.
        self::emptyCommunity();
        $this->emptyGamification();
        delete_option(GamificationConfig::OPTION);
        $this->assets->removeAll();
        $this->registry->disable(GamificationExtension::ID);
        self::reloadPlugin();
        $package = $this->asCloudPackage($files);

        // Imported: everything is back, and the extension is on.
        $ready = $this->checked($package);
        $this->assertSame('ready', $ready['status'], (string) wp_json_encode($ready));
        $this->assertSame([], $ready['notImported']);
        $this->assertSame(2, $ready['package']['collections']['gamificationassets']);
        $done = $this->confirmed(['users' => 'unlinked']);
        $this->assertSame('done', $done['status'], (string) wp_json_encode($done));
        $report = $done['report'];
        $this->assertSame([], $report['skipped'] ?? [], (string) wp_json_encode($report));
        $this->assertSame([], $report['notes'] ?? []);
        $this->assertSame(
            ['read' => 2, 'imported' => 2, 'skipped' => 0],
            $report['collections']['gamificationassets']
        );
        $this->assertSame(
            ['read' => 1, 'imported' => 1, 'skipped' => 0],
            $report['collections']['gamificationprofiles']
        );
        $this->assertSame($before, self::gamification());
        $this->assertSame($config, get_option(GamificationConfig::OPTION));
        $this->assertSame($images, $this->images());
        $this->assertTrue($this->registry()->isEnabled(GamificationExtension::ID), 'The package turns it on.');

        // Twice is once: the same rows, the same images (no copy under another name).
        $this->imported($package);
        $this->assertSame($before, self::gamification());
        $this->assertSame($images, $this->images());
    }

    public function test_a_package_without_translations_keeps_the_sites(): void
    {
        global $wpdb;
        ExportSeed::insert($wpdb);
        $this->seed();
        $this->assertSame('done', $this->exportAll()['status']);
        $files = self::packageFiles(self::packagePath());
        $this->assertStringContainsString(
            '"translations":{"ja":{"name":"金の枠"}}',
            $files['gamificationshopitems.jsonl'],
            'The export carries them (additive, §10).'
        );
        $this->assertStringContainsString('"translations":{"ar":', $files['gamificationconfigs.jsonl']);
        $before = self::gamification();
        $config = get_option(GamificationConfig::OPTION);

        // As the cloud sends it: no translations, and a quest the site does not have.
        $manifest = json_decode($files['manifest.json'], true);
        $collections = ['gamificationlevels', 'gamificationquests', 'gamificationshopitems', 'gamificationconfigs'];
        foreach ($collections as $name) {
            $lines = [];
            foreach (array_filter(explode("\n", $files[$name . '.jsonl'])) as $line) {
                $document = json_decode($line, true);
                unset($document['translations'], $document['currency']['translations']);
                $lines[] = (string) wp_json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if ('gamificationquests' === $name) {
                    $document['_id'] = '6a0000000000000000003a09';
                    $document['title'] = 'Like three';
                    $lines[] = (string) wp_json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
            }
            $files[$name . '.jsonl'] = implode("\n", $lines) . "\n";
            $manifest['collections'][$name]['count'] = count($lines);
            $manifest['collections'][$name]['sha256'] = hash('sha256', $files[$name . '.jsonl']);
        }
        $files['manifest.json'] = (string) wp_json_encode($manifest);
        $this->assertStringNotContainsString('translations', $files['gamificationquests.jsonl']);

        $done = $this->imported($this->asCloudPackage($files));

        $this->assertSame('done', $done['status'], (string) wp_json_encode($done));
        $after = self::gamification();
        $byId = static fn (array $rows): array => array_column($rows, 'translations', '_id');
        foreach ([GamificationTables::LEVELS, GamificationTables::SHOP_ITEMS] as $base) {
            $this->assertSame($byId($before[$base]), $byId($after[$base]), $base);
        }
        $quests = $byId($after[GamificationTables::QUESTS]);
        $this->assertSame('{"he":{"title":"הגב פעמיים"}}', $quests[self::QUEST]);
        $this->assertNull($quests['6a0000000000000000003a09'], 'A new quest without translations has none.');
        $stored = get_option(GamificationConfig::OPTION);
        $this->assertSame($config['currency']['translations'], $stored['currency']['translations']);
    }

    public function test_a_folder_that_does_not_match_the_manifest_is_refused(): void
    {
        global $wpdb;
        ExportSeed::insert($wpdb);
        $this->seed();
        $this->assertSame('done', $this->exportAll()['status']);
        $files = self::packageFiles(self::packagePath());

        $tampered = $files;
        $tampered['gamification/assets/' . basename($this->framePath)] .= "\x00";
        $refused = $this->checked($this->asCloudPackage($tampered));
        $this->assertSame('refused', $refused['status']);
        $this->assertSame('checksum', $refused['problem']['code']);

        $manifest = json_decode($files['manifest.json'], true);
        $manifest['collections']['gamificationassets']['count'] = 3;
        $miscounted = $files;
        $miscounted['manifest.json'] = (string) wp_json_encode($manifest);
        $this->assertSame('count', $this->checked($this->asCloudPackage($miscounted))['problem']['code']);
    }

    public function test_rows_of_members_and_items_the_site_lacks_are_reported(): void
    {
        global $wpdb;
        ExportSeed::insert($wpdb);
        $this->seed();
        $this->assertSame('done', $this->exportAll()['status']);
        $files = self::packageFiles(self::packagePath());
        $this->emptyGamification();

        // The member's points row names a member the package does not bring.
        $files['profiles.jsonl'] = implode("\n", array_filter(
            explode("\n", $files['profiles.jsonl']),
            static fn (string $line): bool => '' !== $line && !str_contains($line, self::MEMBER)
        )) . "\n";
        self::emptyCommunity();
        $manifest = json_decode($files['manifest.json'], true);
        $manifest['collections']['profiles']['count'] = 1;
        $manifest['collections']['profiles']['sha256'] = hash('sha256', $files['profiles.jsonl']);
        $files['manifest.json'] = (string) wp_json_encode($manifest);

        $done = $this->imported($this->asCloudPackage($files));

        $report = $done['report'];
        $this->assertSame(
            ['read' => 1, 'imported' => 0, 'skipped' => 1],
            $report['collections']['gamificationprofiles']
        );
        $reasons = array_column(
            array_filter(
                $report['skipped'],
                static fn (array $entry): bool => 'gamificationprofiles' === $entry['collection']
            ),
            'reason'
        );
        $this->assertSame(['no such member on the site'], array_values($reasons));
        $this->assertSame(0, self::rowCount(GamificationTables::PROFILES));
        $this->assertGreaterThan(0, self::rowCount(GamificationTables::LEVELS), 'The catalog is imported.');
    }

    public function test_remote_image_addresses_of_a_package_are_dropped(): void
    {
        global $wpdb;
        ExportSeed::insert($wpdb);
        $this->seed();
        $this->assertSame('done', $this->exportAll()['status']);
        $files = self::packageFiles(self::packagePath());
        $this->emptyGamification();

        // A package whose level and frame item name images on another host (security review S-26).
        $remote = static fn (string $jsonl, string $key): string => (string) preg_replace(
            '#"' . $key . '":"[^"]*"#',
            '"' . $key . '":"https:\\/\\/tracker.example\\/pixel.png"',
            $jsonl
        );
        $files['gamificationlevels.jsonl'] = $remote($files['gamificationlevels.jsonl'], 'avatarFrameUrl');
        $files['gamificationshopitems.jsonl'] = $remote($files['gamificationshopitems.jsonl'], 'assetUrl');
        $this->assertStringContainsString('tracker.example', $files['gamificationlevels.jsonl']);
        $this->assertStringContainsString('tracker.example', $files['gamificationshopitems.jsonl']);
        $manifest = json_decode($files['manifest.json'], true);
        foreach (['gamificationlevels', 'gamificationshopitems'] as $collection) {
            $manifest['collections'][$collection]['sha256'] = hash('sha256', $files[$collection . '.jsonl']);
        }
        $files['manifest.json'] = (string) wp_json_encode($manifest);
        self::emptyCommunity();

        $done = $this->imported($this->asCloudPackage($files));

        $this->assertSame('done', $done['status'], (string) wp_json_encode($done));
        $tables = new GamificationTables($wpdb->prefix);
        $level = $wpdb->get_var($wpdb->prepare(
            'SELECT avatarFrameUrl FROM %i WHERE _id = %s',
            $tables->name(GamificationTables::LEVELS),
            self::LEVEL
        ));
        $this->assertNull($level, 'A level frame from another host is dropped.');
        $metadata = json_decode((string) $wpdb->get_var($wpdb->prepare(
            'SELECT metadata FROM %i WHERE _id = %s',
            $tables->name(GamificationTables::SHOP_ITEMS),
            self::FRAME
        )), true);
        $this->assertSame(['shape' => 'SQUARED'], $metadata, 'A frame image from another host is dropped.');
        $this->assertStringNotContainsString(
            'tracker.example',
            (string) wp_json_encode(self::gamification()),
            'No imported row names the remote host.'
        );
    }

    /**
     * Gamification data of the seeded member: a level with an image, a quest, a frame item with an image, points,
     * a worn frame, quest progress and the history that adds up to the balances; an image nothing names.
     */
    private function seed(): void
    {
        global $wpdb;
        $this->framePath = $this->image();
        $this->levelPath = $this->image();
        $this->unusedPath = $this->image();
        $now = gmdate('Y-m-d H:i:s') . '.000';
        $month = gmdate('Y-m');
        $insert = static function (string $base, array $row) use ($wpdb): void {
            $table = (new GamificationTables($wpdb->prefix))->name($base);
            self::assertNotFalse($wpdb->insert($table, $row), (string) $wpdb->last_error);
        };
        $insert(GamificationTables::LEVELS, [
            '_id' => self::LEVEL,
            'name' => 'Légende',
            'description' => 'The top of the ladder',
            'minPoints' => 50,
            'avatarFrameUrl' => $this->levelPath,
            'sort_order' => 9,
            'perks' => '["Gold name"]',
            'created_at' => $now,
            'translations' => '{"es":{"name":"Leyenda","description":"La cima de la escalera"}}',
        ]);
        $insert(GamificationTables::QUESTS, [
            '_id' => self::QUEST,
            'title' => 'Comment twice',
            'icon' => 'star',
            'frequency' => 'DAILY',
            'active' => 1,
            'criteria_actionType' => 'COMMENT_CREATED',
            'criteria_targetCount' => 2,
            'criteria_metadataFilter' => '{}',
            'rewards_xp' => 30,
            'rewards_coins' => 10,
            'sort_order' => 0,
            'created_at' => $now,
            'translations' => '{"he":{"title":"הגב פעמיים"}}',
        ]);
        $insert(GamificationTables::SHOP_ITEMS, [
            '_id' => self::FRAME,
            'name' => 'Gold frame',
            'description' => 'Shines',
            'priceCoins' => 10,
            'type' => 'PERMANENT',
            'effectType' => 'PROFILE_FRAME',
            'metadata' => (string) wp_json_encode(
                ['assetUrl' => $this->framePath, 'shape' => 'SQUARED'],
                JSON_UNESCAPED_SLASHES
            ),
            'category' => 'COSMETIC',
            'active' => 1,
            'sort_order' => 1,
            'created_at' => $now,
            'translations' => '{"ja":{"name":"金の枠"}}',
        ]);
        $insert(GamificationTables::PROFILES, [
            '_id' => self::POINTS,
            'profile_id' => self::MEMBER,
            'walletBalance' => 40,
            'lifetimePoints' => 60,
            'monthlyPoints' => 60,
            'monthly_period' => $month,
            'currentLevel' => self::LEVEL,
            'equippedFrame_assetUrl' => $this->framePath,
            'equippedFrame_shape' => 'SQUARED',
            'streaks_current' => 3,
            'streaks_longest' => 5,
            'streaks_lastActionDate' => gmdate('Y-m-d'),
            'streaks_lastClaimDate' => null,
            'streaks_freezeInventory' => 1,
            'milestones' => '{}',
            'updated_at' => $now,
        ]);
        $insert(GamificationTables::INVENTORIES, [
            '_id' => self::INVENTORY,
            'profile_id' => self::MEMBER,
            'item_id' => self::FRAME,
            'quantity' => 1,
            'isActive' => 1,
            'metadata' => '{}',
            'expiresAt' => null,
            'created_at' => $now,
        ]);
        $insert(GamificationTables::QUEST_PROGRESSES, [
            '_id' => self::PROGRESS,
            'profile_id' => self::MEMBER,
            'quest_id' => self::QUEST,
            'periodId' => gmdate('Y-m-d'),
            'currentCount' => 1,
            'targetCount' => 2,
            'status' => 'IN_PROGRESS',
            'isClaimed' => 0,
            'claimedAt' => null,
            'updated_at' => $now,
        ]);
        foreach (
            [
                ['6a0000000000000000002a01', 50, 60, 'EARN', 'COMMENT_CREATED', null, 'A comment'],
                ['6a0000000000000000002a02', -10, 0, 'SPEND', 'SHOP', self::FRAME, 'Gold frame'],
            ] as [$id, $amount, $xp, $type, $source, $reference, $description]
        ) {
            $insert(GamificationTables::LEDGERS, [
                '_id' => $id,
                'profile_id' => self::MEMBER,
                'amount' => $amount,
                'xpAmount' => $xp,
                'type' => $type,
                'source' => $source,
                'reference_id' => $reference,
                'description' => $description,
                'created_at' => $now,
            ]);
        }
    }

    /**
     * A new image in the asset folder; its path.
     */
    private function image(): string
    {
        $file = (string) wp_tempnam('quelora-gamification-image');
        $this->temporary[] = $file;
        $image = imagecreatetruecolor(2, 2);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, random_int(0, 255), random_int(0, 255), 7));
        imagepng($image, $file);
        $path = $this->assets->storeCopy($file);
        $this->assertNotNull($path);

        return $path;
    }

    /**
     * The stored images, by path, with their SHA-256.
     *
     * @return array<string, string|null>
     */
    private function images(): array
    {
        $images = [];
        foreach (array_keys($this->assets->files()) as $path) {
            $images[$path] = $this->assets->sha256($path);
        }
        ksort($images);

        return $images;
    }

    /**
     * Every row of the extension's tables but the event queue, by table, in `_id` order.
     *
     * @return array<string, list<array<string, string|null>>>
     */
    private static function gamification(): array
    {
        global $wpdb;
        $tables = new GamificationTables($wpdb->prefix);
        $rows = [];
        foreach (self::BASES as $base) {
            $found = $wpdb->get_results(
                $wpdb->prepare('SELECT * FROM %i ORDER BY _id', $tables->name($base)),
                ARRAY_A
            );
            $rows[$base] = is_array($found) ? array_values($found) : [];
        }

        return $rows;
    }

    private function emptyGamification(): void
    {
        global $wpdb;
        $tables = new GamificationTables($wpdb->prefix);
        foreach (self::BASES as $base) {
            $wpdb->query($wpdb->prepare('DELETE FROM %i', $tables->name($base)));
        }
    }

    private static function rowCount(string $base): int
    {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i', (new GamificationTables($wpdb->prefix))->name($base))
        );
    }

    /**
     * The package the export made, as Quelora Cloud would send it back: the same files, its manifest saying so.
     *
     * @param array<string, string> $files The export's entries, manifest included.
     */
    private function asCloudPackage(array $files): string
    {
        $manifest = json_decode($files['manifest.json'], true);
        $this->assertIsArray($manifest);
        $manifest['direction'] = 'cloud-to-self-hosted';
        $manifest['generator'] = ['name' => 'quelora-cloud', 'version' => 'test'];
        $files['manifest.json'] = (string) wp_json_encode($manifest);

        return $this->zip($files);
    }
}
