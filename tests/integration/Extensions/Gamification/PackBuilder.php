<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

/**
 * Builds `.gpack` archives for the tests: POSIX ustar entries of any type and name, gzip-compressed or not, so a test
 * can make a valid pack as well as each malicious one.
 */
final class PackBuilder
{
    /** @var list<string> */
    private array $entries = [];

    /**
     * A valid pack: `manifest.json` and the files under `assets/`.
     *
     * @param array<string, mixed>  $manifest
     * @param array<string, string> $assets   Paths under `assets/` => bytes.
     */
    public static function pack(array $manifest, array $assets): self
    {
        $builder = (new self())->folder('assets/')->file('manifest.json', (string) wp_json_encode($manifest));
        foreach ($assets as $path => $bytes) {
            $builder->file('assets/' . $path, $bytes);
        }

        return $builder;
    }

    /**
     * Adds a regular file.
     */
    public function file(string $name, string $content): self
    {
        return $this->entry($name, $content, '0');
    }

    /**
     * Adds a folder.
     */
    public function folder(string $name): self
    {
        return $this->entry($name, '', '5');
    }

    /**
     * Adds an entry of any type (`2` a symbolic link, `1` a hard link, `6` a pipe…).
     */
    public function entry(string $name, string $content, string $type, string $link = ''): self
    {
        $header = str_pad($name, 100, "\0")
            . "0000644\0" . "0000000\0" . "0000000\0"
            . sprintf('%011o', strlen($content)) . "\0"
            . sprintf('%011o', 1767323045) . "\0"
            . '        '
            . $type
            . str_pad($link, 100, "\0")
            . "ustar\0" . '00'
            . str_repeat("\0", 64)
            . "0000000\0" . "0000000\0"
            . str_repeat("\0", 155 + 12);
        $sum = array_sum(unpack('C*', $header) ?: []);
        $header = substr_replace($header, sprintf('%06o', $sum) . "\0 ", 148, 8);
        $this->entries[] = $header . $content . str_repeat("\0", (512 - strlen($content) % 512) % 512);

        return $this;
    }

    /**
     * The archive's bytes.
     */
    public function bytes(bool $gzip = true): string
    {
        $tar = implode('', $this->entries) . str_repeat("\0", 1024);

        return $gzip ? (string) gzencode($tar, 6) : $tar;
    }

    /**
     * Writes the archive to a new temporary file; answers its path.
     */
    public function write(bool $gzip = true): string
    {
        $path = wp_tempnam('quelora-pack');
        file_put_contents($path, $this->bytes($gzip));

        return $path;
    }

    /**
     * A valid PNG image of this size (8-bit gray), its pixels one shade, so two shades make two different files.
     */
    public static function png(int $width = 4, int $height = 4, int $shade = 0): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data
            . pack('N', crc32($type . $data));
        $rows = str_repeat("\0" . str_repeat(chr($shade & 0xFF), $width), $height);

        return "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NN', $width, $height) . "\x08\x00\x00\x00\x00")
            . $chunk('IDAT', (string) gzcompress($rows))
            . $chunk('IEND', '');
    }

    /**
     * A manifest item of a frame.
     *
     * @return array<string, mixed>
     */
    public static function frame(string $name, string $file, int $price = 1): array
    {
        return [
            'name' => $name,
            'description' => "The {$name} frame.",
            'category' => 'COSMETIC',
            'effectType' => 'PROFILE_FRAME',
            'priceCoins' => $price,
            'type' => 'PERMANENT',
            'active' => true,
            'order' => 1,
            'assetFile' => $file,
            'thumbFile' => 'thumbs/' . $file,
            'metadata' => ['shape' => 'SQUARED'],
        ];
    }
}
