<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

use Quelora\Comments\Cloud\Export\ExportStorage;
use Quelora\Comments\Extensions\Gamification\Cli\GamificationCommand;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\Packs\PackDownload;
use Quelora\Comments\Extensions\Gamification\Packs\PackImport;
use Quelora\Comments\Extensions\Gamification\Packs\PackImportJob;
use Quelora\Comments\Extensions\Gamification\Packs\PackLimits;
use Quelora\Comments\Extensions\Gamification\Packs\PackRefused;
use Quelora\Comments\Extensions\Gamification\Packs\PackRunStore;
use Quelora\Comments\Infrastructure\Http\Admin\AdminAccess;
use Quelora\Comments\Infrastructure\Http\PublicAddress;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use RuntimeException;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Pack import (task 7.5, specs/gamification.md §6.13, §7): a pack sent in slices, as one file, from an address or by
 * WP-CLI is checked whole, then its items are upserted by name with their frame images; importing it again changes
 * nothing, a changed image replaces the old one (collected) and reaches the members who wear the frame; item errors
 * are reported one by one; every malicious archive is refused and writes nothing.
 */
final class GamificationPacksTest extends ShopTestCase
{
    private const IMPORT = '/gamification/shop/import';

    private const UPLOADS = '/gamification/shop/import/uploads';

    private const URL = '/gamification/shop/import/url';

    private string $storage = '';

    /** @var list<array{url: string, args: array<string, mixed>}> */
    private array $downloads = [];

    /** @var array<string, array{status: int, body?: string, location?: string}> */
    private array $remote = [];

    /** @var array<string, list<string>> The addresses of host names, as the download's resolver sees them. */
    private array $dns = [];

    /** @var list<bool> Whether the cURL pin was registered during each download. */
    private array $pinned = [];

    private PackLimits $limits;

    public function set_up(): void
    {
        parent::set_up();
        $this->storage = untrailingslashit((string) wp_upload_dir(null, false)['basedir'])
            . '/quelora-comments/packs-test-' . bin2hex(random_bytes(4));
        $this->limits = new PackLimits(packBytes: 4_000_000, ratioFloor: 1_048_576);
        $storage = $this->storage;
        $this->gamification->services()->testPacks(
            static fn (): ExportStorage => new ExportStorage($storage),
            $this->limits,
            new PackDownload(function (string $url, array $args): array {
                $this->downloads[] = ['url' => $url, 'args' => $args];
                $this->pinned[] = has_action('http_api_curl');
                $answer = $this->remote[$url] ?? ['status' => 404];
                if (isset($answer['body'])) {
                    file_put_contents((string) $args['filename'], $answer['body']);
                }

                return [
                    'headers' => isset($answer['location']) ? ['location' => $answer['location']] : [],
                    'response' => ['code' => $answer['status'], 'message' => ''],
                    'body' => '',
                ];
            }, fn (string $host): array => $this->dns[$host] ?? PackDownload::addressesOf($host))
        );
    }

    public function tear_down(): void
    {
        (new ExportStorage($this->storage))->removeAll();
        foreach (['index.php', '.htaccess', 'web.config'] as $file) {
            if (is_file($this->storage . '/' . $file)) {
                unlink($this->storage . '/' . $file);
            }
        }
        if (is_dir($this->storage)) {
            rmdir($this->storage);
        }
        parent::tear_down();
    }

    public function testAPackSentInSlicesIsCheckedThenImported(): void
    {
        $bytes = $this->framesPack()->bytes();
        $begin = $this->admin('POST', self::UPLOADS, [], [
            'size' => strlen($bytes),
            'name' => 'frames.gpack',
        ]);
        $this->assertSame(201, $begin->get_status(), (string) wp_json_encode($begin->get_data()));
        $import = $this->body($begin)['import'];
        $this->assertSame(['uploading', 'frames.gpack', 0], [$import['status'], $import['file'], $import['received']]);
        $this->assertGreaterThan(0, $import['maxChunk']);
        $this->assertLessThanOrEqual(PackImport::MAX_CHUNK, $import['maxChunk']);

        $slice = 700;
        for ($offset = 0; $offset < strlen($bytes); $offset += $slice) {
            $answer = $this->chunk($offset, substr($bytes, $offset, $slice));
            $this->assertSame(200, $answer->get_status());
            $this->assertSame(min(strlen($bytes), $offset + $slice), $this->body($answer)['received']);
            if (0 === $offset) {
                // A slice past what the site has: refused with what it has, so the screen goes on from there.
                $ahead = $this->chunk(5000, 'x');
                $this->assertSame(409, $ahead->get_status());
                $this->assertSame(['invalid_offset', $slice], [
                    $this->body($ahead)['code'],
                    $this->body($ahead)['received'],
                ]);
                // A slice sent again after a lost answer is written over itself.
                $this->assertSame(200, $this->chunk(0, substr($bytes, 0, $slice))->get_status());
            }
        }
        $complete = $this->admin('POST', self::UPLOADS . '/complete');
        $this->assertSame(202, $complete->get_status());
        $this->assertSame('queued', $this->body($complete)['status']);
        $this->assertSame(1, $this->openJobs());

        $import = $this->runImport();
        $this->assertSame('done', $import['status'], (string) wp_json_encode($import));
        $this->assertSame(['total' => 3, 'inserted' => 3, 'updated' => 0, 'failed' => 0], $import['summary']);
        $this->assertSame(['stored' => 4, 'reused' => 0, 'removed' => 0], $import['images']);
        $this->assertSame([], $import['errors']);
        $this->assertSame('Aurora Pack', $import['pack']['name']);

        $items = $this->itemsByName();
        $this->assertSame(['Aurora', 'Ember', 'Teal Name'], array_keys($items));
        $aurora = json_decode((string) $items['Aurora']['metadata'], true);
        $this->assertSame('SQUARED', $aurora['shape']);
        $this->assertTrue($this->stored($aurora['assetUrl']));
        $this->assertTrue($this->stored($aurora['thumbnailUrl']));
        $this->assertNotSame($aurora['assetUrl'], $aurora['thumbnailUrl']);
        $this->assertSame(['value' => '#00AA88'], json_decode((string) $items['Teal Name']['metadata'], true));
        $this->assertSame('COSMETIC', $items['Aurora']['category']);
        $this->assertSame(25, (int) $items['Ember']['priceCoins']);

        // The pack's folder is gone; the report and the pack's description stay.
        $this->assertSame([], glob($this->storage . '/*', GLOB_ONLYDIR) ?: []);
        $shown = $this->body($this->admin('GET', self::IMPORT));
        $this->assertSame('done', $shown['import']['status']);
        $this->assertSame('aurora', $shown['packs'][0]['id']);
        $this->assertSame('CC-BY-4.0', $shown['packs'][0]['license']);
        $this->assertSame(3, $shown['packs'][0]['items']);
        $this->assertArrayNotHasKey('directory', $shown['import']);
    }

    public function testImportingAgainUpdatesByNameKeepsSameImagesAndCollectsReplacedOnes(): void
    {
        $this->importFile($this->framesPack()->write());
        $before = json_decode((string) $this->itemsByName()['Aurora']['metadata'], true);

        // A member wears Aurora.
        $member = $this->user1;
        $profileId = $this->fund($member, 10);
        $itemId = (string) $this->itemsByName()['Aurora']['_id'];
        $this->assertSame(200, $this->buy($member['token'], $itemId)->get_status());
        $row = $this->rowOf($member['token'], $itemId);
        $this->assertSame(200, $this->act('equip', $member['token'], $row)->get_status());

        $again = $this->importFile($this->framesPack()->write());
        $this->assertSame(['total' => 3, 'inserted' => 0, 'updated' => 3, 'failed' => 0], $again['summary']);
        $this->assertSame(['stored' => 0, 'reused' => 4, 'removed' => 0], $again['images']);
        $this->assertSame($before, json_decode((string) $this->itemsByName()['Aurora']['metadata'], true));

        // A new Aurora image: stored, the old one collected, the wearer dressed in the new one (G25).
        $changed = $this->framesPack(auroraShade: 200)->write();
        $third = $this->importFile($changed);
        $this->assertSame(['stored' => 1, 'reused' => 3, 'removed' => 1], $third['images']);
        $after = json_decode((string) $this->itemsByName()['Aurora']['metadata'], true);
        $this->assertNotSame($before['assetUrl'], $after['assetUrl']);
        $this->assertFalse($this->stored($before['assetUrl']));
        $this->assertTrue($this->stored($after['assetUrl']));
        $this->assertSame($after['assetUrl'], $this->profileRow($profileId)['equippedFrame_assetUrl'] ?? null);
        $this->assertCount(3, $this->itemsByName());
    }

    public function testAPackThatOverwritesShopItemsWaitsForTheAdministrator(): void
    {
        $this->importFile($this->framesPack()->write());
        $ember = $this->itemsByName()['Ember'];
        $this->assertSame(200, $this->admin('PUT', '/gamification/shop/items/' . $ember['_id'], [], [
            'priceCoins' => 900,
            'active' => false,
        ])->get_status());
        $shop = $this->itemsByName();
        $this->assertSame(['not_in_review', 409], $this->refusal('POST', self::IMPORT . '/confirm'));

        // Another pack of the same names stops before writing anything, with what it would change.
        $review = $this->importMultipart($this->framesPack(auroraShade: 200)->bytes());
        $this->assertSame(['review', 'extract'], [$review['status'], $review['step']]);
        $this->assertSame(3, $review['overwriteCount']);
        $overwrites = array_column($review['overwrites'], null, 'name');
        $this->assertSame(['Aurora', 'Ember', 'Teal Name'], array_keys($overwrites));
        $this->assertSame([
            'name' => 'Ember',
            'current' => ['priceCoins' => 900, 'active' => false],
            'incoming' => ['priceCoins' => 25, 'active' => true, 'image' => true],
        ], $overwrites['Ember']);
        $this->assertFalse($overwrites['Teal Name']['incoming']['image'], 'A name color has no image.');
        $this->assertSame($shop, $this->itemsByName(), 'Nothing is written before the confirmation.');
        $this->assertSame(0, $this->openJobs(), 'And no job waits.');
        $this->assertSame('review', $this->body($this->admin('GET', self::IMPORT))['import']['status']);

        // Forgotten: the shop stays as it was.
        $this->assertSame(200, $this->admin('DELETE', self::IMPORT)->get_status());
        $this->assertSame($shop, $this->itemsByName());
        $this->assertSame([], glob($this->storage . '/*', GLOB_ONLYDIR) ?: []);

        // Accepted: the import goes on and overwrites them.
        $this->importMultipart($this->framesPack(auroraShade: 200)->bytes());
        $confirmed = $this->admin('POST', self::IMPORT . '/confirm');
        $this->assertSame(202, $confirmed->get_status());
        $this->assertSame('queued', $this->body($confirmed)['status']);
        $done = $this->runImport();
        $this->assertSame('done', $done['status'], (string) wp_json_encode($done));
        $this->assertSame(['total' => 3, 'inserted' => 0, 'updated' => 3, 'failed' => 0], $done['summary']);
        $this->assertSame(25, (int) $this->itemsByName()['Ember']['priceCoins']);

        // Left for a day, a pack in review is removed.
        $this->importMultipart($this->framesPack()->bytes());
        $this->clock->advance(PackImport::UPLOAD_KEEP_MS + 1000);
        $this->assertNull($this->body($this->admin('GET', self::IMPORT))['import']);
        $this->assertSame([], glob($this->storage . '/*', GLOB_ONLYDIR) ?: []);
    }

    public function testTranslationsComeWithTheManifestAndStayWhenItHasNone(): void
    {
        $translated = PackBuilder::frame('Aurora', 'aurora.png') + [
            'translations' => ['es' => ['name' => 'Aurora boreal', 'description' => 'Brilla']],
        ];
        $invalid = PackBuilder::frame('Ember', 'aurora.png') + ['translations' => ['ko' => ['name' => '불씨']]];
        $assets = ['aurora.png' => PackBuilder::png(8, 8, 10), 'thumbs/aurora.png' => PackBuilder::png(4, 4, 30)];
        $import = $this->importFile(
            PackBuilder::pack(['version' => '1.0', 'items' => [$translated, $invalid]], $assets)->write()
        );
        $this->assertSame(['total' => 2, 'inserted' => 1, 'updated' => 0, 'failed' => 1], $import['summary']);
        $this->assertSame([['Ember', 'invalid_translations']], array_map(
            static fn (array $error): array => [$error['name'], $error['code']],
            $import['errors']
        ));
        $stored = '{"es":{"name":"Aurora boreal","description":"Brilla"}}';
        $this->assertSame($stored, $this->itemsByName()['Aurora']['translations']);

        // Again without translations: the item keeps its own.
        $again = $this->importFile(
            PackBuilder::pack(['version' => '1.0', 'items' => [PackBuilder::frame('Aurora', 'aurora.png')]], $assets)
                ->write()
        );
        $this->assertSame(['total' => 1, 'inserted' => 0, 'updated' => 1, 'failed' => 0], $again['summary']);
        $this->assertSame($stored, $this->itemsByName()['Aurora']['translations']);
    }

    public function testItemsAreCheckedOneByOne(): void
    {
        $png = PackBuilder::png();
        $items = [
            PackBuilder::frame('Good', 'good.png'),
            ['name' => 'No price'] + array_diff_key(PackBuilder::frame('x', 'good.png'), ['priceCoins' => 1]),
            PackBuilder::frame('Missing file', 'absent.png'),
            PackBuilder::frame('Good', 'good.png'),
            ['assetFile' => '../manifest.json'] + PackBuilder::frame('Leaves assets', 'good.png'),
            PackBuilder::frame('Not an image', 'text.png'),
            ['effectType' => 'TELEPORT'] + PackBuilder::frame('Unknown effect', 'good.png'),
            ['type' => 'CONSUMABLE'] + PackBuilder::frame('Wrong type', 'good.png'),
            ['metadata' => ['a', 'b']] + PackBuilder::frame('List metadata', 'good.png'),
            ['name' => str_repeat('n', 192)] + PackBuilder::frame('', 'good.png'),
            ['effectType' => 'POST_BOOST', 'metadata' => ['hours' => 2]] + PackBuilder::frame('Boost', 'good.png'),
            'not an item',
        ];
        $pack = PackBuilder::pack(['version' => '1.2', 'items' => $items], [
            'good.png' => $png,
            'thumbs/good.png' => $png,
            'text.png' => '<?php echo "no"; ?>',
            'thumbs/text.png' => $png,
            'unused.txt' => 'ignored',
        ]);
        $import = $this->importFile($pack->write());
        $this->assertSame('done', $import['status']);
        $this->assertSame(['total' => 12, 'inserted' => 2, 'updated' => 0, 'failed' => 10], $import['summary']);
        $this->assertSame(
            [
                ['No price', 'invalid_price'],
                ['Missing file', 'missing_file'],
                ['Good', 'duplicate_item'],
                ['Leaves assets', 'invalid_path'],
                ['Not an image', 'invalid_image'],
                ['Unknown effect', 'invalid_effect'],
                ['Wrong type', 'invalid_type'],
                ['List metadata', 'invalid_metadata'],
                [str_repeat('n', 191), 'invalid_name'],
                ['', 'invalid_item'],
            ],
            array_map(static fn (array $error): array => [$error['name'], $error['code']], $import['errors'])
        );
        $this->assertSame([['Boost', 'unsupported_effect']], array_map(
            static fn (array $warning): array => [$warning['name'], $warning['code']],
            $import['warnings']
        ));
        $items = $this->itemsByName();
        $this->assertSame(['Boost', 'Good'], array_keys($items));
        $this->assertSame(0, (int) $items['Boost']['active']);
        // Only the good frame's two images were stored; nothing of the failed items stayed.
        $this->assertCount(2, $this->assets()->files());
    }

    public function testUnusedImagesAreCollectedOnceADayOld(): void
    {
        $old = $this->image();
        $fresh = $this->image();
        $base = untrailingslashit((string) wp_upload_dir(null, false)['basedir']) . '/quelora-comments';
        touch($base . $old, time() - 2 * 86_400);
        $kept = $this->frame('Kept frame');
        $keptPath = json_decode((string) $this->itemsByName()['Kept frame']['metadata'], true)['assetUrl'];
        touch($base . $keptPath, time() - 2 * 86_400);

        $import = $this->importFile($this->framesPack()->write());
        $this->assertSame(1, $import['images']['removed']);
        $this->assertFalse($this->stored($old));
        $this->assertTrue($this->stored($fresh));
        $this->assertTrue($this->stored($keptPath));
        $this->assertNotSame('', $kept);
    }

    /**
     * @return array<string, array{0: callable(): string, 1: string}>
     */
    public static function maliciousPacks(): array
    {
        $manifest = static fn (string $file = 'a.png'): string => (string) wp_json_encode([
            'version' => '1.0',
            'items' => [PackBuilder::frame('Frame', $file)],
        ]);
        $png = static fn (): string => PackBuilder::png();

        return [
            'symbolic link to a server file' => [
                static fn (): string => (new PackBuilder())->file('manifest.json', $manifest())
                    ->entry('assets/a.png', '', '2', '/etc/passwd')->file('assets/thumbs/a.png', $png())->bytes(),
                'link_entry',
            ],
            'hard link' => [
                static fn (): string => (new PackBuilder())->file('manifest.json', $manifest())
                    ->entry('assets/a.png', '', '1', 'manifest.json')->bytes(),
                'link_entry',
            ],
            'pipe' => [
                static fn (): string => (new PackBuilder())->file('manifest.json', $manifest())
                    ->entry('assets/fifo', '', '6')->bytes(),
                'special_entry',
            ],
            'path traversal' => [
                static fn (): string => (new PackBuilder())->file('manifest.json', $manifest())
                    ->file('../../wp-config.php', '<?php')->bytes(),
                'unsafe_name',
            ],
            'absolute path' => [
                static fn (): string => (new PackBuilder())->file('manifest.json', $manifest())
                    ->file('/tmp/evil.php', '<?php')->bytes(),
                'unsafe_name',
            ],
            'duplicate names' => [
                static fn (): string => (new PackBuilder())->file('manifest.json', $manifest())
                    ->file('assets/a.png', $png())->file('./assets/a.png', $png())->bytes(),
                'duplicate_name',
            ],
            'archive bomb' => [
                static fn (): string => (new PackBuilder())->file('manifest.json', $manifest())
                    ->file('assets/zeros.png', str_repeat("\0", 3_000_000))->bytes(),
                'compression_ratio',
            ],
            'ZIP file' => [static fn (): string => "PK\x03\x04" . str_repeat("\0", 2000), 'not_a_pack'],
            'xz archive' => [
                static fn (): string => "\xFD7zXZ\x00" . str_repeat("\0", 2000),
                'unsupported_compression',
            ],
            'no manifest' => [
                static fn (): string => (new PackBuilder())->file('assets/a.png', $png())->bytes(),
                'no_manifest',
            ],
            'manifest of another version' => [
                static fn (): string => (new PackBuilder())
                    ->file('manifest.json', '{"version":"2.0","items":[]}')
                    ->bytes(),
                'unsupported_version',
            ],
            'manifest that is not JSON' => [
                static fn (): string => (new PackBuilder())->file('manifest.json', '{"version":')->bytes(),
                'invalid_manifest',
            ],
            'cut short' => [
                static fn (): string => substr(
                    PackBuilder::pack(json_decode($manifest(), true), ['a.png' => $png(), 'thumbs/a.png' => $png()])
                        ->bytes(),
                    0,
                    200
                ),
                'damaged',
            ],
        ];
    }

    /**
     * @dataProvider maliciousPacks
     * @param callable(): string $bytes
     */
    public function testMaliciousPacksAreRefusedAndWriteNothing(callable $bytes, string $code): void
    {
        $import = $this->importMultipart($bytes());
        $this->assertSame('failed', $import['status'], (string) wp_json_encode($import));
        $this->assertSame($code, $import['code']);
        $this->assertSame(PackRefused::messageOf($code), $import['message']);
        $this->assertSame([], $this->itemsByName());
        $this->assertSame([], $this->assets()->files());
        $this->assertSame([], glob($this->storage . '/*', GLOB_ONLYDIR) ?: []);
    }

    public function testUploadsAreRefusedWhenTheyCannotBeRight(): void
    {
        $this->assertSame(['invalid_size', 400], $this->refusal('POST', self::UPLOADS, ['size' => 0]));
        $this->assertSame(['invalid_size', 400], $this->refusal('POST', self::UPLOADS, ['size' => '5']));
        $this->assertSame(
            ['pack_too_large', 413],
            $this->refusal('POST', self::UPLOADS, ['size' => $this->limits->packBytes + 1])
        );
        $this->assertSame(['not_uploading', 409], $this->codeOf($this->chunk(0, 'x')));
        $this->assertSame(['not_uploading', 409], $this->refusal('POST', self::UPLOADS . '/complete'));
        $this->assertSame(['no_import', 404], $this->refusal('DELETE', self::IMPORT));
        $refused = [
            'http://example.com/a.gpack',
            'https://127.0.0.1/a.gpack',
            'https://user:secret@example.com/a.gpack',
            'https://169.254.169.254/latest/meta-data',
            'https://100.64.0.1/a.gpack',
            'https://[::1]/a.gpack',
            'https://[fd00::1]/a.gpack',
            'https://[fe80::1]/a.gpack',
            'https://[::ffff:10.0.0.1]/a.gpack',
        ];
        foreach ($refused as $url) {
            $this->assertSame(['invalid_url', 400], $this->refusal('POST', self::URL, ['url' => $url]), $url);
        }
        $this->assertSame(['no_file', 400], $this->refusal('POST', self::IMPORT));

        $begin = $this->admin('POST', self::UPLOADS, [], ['size' => 10, 'name' => 'a.gpack']);
        $this->assertSame(201, $begin->get_status());
        $this->assertSame(200, $this->chunk(0, '12345')->get_status());
        $this->assertSame(['upload_incomplete', 400], $this->refusal('POST', self::UPLOADS . '/complete'));
        $this->assertSame(['invalid_offset', 409], $this->codeOf($this->chunk(3, '1234567890')));

        // Left alone for a day, the upload is gone.
        $this->clock->advance(PackImport::UPLOAD_KEEP_MS + 1000);
        $this->assertNull($this->body($this->admin('GET', self::IMPORT))['import']);
        $this->assertSame([], glob($this->storage . '/*', GLOB_ONLYDIR) ?: []);

        // One import at a time.
        $this->importMultipart($this->framesPack()->bytes(), false);
        $this->assertSame(
            ['import_running', 409],
            $this->refusal('POST', self::UPLOADS, ['size' => 10, 'name' => 'b.gpack'])
        );
        $this->assertSame(['import_running', 409], $this->refusal('DELETE', self::IMPORT));

        // Editors may not import.
        $this->assertSame(403, $this->admin('GET', self::IMPORT, [], null, 'editor')->get_status());
    }

    public function testAnImportWhoseJobIsGoneReadsAsStopped(): void
    {
        $this->importMultipart($this->framesPack()->bytes(), false);
        $db = $this->db();
        $db->query($db->prepare('DELETE FROM %i WHERE type = %s', $db->prefix . 'quelora_jobs', PackImportJob::TYPE));
        $import = $this->body($this->admin('GET', self::IMPORT))['import'];
        $this->assertSame(['failed', 'stopped'], [$import['status'], $import['code']]);
        $this->assertSame([], glob($this->storage . '/*', GLOB_ONLYDIR) ?: []);
    }

    public function testAPackIsDownloadedFromAnHttpsAddress(): void
    {
        $this->remote['https://93.184.215.14/latest'] = ['status' => 302, 'location' => '/files/frames.gpack'];
        $this->remote['https://93.184.215.14/files/frames.gpack'] = [
            'status' => 200,
            'body' => $this->framesPack()->bytes(),
        ];
        $queued = $this->admin('POST', self::URL, [], ['url' => 'https://93.184.215.14/latest']);
        $this->assertSame(202, $queued->get_status());
        $this->assertSame('93.184.215.14', $this->body($queued)['import']['host']);
        $this->assertArrayNotHasKey('url', $this->body($queued)['import']);
        $import = $this->runImport();
        $this->assertSame('done', $import['status'], (string) wp_json_encode($import));
        $this->assertSame(3, $import['summary']['inserted']);
        $this->assertSame(
            ['https://93.184.215.14/latest', 'https://93.184.215.14/files/frames.gpack'],
            array_column($this->downloads, 'url')
        );
        $args = $this->downloads[1]['args'];
        $this->assertSame([true, 0, PackDownload::TIMEOUT, $this->limits->packBytes + 1], [
            $args['stream'],
            $args['redirection'],
            $args['timeout'],
            $args['limit_response_size'],
        ]);
        $this->assertNull((new PackRunStore(new WordPressOptionStore()))->load()?->url);
    }

    public function testDownloadsStayOnPublicHttpsAndWithinTheLimit(): void
    {
        $this->remote['https://93.184.215.14/a'] = ['status' => 301, 'location' => 'http://packs.example.com/a'];
        $this->remote['https://93.184.215.14/b'] = ['status' => 302, 'location' => 'https://10.0.0.5/b'];
        $this->remote['https://93.184.215.14/c'] = [
            'status' => 200,
            'body' => str_repeat('x', $this->limits->packBytes + 1),
        ];
        $this->remote['https://93.184.215.14/d'] = ['status' => 500];
        $codes = ['a' => 'invalid_url', 'b' => 'invalid_url', 'c' => 'pack_too_large', 'd' => 'download_failed'];
        foreach ($codes as $path => $code) {
            $this->admin('POST', self::URL, [], ['url' => "https://93.184.215.14/{$path}"]);
            $import = $this->runImport();
            $this->assertSame(['failed', $code], [$import['status'], $import['code']], $path);
        }
        $this->assertSame([], $this->itemsByName());
    }

    public function testANameIsResolvedAndEveryAddressMustBePublic(): void
    {
        // The site's own host passes WordPress's check without a lookup: only the download's resolver decides.
        $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $this->remote["https://{$host}/frames.gpack"] = ['status' => 200, 'body' => $this->framesPack()->bytes()];
        $answers = [
            'metadata' => [['169.254.169.254'], 'invalid_url'],
            'shared' => [['100.64.10.1'], 'invalid_url'],
            'one private among public' => [['93.184.215.14', '10.0.0.5'], 'invalid_url'],
            'unique local' => [['93.184.215.14', 'fd12::1'], 'invalid_url'],
            'link-local' => [['fe80::1'], 'invalid_url'],
            'loopback' => [['::1'], 'invalid_url'],
            'none' => [[], 'download_failed'],
        ];
        foreach ($answers as $case => [$addresses, $code]) {
            $this->dns[$host] = $addresses;
            $this->admin('POST', self::URL, [], ['url' => "https://{$host}/frames.gpack"]);
            $import = $this->runImport();
            $this->assertSame(['failed', $code], [$import['status'], $import['code']], $case);
        }
        $this->assertSame([], $this->downloads, 'No request left the site.');

        $this->dns[$host] = ['2606:2800:21f:cb07:6820:80da:af6b:8b2c', '93.184.215.14'];
        $this->admin('POST', self::URL, [], ['url' => "https://{$host}/frames.gpack"]);
        $import = $this->runImport();

        $this->assertSame('done', $import['status'], (string) wp_json_encode($import));
        $this->assertSame([true], $this->pinned, 'cURL connects to the address checked.');
        $this->assertFalse(has_action('http_api_curl'), 'And only for that request.');
    }

    public function testPublicAddresses(): void
    {
        foreach (['93.184.215.14', '2606:2800:21f:cb07:6820:80da:af6b:8b2c', '[2a00:1450:4001::1]'] as $address) {
            $this->assertTrue(PublicAddress::is($address), $address);
        }
        $refused = [
            '0.0.0.0', '10.1.2.3', '100.64.0.1', '100.127.255.255', '127.0.0.1', '169.254.169.254', '172.16.0.1',
            '172.31.255.255', '192.168.1.1', '192.0.2.1', '198.18.0.1', '224.0.0.1', '255.255.255.255', '::', '::1',
            '::ffff:127.0.0.1', '::ffff:169.254.169.254', 'fc00::1', 'fdff::1', 'fe80::1', 'febf::1', 'ff02::1',
            '64:ff9b::a00:1', '2001:db8::1', '2002:a00:1::1', '2001:0:a00:1::1', 'not an address', '',
        ];
        foreach ($refused as $address) {
            $this->assertFalse(PublicAddress::is($address), $address);
        }
        $this->assertTrue(PublicAddress::is('100.128.0.1'), 'Just past the shared range.');
        $this->assertTrue(PublicAddress::is('172.32.0.1'), 'Just past the private range.');
    }

    public function testWpCliImportsAFileAndReportsRefusals(): void
    {
        $services = $this->gamification->services();
        $lines = [];
        $command = new GamificationCommand(
            static fn (): PackImport => $services->packImport(),
            static fn (): PackImportJob => $services->packImportJob(),
            static function (string $line) use (&$lines): void {
                $lines[] = 'log: ' . $line;
            },
            static function (string $line) use (&$lines): void {
                $lines[] = 'success: ' . $line;
            },
            static function (string $line) use (&$lines): void {
                $lines[] = 'error: ' . $line;
            }
        );
        $command->import([$this->framesPack()->write()], []);
        $this->assertSame(
            'success: Pack imported: 3 items, 3 added, 0 updated, 0 failed; 4 images stored, 0 reused, 0 removed.',
            end($lines)
        );
        $this->assertCount(3, $this->itemsByName());

        // Again: the items it overwrites are listed, and only --yes overwrites them.
        $lines = [];
        $command->import([$this->framesPack()->write()], []);
        $this->assertContains('log: Overwrites: Ember', $lines);
        $this->assertSame(
            'error: The pack overwrites 3 shop items of the same name. Run the command again with --yes to overwrite'
            . ' them.',
            end($lines)
        );
        $this->assertNull((new PackRunStore(new WordPressOptionStore()))->load(), 'Nothing waits.');
        $lines = [];
        $command->import([$this->framesPack()->write()], ['yes' => true]);
        $this->assertSame(
            'success: Pack imported: 3 items, 0 added, 3 updated, 0 failed; 0 images stored, 4 reused, 0 removed.',
            end($lines)
        );

        $lines = [];
        $evil = (new PackBuilder())->file('manifest.json', '{}')
            ->entry('assets/a.png', '', '2', '/etc/passwd')
            ->write();
        $command->import([$evil], []);
        $this->assertSame('error: ' . PackRefused::messageOf('link_entry'), end($lines));

        $lines = [];
        $command->import(['/nonexistent/pack.gpack'], []);
        $this->assertSame('error: ' . PackRefused::messageOf('no_file'), end($lines));

        $lines = [];
        $command->import(['http://example.com/pack.gpack'], []);
        $this->assertSame('error: ' . PackRefused::messageOf('invalid_url'), end($lines));
    }

    /**
     * Three items: two frames (with their thumbnails) and a name color, and the pack's description.
     */
    private function framesPack(int $auroraShade = 10): PackBuilder
    {
        $color = ['name' => 'Teal Name', 'effectType' => 'NICKNAME_COLOR', 'type' => 'PERMANENT', 'priceCoins' => 5,
            'assetFile' => 'ember.png', 'thumbFile' => 'thumbs/ember.png', 'metadata' => ['value' => '#00aa88']];

        return PackBuilder::pack(
            [
                'version' => '1.0',
                'pack' => [
                    'id' => 'aurora',
                    'name' => 'Aurora Pack',
                    'version' => '1.0.0',
                    'author' => 'Example Studio',
                    'license' => 'CC-BY-4.0',
                    'url' => 'https://example.com/packs/aurora',
                ],
                'items' => [
                    PackBuilder::frame('Aurora', 'aurora.png'),
                    PackBuilder::frame('Ember', 'ember.png', 25),
                    $color,
                ],
            ],
            [
                'aurora.png' => PackBuilder::png(8, 8, $auroraShade),
                'ember.png' => PackBuilder::png(8, 8, 90),
                'thumbs/aurora.png' => PackBuilder::png(4, 4, 30),
                'thumbs/ember.png' => PackBuilder::png(4, 4, 120),
            ]
        );
    }

    /**
     * Imports a pack file as one multipart upload and runs the job to its end, accepting the items it overwrites.
     *
     * @return array<string, mixed> The import.
     */
    private function importFile(string $path): array
    {
        $import = $this->importMultipart((string) file_get_contents($path));
        unlink($path);
        if ('review' === $import['status']) {
            $this->assertSame(202, $this->admin('POST', self::IMPORT . '/confirm')->get_status());
            $import = $this->runImport();
        }

        return $import;
    }

    /**
     * Sends a pack as the multipart field `pack`; runs the job to its end unless asked not to.
     *
     * @return array<string, mixed> The import.
     */
    private function importMultipart(string $bytes, bool $run = true): array
    {
        $path = wp_tempnam('quelora-pack');
        file_put_contents($path, $bytes);
        $this->newRequest();
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $request = new WP_REST_Request('POST', AdminAccess::BASE . self::IMPORT);
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_file_params(['pack' => [
            'name' => 'pack.gpack',
            'type' => 'application/gzip',
            'tmp_name' => $path,
            'error' => UPLOAD_ERR_OK,
            'size' => strlen($bytes),
        ]]);
        try {
            $answer = rest_do_request($request);
        } finally {
            wp_set_current_user(0);
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->assertSame(202, $answer->get_status(), (string) wp_json_encode($answer->get_data()));
        $this->assertSame('queued', $this->body($answer)['status']);

        return $run ? $this->runImport() : $this->body($answer)['import'];
    }

    /**
     * Runs the queued import's jobs, as the queue would, until it ends.
     *
     * @return array<string, mixed> The import.
     */
    private function runImport(): array
    {
        $job = $this->gamification->services()->packImportJob();
        for ($i = 0; $i < 20; ++$i) {
            $run = (new PackRunStore(new WordPressOptionStore()))->load();
            if (null === $run || !$run->working()) {
                break;
            }
            $job->handle(['importId' => $run->id], Deadline::in($this->clock, 60_000));
        }
        $db = $this->db();
        $db->query($db->prepare(
            'UPDATE %i SET status = %s WHERE type = %s',
            $db->prefix . 'quelora_jobs',
            'success',
            PackImportJob::TYPE
        ));

        return $this->body($this->admin('GET', self::IMPORT))['import']
            ?? throw new RuntimeException('No import.');
    }

    /**
     * A slice of an upload, as the raw body.
     */
    private function chunk(int $offset, string $bytes): WP_REST_Response
    {
        $this->newRequest();
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $request = new WP_REST_Request('POST', AdminAccess::BASE . self::UPLOADS . '/chunk');
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('Content-Type', 'application/octet-stream');
        $request->set_query_params(['offset' => (string) $offset]);
        $request->set_body($bytes);
        try {
            return rest_do_request($request);
        } finally {
            wp_set_current_user(0);
        }
    }

    /**
     * The code and status of an admin request's refusal.
     *
     * @param array<string, mixed>|null $body
     * @return array{0: string, 1: int}
     */
    private function refusal(string $method, string $path, ?array $body = null): array
    {
        return $this->codeOf($this->admin($method, $path, [], $body));
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function codeOf(WP_REST_Response $answer): array
    {
        $body = $this->body($answer);
        $this->assertFalse($body['success']);

        return [(string) ($body['code'] ?? ''), $answer->get_status()];
    }

    /**
     * The pack import jobs waiting or running.
     */
    private function openJobs(): int
    {
        $db = $this->db();

        return (int) $db->get_var($db->prepare(
            'SELECT COUNT(*) FROM %i WHERE type = %s AND status IN (%s, %s)',
            $db->prefix . 'quelora_jobs',
            PackImportJob::TYPE,
            'pending',
            'running'
        ));
    }

    /**
     * The shop's items by name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function itemsByName(): array
    {
        $db = $this->db();
        $rows = $db->get_results(
            $db->prepare(
                'SELECT * FROM %i ORDER BY name',
                $this->gamificationTables->name(GamificationTables::SHOP_ITEMS)
            ),
            ARRAY_A
        );
        $items = [];
        foreach ($rows ?: [] as $row) {
            $items[(string) $row['name']] = $row;
        }

        return $items;
    }
}
