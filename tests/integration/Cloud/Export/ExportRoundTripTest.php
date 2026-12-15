<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud\Export;

use Quelora\Comments\Cloud\Export\ExportStorage;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Contract\Harness\ExtendedJsonShape;

/**
 * The round trip of stage 5.6: a seeded site is exported through its admin route and job queue, the ZIP is opened
 * with PHP's own reader, every line is parsed as canonical Extended JSON, and each document's field paths and BSON
 * types are compared with the reference stack's documents (tests/contract/fixtures/export/shapes.json, recorded
 * from `mongoexport --jsonFormat=canonical` and the cloud's Mongoose models).
 *
 * Accepted differences (specs/migration-format.md, decision on the export format):
 * - missing `cid` (posts, profiles, activities: the cloud's import sets the tenant), `__v` (Mongoose's version key),
 *   and the `_id` of `settings.privacy` / `settings.session` (Mongoose adds them when it saves a profile);
 * - `profiles.location` is `null` (what the cloud's `ensureProfileExists` writes; the reference holds such
 *   documents too) where the recorded sample has seed objects;
 * - int and double are one family for a numeric field: the cloud stores a JavaScript number, whose BSON type follows
 *   its value (an integral value in the int32 range is an int), so both appear for the same field in the reference.
 */
final class ExportRoundTripTest extends ExportTestCase
{
    private const SHAPES = __DIR__ . '/../../../contract/fixtures/export/shapes.json';

    /** Paths the cloud adds on import or save: absent from the package. */
    private const ADDED_BY_THE_CLOUD = ['cid', '__v', 'settings.privacy._id', 'settings.session._id'];

    /** Field types the package may hold that the recorded sample does not (see the class comment). */
    private const EXTRA_TYPES = ['profiles' => ['location' => ['null']]];

    private const SECRET = 'synthetic-translation-key-0001';

    public function test_a_seeded_site_round_trips_to_the_reference_shapes(): void
    {
        global $wpdb;
        ExportSeed::insert($wpdb);
        $this->settings()->save(['translation' => ['apiKey' => self::SECRET]]);

        $state = $this->exportAll();

        $this->assertSame('done', $state['status'], (string) wp_json_encode($state));
        $files = self::packageFiles(self::packagePath());
        $manifest = json_decode($files['manifest.json'], false, 512, JSON_THROW_ON_ERROR);
        $names = array_map(static fn (string $name): string => $name . '.jsonl', array_keys(ExportSeed::COUNTS));
        $this->assertEqualsCanonicalizing([...$names, 'client.json', 'manifest.json'], array_keys($files));
        $this->assertSame(array_keys(ExportSeed::COUNTS), array_keys(get_object_vars($manifest->collections)));

        $shapes = json_decode((string) file_get_contents(self::SHAPES), true, 512, JSON_THROW_ON_ERROR);
        $differences = [];
        foreach (ExportSeed::COUNTS as $collection => $count) {
            $entry = $manifest->collections->{$collection};
            $content = $files[$entry->file];
            $this->assertSame($count, $entry->count, $collection);
            $this->assertSame(hash('sha256', $content), $entry->sha256, "{$collection}: checksum");
            $lines = array_values(array_filter(explode("\n", $content), static fn ($line): bool => '' !== $line));
            $this->assertCount($count, $lines, $collection);
            $reference = $shapes['collections'][$collection];
            foreach ($lines as $number => $line) {
                $shape = ExtendedJsonShape::of($line, $reference['mixed']);
                foreach (self::compare($collection, $reference, $shape) as $difference) {
                    $differences[] = "{$collection}[{$number}] {$difference}";
                }
            }
            foreach (ExportSeed::LOCAL_VALUES as $local) {
                $this->assertStringNotContainsString($local, $content, "{$collection}: a local-only value");
            }
            $this->assertStringNotContainsString('"cid"', $content, "{$collection}: no cid in documents");
        }
        $this->assertSame([], $differences, "Documents differ from the reference:\n" . implode("\n", $differences));

        $this->assertSame(hash('sha256', $files['client.json']), $manifest->client->sha256);
        $this->assertSame('client.json', $manifest->client->file);
        // The plugin's own cid (it keeps the one it read first in this process).
        $this->assertMatchesRegularExpression('/^QU-[A-Z0-9]{8}-[A-Z0-9]{5}$/', $manifest->site->cid);
        $this->assertSame(home_url(), $manifest->site->url);
        $this->assertSame('quelora-migration', $manifest->format);
        $this->assertSame('self-hosted-to-cloud', $manifest->direction);
        $this->assertSame(hash_file('sha256', self::packagePath()), $state['package']['sha256']);
        $this->assertSame(filesize(self::packagePath()), $state['package']['size']);

        // A copy for loading into a development cloud, only where a developer made the folder (git ignores it).
        $copies = dirname(__DIR__, 3) . '/.export';
        if (is_dir($copies)) {
            copy(self::packagePath(), $copies . '/' . basename(self::packagePath()));
        }
    }

    public function test_documents_carry_the_values_of_their_rows(): void
    {
        global $wpdb;
        ExportSeed::insert($wpdb);

        $this->assertSame('done', $this->exportAll()['status']);
        $documents = self::documents(self::packageFiles(self::packagePath()));

        $post = $documents['posts'][ExportSeed::POST_FULL];
        $this->assertSame(['$date' => ['$numberLong' => ExportSeed::WHEN_MS]], $post['created_at']);
        $this->assertSame(['$numberInt' => '7'], $post['viewsCount']);
        $this->assertSame(['status' => 'trash'], array_intersect_key($post['deletion'], ['status' => 0]));
        $this->assertSame(['$oid' => ExportSeed::PROFILE_FULL], $post['deletion']['movedBy']);
        $this->assertSame(['synthetic-ref'], $post['moreCommentsRef']);
        $this->assertSame(['note' => 'synthetic', 'n' => ['$numberDouble' => '1.5']], $post['metadata']);
        $bare = $documents['posts'][ExportSeed::POST_BARE];
        $this->assertSame([], $bare['moreCommentsRef']);
        $this->assertSame([], $bare['metadata']);
        $this->assertNull($bare['image']);
        $this->assertArrayNotHasKey('title', $bare);

        $profile = $documents['profiles'][ExportSeed::PROFILE_FULL];
        $this->assertSame(['$numberDouble' => '0.75'], $profile['trust']['score']);
        $this->assertSame(['$numberInt' => '2'], $profile['trust']['level']);
        $this->assertSame(['$numberInt' => '0'], $documents['profiles'][ExportSeed::PROFILE_BARE]['trust']['score']);
        $this->assertTrue($documents['profiles'][ExportSeed::PROFILE_BARE]['isBanned']);
        $this->assertFalse($documents['profiles'][ExportSeed::PROFILE_BARE]['settings']['notifications']['email']);

        $comment = $documents['comments'][ExportSeed::COMMENT_VISIBLE];
        $this->assertSame(['es', 'fr'], array_column($comment['translates'], 'language'));
        $this->assertSame(['$oid' => '6a0000000000000000000d01'], $comment['translates'][0]['_id']);
        $hidden = $documents['comments'][ExportSeed::COMMENT_HIDDEN];
        $this->assertFalse($hidden['visible']);
        $this->assertSame([], $hidden['translates']);
        $this->assertSame(['$oid' => ExportSeed::COMMENT_VISIBLE], $hidden['parent']);

        // Derived collections: the visible comment only, under the comment's own _id; the follow, mirrored.
        $this->assertSame([ExportSeed::COMMENT_VISIBLE], array_keys($documents['profilecomments']));
        $this->assertSame([
            '_id' => ['$oid' => ExportSeed::COMMENT_VISIBLE],
            'profile_id' => ['$oid' => ExportSeed::PROFILE_FULL],
            'post_id' => ['$oid' => ExportSeed::POST_FULL],
            'comment_id' => ['$oid' => ExportSeed::COMMENT_VISIBLE],
            'created_at' => ['$date' => ['$numberLong' => ExportSeed::WHEN_MS]],
        ], $documents['profilecomments'][ExportSeed::COMMENT_VISIBLE]);
        $following = $documents['profilefollowings'][ExportSeed::FOLLOW];
        $this->assertSame(['$oid' => ExportSeed::PROFILE_FULL], $following['profile_id']);
        $this->assertSame(['$oid' => ExportSeed::PROFILE_BARE], $following['following_id']);

        $activities = $documents['activities'];
        $this->assertArrayNotHasKey('target', $activities['6a0000000000000000001602']);
        $this->assertSame(
            ['profileId' => null, 'replyId' => null, 'commentId' => null, 'entity' => null],
            $activities['6a0000000000000000001602']['references']
        );
        $this->assertSame('comment', $activities['6a0000000000000000001601']['target']['type']);
        $requests = $documents['profilefollowrequests'];
        $this->assertArrayNotHasKey('responded_at', $requests['6a0000000000000000001701']);
        $this->assertArrayHasKey('responded_at', $requests['6a0000000000000000001702']);
        $entries = $documents['reports']['6a0000000000000000001402']['reports'];
        $this->assertNull($entries[0]['reason']);
    }

    public function test_client_json_holds_the_settings_with_plain_secrets_and_no_local_modules(): void
    {
        $this->settings()->save(['translation' => ['apiKey' => self::SECRET]]);

        $this->assertSame('done', $this->exportAll()['status']);
        $files = self::packageFiles(self::packagePath());
        $client = json_decode($files['client.json'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(self::SECRET, $client['config']['translation']['apiKey']);
        $this->assertArrayNotHasKey('login', $client['config']);
        $this->assertArrayNotHasKey('cors', $client['config']);
        $this->assertStringNotContainsString('Cipher"', $files['client.json']);
        $this->assertSame(home_url(), $client['siteUrl']);
        $this->assertSame([], $client['enterpriseModules']);
        $this->assertSame([], $client['communityPlugins']);
        $this->assertIsArray($client['postConfig']);
        // The secret is in the package only: never in the job log or the status answer.
        $this->assertStringNotContainsString(self::SECRET, (string) wp_json_encode($this->state()));
        $this->assertStringNotContainsString(self::SECRET, $files['manifest.json']);
    }

    public function test_only_the_zip_stays_in_a_folder_the_web_server_does_not_serve(): void
    {
        $this->assertSame('done', $this->exportAll()['status']);

        $run = self::storedRun();
        $this->assertNotNull($run);
        $storage = ExportStorage::forSite();
        $folder = dirname($storage->path($run->directory, $run->file));
        $listing = array_values(array_diff((array) scandir($folder), ['.', '..']));
        sort($listing);
        $this->assertSame(['index.php', $run->file], $listing, 'Working files are removed.');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $run->directory);
        $base = dirname($folder);
        $this->assertStringContainsString('Require all denied', (string) file_get_contents($base . '/.htaccess'));
        $this->assertStringContainsString('Deny from all', (string) file_get_contents($base . '/.htaccess'));
        $this->assertFileExists($base . '/web.config');
        $this->assertFileExists($base . '/index.php');
        $this->assertStringStartsWith(
            (string) wp_upload_dir(null, false)['basedir'],
            $base,
            'Without QUELORA_COMMENTS_EXPORT_DIR the packages are under uploads.'
        );
        // The answer names the file and the download link, never the folder.
        $state = (string) wp_json_encode($this->state());
        $this->assertStringNotContainsString($run->directory, $state);
        $this->assertStringContainsString('admin-post.php', $state);
    }

    /**
     * Differences between one document's shape and the reference's.
     *
     * @param array{always: list<string>, fields: array<string, list<string>>} $reference
     * @param array{fields: array<string, list<string>>, seen: list<string>}   $shape
     * @return list<string>
     */
    private static function compare(string $collection, array $reference, array $shape): array
    {
        $differences = [];
        foreach ($shape['fields'] as $path => $types) {
            $known = $reference['fields'][$path] ?? null;
            if (null === $known) {
                $differences[] = "{$path}: not a field of the reference documents";
                continue;
            }
            $allowed = array_map(
                static fn (string $type): string => self::typeKind($type),
                [...$known, ...(self::EXTRA_TYPES[$collection][$path] ?? [])]
            );
            foreach ($types as $type) {
                if (!in_array(self::typeKind($type), $allowed, true)) {
                    $differences[] = "{$path}: {$type}, the reference has " . implode('|', $known);
                }
            }
        }
        foreach ($reference['always'] as $path) {
            if (!in_array($path, $shape['seen'], true) && !in_array($path, self::ADDED_BY_THE_CLOUD, true)) {
                $differences[] = "{$path}: missing (every reference document has it)";
            }
        }

        return $differences;
    }

    private static function typeKind(string $type): string
    {
        return in_array($type, ['int', 'double'], true) ? 'number' : $type;
    }

    /**
     * Every document of the package, decoded as JSON (wrappers kept), by collection and `_id`.
     *
     * @param array<string, string> $files
     * @return array<string, array<string, array<string, mixed>>>
     */
    private static function documents(array $files): array
    {
        $documents = [];
        foreach (array_keys(ExportSeed::COUNTS) as $collection) {
            $documents[$collection] = [];
            foreach (explode("\n", $files[$collection . '.jsonl']) as $line) {
                if ('' === $line) {
                    continue;
                }
                $document = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                $documents[$collection][(string) $document['_id']['$oid']] = $document;
            }
        }

        return $documents;
    }

    private function settings(): SiteSettingsStore
    {
        return new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource()));
    }
}
