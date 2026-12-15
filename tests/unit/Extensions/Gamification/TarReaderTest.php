<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Extensions\Gamification;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Extensions\Gamification\Packs\PackLimits;
use Quelora\Comments\Extensions\Gamification\Packs\PackRefused;
use Quelora\Comments\Extensions\Gamification\Packs\TarReader;

/**
 * The pack reader (specs/gamification.md §7.2, G28): a tar, plain or gzip-compressed, read entry by entry with every
 * header checked; and each kind of archive it refuses before anything is written.
 */
final class TarReaderTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/quelora-tar-read-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testReadsPlainAndGzipPacksWithEveryNameForm(): void
    {
        $long = 'assets/' . str_repeat('l', 120) . '.png';
        $paxLong = 'assets/' . str_repeat('p', 150) . '.png';
        $entries = [
            self::entry('./', '', '5'),
            self::entry('./manifest.json', '{"version":"1.0","items":[]}'),
            self::entry('assets/', '', '5'),
            self::entry('assets/a.png', 'AAAA'),
            self::entry('b.png', 'BB', '0', 'assets/thumbs'),
            self::entry('pax_global_header', "20 comment=ignored\n", 'g'),
            self::entry('././@LongLink', $long . "\0", 'L'),
            self::entry(substr($long, 0, 99), 'LONG'),
            self::entry('PaxHeader', self::paxRecord('path', $paxLong), 'x'),
            self::entry('short-name', 'PAX'),
        ];
        foreach ([false, true] as $gzip) {
            $path = $this->archive($entries, $gzip);
            $seen = [];
            $walk = (new TarReader($path, new PackLimits()))->walk(
                static function (string $name, int $size, \Closure $next) use (&$seen): bool {
                    $content = '';
                    while (null !== ($chunk = $next())) {
                        $content .= $chunk;
                    }
                    $seen[$name] = $content;

                    return true;
                }
            );
            $this->assertTrue($walk['complete']);
            $this->assertSame(
                [
                    'manifest.json' => '{"version":"1.0","items":[]}',
                    'assets/a.png' => 'AAAA',
                    'assets/thumbs/b.png' => 'BB',
                    $long => 'LONG',
                    $paxLong => 'PAX',
                ],
                $seen
            );
            $this->assertSame(array_map('strlen', $seen), $walk['files']);
        }
    }

    public function testAWalkStopsAndResumesAtTheNextFile(): void
    {
        $path = $this->archive([
            self::entry('one', '1'),
            self::entry('two', '2'),
            self::entry('three', '3'),
        ], true);
        $reader = new TarReader($path, new PackLimits());
        $names = [];
        $visit = static function (string $name) use (&$names): bool {
            $names[] = $name;

            return 'two' !== $name;
        };
        $first = $reader->walk($visit);
        $this->assertSame([false, 2], [$first['complete'], $first['next']]);
        $second = $reader->walk($visit, $first['next']);
        $this->assertTrue($second['complete']);
        $this->assertSame(['one', 'two', 'three'], $names);
    }

    /**
     * @return array<string, array{0: list<string>, 1: string}>
     */
    public static function refusedEntries(): array
    {
        $file = self::entry('manifest.json', '{}');

        return [
            'symbolic link' => [
                [$file, self::entry('assets/a.png', '', '2', '', '/etc/passwd')],
                PackRefused::LINK_ENTRY,
            ],
            'hard link' => [
                [$file, self::entry('assets/a.png', '', '1', '', 'manifest.json')],
                PackRefused::LINK_ENTRY,
            ],
            'GNU long link' => [[$file, self::entry('././@LongLink', '/etc/passwd', 'K')], PackRefused::LINK_ENTRY],
            'PAX link path' => [
                [$file, self::entry('PaxHeader', self::paxRecord('linkpath', '/etc'), 'x'), self::entry('a', '')],
                PackRefused::LINK_ENTRY,
            ],
            'character device' => [[$file, self::entry('dev/tty', '', '3')], PackRefused::SPECIAL_ENTRY],
            'block device' => [[$file, self::entry('dev/sda', '', '4')], PackRefused::SPECIAL_ENTRY],
            'pipe' => [[$file, self::entry('fifo', '', '6')], PackRefused::SPECIAL_ENTRY],
            'contiguous file' => [[$file, self::entry('c', 'x', '7')], PackRefused::UNSUPPORTED_ENTRY],
            'sparse file' => [[$file, self::entry('s', 'x', 'S')], PackRefused::UNSUPPORTED_ENTRY],
            'PAX sparse map' => [
                [$file, self::entry('PaxHeader', self::paxRecord('GNU.sparse.map', '0,1'), 'x'), self::entry('a', 'x')],
                PackRefused::UNSUPPORTED_ENTRY,
            ],
            'absolute path' => [[$file, self::entry('/etc/cron.d/x', 'x')], PackRefused::UNSAFE_NAME],
            'parent segment' => [[$file, self::entry('../x.png', 'x')], PackRefused::UNSAFE_NAME],
            'parent segment inside' => [[$file, self::entry('assets/../../x.png', 'x')], PackRefused::UNSAFE_NAME],
            'parent segment in a PAX path' => [
                [
                    $file,
                    self::entry('PaxHeader', self::paxRecord('path', 'assets/../../../x'), 'x'),
                    self::entry('a', 'x'),
                ],
                PackRefused::UNSAFE_NAME,
            ],
            'backslash' => [[$file, self::entry('assets\\..\\x.png', 'x')], PackRefused::UNSAFE_NAME],
            'drive letter' => [[$file, self::entry('C:x.png', 'x')], PackRefused::UNSAFE_NAME],
            'NUL in a PAX path' => [
                [$file, self::entry('PaxHeader', self::paxRecord('path', "a.png\0.php"), 'x'), self::entry('a', 'x')],
                PackRefused::UNSAFE_NAME,
            ],
            'control character' => [[$file, self::entry("a\x01.png", 'x')], PackRefused::UNSAFE_NAME],
            'not UTF-8' => [[$file, self::entry("a\xff.png", 'x')], PackRefused::UNSAFE_NAME],
            'name over 255 bytes' => [
                [
                    $file,
                    self::entry('PaxHeader', self::paxRecord('path', str_repeat('n', 256)), 'x'),
                    self::entry('a', 'x'),
                ],
                PackRefused::UNSAFE_NAME,
            ],
            'file named as the root' => [[$file, self::entry('./', 'x')], PackRefused::UNSAFE_NAME],
            'duplicate name' => [
                [$file, self::entry('a.png', 'x'), self::entry('./a.png', 'y')],
                PackRefused::DUPLICATE_NAME,
            ],
            'duplicate after normalisation' => [
                [$file, self::entry('assets//a.png', 'x'), self::entry('assets/./a.png', 'y')],
                PackRefused::DUPLICATE_NAME,
            ],
            'file over a folder' => [
                [$file, self::entry('assets/', '', '5'), self::entry('assets', 'x')],
                PackRefused::DUPLICATE_NAME,
            ],
            'size in base 256' => [
                [$file, self::entry('big', '', '0', '', '', "\x80" . str_repeat("\0", 10) . "\1")],
                PackRefused::UNSUPPORTED_ENTRY,
            ],
        ];
    }

    /**
     * @dataProvider refusedEntries
     * @param list<string> $entries
     */
    public function testRefusesUnsafeEntriesWhileWalkingHeaders(array $entries, string $reason): void
    {
        foreach ([false, true] as $gzip) {
            $this->assertRefused($reason, $this->archive($entries, $gzip));
        }
    }

    public function testRefusesTooManyEntries(): void
    {
        $entries = [];
        for ($i = 0; $i < 4; ++$i) {
            $entries[] = self::entry("f{$i}", 'x');
        }
        $this->assertRefused(PackRefused::TOO_MANY_ENTRIES, $this->archive($entries, true), new PackLimits(entries: 3));
    }

    public function testRefusesADeclaredTotalAboveTheLimitBeforeReadingIt(): void
    {
        $path = $this->archive([self::entry('a', str_repeat('a', 600)), self::entry('b', str_repeat('b', 600))], false);
        $this->assertRefused(PackRefused::UNPACKED_TOO_LARGE, $path, new PackLimits(unpackedBytes: 1000));
    }

    public function testRefusesAnArchiveBomb(): void
    {
        // 8 MiB of zeros compress to a few kilobytes: far above the ratio of an image pack.
        $path = $this->archive(
            [self::entry('manifest.json', '{}'), self::entry('zeros', str_repeat("\0", 8_388_608))],
            true
        );
        $this->assertLessThan(65_536, (int) filesize($path));
        $this->assertRefused(PackRefused::COMPRESSION_RATIO, $path, new PackLimits(ratioFloor: 1_048_576));
    }

    public function testRefusesAPackAboveTheSizeLimit(): void
    {
        $path = $this->archive([self::entry('a', str_repeat('a', 4000))], false);
        $this->assertRefused(PackRefused::PACK_TOO_LARGE, $path, new PackLimits(packBytes: 1024));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function otherFormats(): array
    {
        return [
            'ZIP' => ["PK\x03\x04" . str_repeat("\0", 600), PackRefused::NOT_A_PACK],
            'empty ZIP' => ["PK\x05\x06" . str_repeat("\0", 18), PackRefused::NOT_A_PACK],
            'bzip2' => ['BZh91AY&SY' . str_repeat("\0", 600), PackRefused::UNSUPPORTED_COMPRESSION],
            'xz' => ["\xFD7zXZ\x00" . str_repeat("\0", 600), PackRefused::UNSUPPORTED_COMPRESSION],
            'zstd' => ["\x28\xB5\x2F\xFD" . str_repeat("\0", 600), PackRefused::UNSUPPORTED_COMPRESSION],
            '7-Zip' => ["7z\xBC\xAF\x27\x1C" . str_repeat("\0", 600), PackRefused::UNSUPPORTED_COMPRESSION],
            'text' => [str_repeat('not a tar ', 200), PackRefused::NOT_A_PACK],
            'empty tar' => [str_repeat("\0", 1024), PackRefused::NOT_A_PACK],
        ];
    }

    /**
     * @dataProvider otherFormats
     */
    public function testRefusesOtherFormats(string $bytes, string $reason): void
    {
        $path = $this->dir . '/other.gpack';
        file_put_contents($path, $bytes);
        $this->assertRefused($reason, $path);
    }

    public function testRefusesDamagedArchives(): void
    {
        $entries = [self::entry('manifest.json', '{}'), self::entry('assets/a.png', str_repeat('a', 2000))];
        $tar = implode('', $entries) . str_repeat("\0", 1024);

        // A header whose checksum does not match.
        $broken = substr($tar, 0, 1024) . 'X' . substr($tar, 1025);
        $this->assertRefused(PackRefused::DAMAGED, $this->write($broken));

        // Content cut short, plain and compressed.
        $this->assertRefused(PackRefused::DAMAGED, $this->write(substr($tar, 0, 2000)));
        $gzip = (string) gzencode($tar);
        $this->assertRefused(PackRefused::DAMAGED, $this->write(substr($gzip, 0, intdiv(strlen($gzip), 2))));

        // Compressed data that is not a deflate stream.
        $deflateBroken = "\x1f\x8b\x08\x00\0\0\0\0\0\x03" . str_repeat("\xff", 600);
        $this->assertRefused(PackRefused::DAMAGED, $this->write($deflateBroken));
    }

    public function testNormalisesNames(): void
    {
        $this->assertSame('assets/a.png', TarReader::normalName('./assets//./a.png'));
        $this->assertSame('assets', TarReader::normalName('assets/'));
        $this->assertSame('', TarReader::normalName('./'));
    }

    private function assertRefused(string $reason, string $path, ?PackLimits $limits = null): void
    {
        try {
            (new TarReader($path, $limits ?? new PackLimits()))->walk(
                static function (string $name, int $size, \Closure $next): bool {
                    while (null !== $next()) {
                        // Read every byte, as an extraction does.
                    }

                    return true;
                }
            );
        } catch (PackRefused $refused) {
            $this->assertSame($reason, $refused->reason);

            return;
        }
        $this->fail("Expected the refusal {$reason}.");
    }

    /**
     * @param list<string> $entries
     */
    private function archive(array $entries, bool $gzip): string
    {
        $tar = implode('', $entries) . str_repeat("\0", 1024);

        return $this->write($gzip ? (string) gzencode($tar, 9) : $tar);
    }

    private function write(string $bytes): string
    {
        $path = $this->dir . '/' . bin2hex(random_bytes(4)) . '.gpack';
        file_put_contents($path, $bytes);

        return $path;
    }

    /**
     * One entry: a POSIX ustar header and its padded content.
     */
    private static function entry(
        string $name,
        string $content,
        string $type = '0',
        string $prefix = '',
        string $link = '',
        ?string $size = null
    ): string {
        $header = str_pad($name, 100, "\0")
            . "0000644\0" . "0000000\0" . "0000000\0"
            . ($size ?? sprintf('%011o', strlen($content)) . "\0")
            . sprintf('%011o', 1767323045) . "\0"
            . '        '
            . $type
            . str_pad($link, 100, "\0")
            . "ustar\0" . '00'
            . str_repeat("\0", 32) . str_repeat("\0", 32)
            . "0000000\0" . "0000000\0"
            . str_pad($prefix, 155, "\0")
            . str_repeat("\0", 12);
        $sum = array_sum(unpack('C*', $header) ?: []);
        $header = substr_replace($header, sprintf('%06o', $sum) . "\0 ", 148, 8);
        $padding = (512 - strlen($content) % 512) % 512;

        return $header . $content . str_repeat("\0", $padding);
    }

    /**
     * One PAX record.
     */
    private static function paxRecord(string $key, string $value): string
    {
        $body = " {$key}={$value}\n";
        $length = strlen($body) + 1;
        $length = strlen($body) + strlen((string) $length);

        return $length . $body;
    }
}
