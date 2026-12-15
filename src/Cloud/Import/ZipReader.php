<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

// phpcs:disable WordPress.WP.AlternativeFunctions -- streaming a large local file; WP_Filesystem cannot.

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages for JSON and logs, not HTML.

/**
 * Reads a migration package's ZIP with PHP's zlib functions only (ZipArchive is not always installed, D121): its
 * central directory, and one entry at a time streamed to a file in small slices, its size, CRC-32 and SHA-256 checked
 * on the way, so a large or hostile archive never sits in memory. Stored and deflated entries; not ZIP64, encrypted
 * or split archives (the plugin's own writer makes none either).
 *
 * @phpstan-type ZipEntryInfo array{name: string, method: int, flags: int, crc: int, compressed: int, size: int,
 *     offset: int}
 */
final class ZipReader
{
    private const END = 0x06054b50;

    private const CENTRAL = 0x02014b50;

    private const LOCAL = 0x04034b50;

    /** Compressed bytes read per slice: a slice inflates to at most about 32 MB. */
    private const SLICE = 32_768;

    /** @var array<string, ZipEntryInfo>|null */
    private ?array $entries = null;

    /**
     * @param string $path The archive's path.
     */
    public function __construct(private string $path)
    {
    }

    /**
     * The entries by name.
     *
     * @return array<string, ZipEntryInfo>
     * @throws InvalidPackage When the file is not a ZIP this reader takes.
     */
    public function entries(): array
    {
        if (null !== $this->entries) {
            return $this->entries;
        }
        $handle = @fopen($this->path, 'rb');
        if (false === $handle) {
            throw new InvalidPackage('unreadable', 'The package cannot be read.');
        }
        try {
            $size = (int) fstat($handle)['size'];
            $tail = min($size, 65_557);
            fseek($handle, $size - $tail);
            $data = (string) fread($handle, $tail);
            $at = strrpos($data, pack('V', self::END));
            if (false === $at || strlen($data) - $at < 22) {
                throw new InvalidPackage('not_zip', 'The file is not a ZIP archive.');
            }
            /** @var array{count: int, cdSize: int, cdOffset: int} $end */
            $end = unpack('vdisk/vcdDisk/vdiskCount/vcount/VcdSize/VcdOffset', substr($data, $at + 4, 16));
            if (
                0xFFFF === $end['count'] || 0xFFFFFFFF === $end['cdOffset']
                || $end['cdOffset'] + $end['cdSize'] > $size
            ) {
                throw new InvalidPackage('not_zip', 'The ZIP archive is too large or damaged (ZIP64 is not read).');
            }
            fseek($handle, $end['cdOffset']);
            $directory = (string) fread($handle, $end['cdSize']);
        } finally {
            fclose($handle);
        }

        $entries = [];
        $position = 0;
        for ($i = 0; $i < $end['count']; ++$i) {
            if (strlen($directory) < $position + 46) {
                throw new InvalidPackage('not_zip', 'The ZIP archive\'s directory is damaged.');
            }
            /**
             * @var array{signature: int, flags: int, method: int, crc: int, compressed: int, size: int,
             *     nameLength: int, extraLength: int, commentLength: int, offset: int} $header
             */
            $header = unpack(
                'Vsignature/vmade/vneeded/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vnameLength/'
                . 'vextraLength/vcommentLength/vdisk/vinternal/Vexternal/Voffset',
                substr($directory, $position, 46)
            );
            if (self::CENTRAL !== $header['signature']) {
                throw new InvalidPackage('not_zip', 'The ZIP archive\'s directory is damaged.');
            }
            $name = substr($directory, $position + 46, $header['nameLength']);
            $position += 46 + $header['nameLength'] + $header['extraLength'] + $header['commentLength'];
            if (0xFFFFFFFF === $header['size'] || 0xFFFFFFFF === $header['compressed']) {
                throw new InvalidPackage('not_zip', 'The ZIP archive is too large (ZIP64 is not read).');
            }
            $entries[$name] = [
                'name' => $name,
                'method' => $header['method'],
                'flags' => $header['flags'],
                'crc' => $header['crc'],
                'compressed' => $header['compressed'],
                'size' => $header['size'],
                'offset' => $header['offset'],
            ];
        }

        return $this->entries = $entries;
    }

    /**
     * Whether the archive has the entry.
     *
     * @throws InvalidPackage
     */
    public function has(string $name): bool
    {
        return isset($this->entries()[$name]);
    }

    /**
     * A small entry's content (the manifest).
     *
     * @throws InvalidPackage When it is missing, larger than `$max` or damaged.
     */
    public function read(string $name, int $max): string
    {
        $entry = $this->entries()[$name] ?? null;
        if (null === $entry) {
            throw new InvalidPackage('missing_file', "The package has no {$name}.");
        }
        if ($entry['size'] > $max) {
            throw new InvalidPackage('invalid_manifest', "{$name} is too large.");
        }
        $out = fopen('php://memory', 'w+b');
        if (false === $out) {
            throw new InvalidPackage('unreadable', 'The package cannot be read.');
        }
        try {
            $this->copy($entry, $out);
            rewind($out);

            return (string) stream_get_contents($out);
        } finally {
            fclose($out);
        }
    }

    /**
     * Writes an entry to a file; returns its SHA-256, its length and its lines (documents).
     *
     * @return array{sha256: string, bytes: int, lines: int}
     * @throws InvalidPackage When it is missing or damaged (size, CRC-32), or cannot be written.
     */
    public function extract(string $name, string $target): array
    {
        $entry = $this->entries()[$name] ?? null;
        if (null === $entry) {
            throw new InvalidPackage('missing_file', "The package has no {$name}.");
        }
        $out = @fopen($target, 'wb');
        if (false === $out) {
            throw new InvalidPackage('unwritable', 'A package file cannot be written.');
        }
        try {
            return $this->copy($entry, $out);
        } finally {
            fclose($out);
        }
    }

    /**
     * Streams an entry's content to a stream.
     *
     * @param ZipEntryInfo $entry
     * @param resource     $out
     * @return array{sha256: string, bytes: int, lines: int}
     * @throws InvalidPackage
     */
    private function copy(array $entry, $out): array
    {
        $name = $entry['name'];
        if (0 !== ($entry['flags'] & 1) || !in_array($entry['method'], [0, 8], true)) {
            throw new InvalidPackage('not_zip', "{$name} is encrypted or compressed in a way this site cannot read.");
        }
        $in = @fopen($this->path, 'rb');
        if (false === $in) {
            throw new InvalidPackage('unreadable', 'The package cannot be read.');
        }
        try {
            fseek($in, $entry['offset']);
            /** @var array{signature: int, nameLength: int, extraLength: int}|false $local */
            $local = unpack('Vsignature/x22/vnameLength/vextraLength', (string) fread($in, 30));
            if (false === $local || self::LOCAL !== $local['signature']) {
                throw new InvalidPackage('damaged', "{$name} is damaged in the package.");
            }
            fseek($in, $entry['offset'] + 30 + $local['nameLength'] + $local['extraLength']);
            $inflate = 8 === $entry['method'] ? inflate_init(ZLIB_ENCODING_RAW) : null;
            if (false === $inflate) {
                throw new InvalidPackage('unreadable', 'The package cannot be read.');
            }
            $sha = hash_init('sha256');
            $crc = hash_init('crc32b');
            $bytes = 0;
            $lines = 0;
            $last = "\n";
            $left = $entry['compressed'];
            while ($left > 0 || null !== $inflate) {
                $chunk = $left > 0 ? (string) fread($in, min(self::SLICE, $left)) : '';
                if ($left > 0 && '' === $chunk) {
                    throw new InvalidPackage('damaged', "{$name} is cut short in the package.");
                }
                $left -= strlen($chunk);
                if (null === $inflate) {
                    $data = $chunk;
                } else {
                    $data = @inflate_add($inflate, $chunk, $left > 0 ? ZLIB_SYNC_FLUSH : ZLIB_FINISH);
                    if (false === $data) {
                        throw new InvalidPackage('damaged', "{$name} is damaged in the package.");
                    }
                    if (0 === $left) {
                        $inflate = null;
                    }
                }
                if ('' === $data) {
                    continue;
                }
                $bytes += strlen($data);
                if ($bytes > $entry['size']) {
                    throw new InvalidPackage('damaged', "{$name} is larger than the package says.");
                }
                hash_update($sha, $data);
                hash_update($crc, $data);
                $lines += substr_count($data, "\n");
                $last = substr($data, -1);
                if (false === fwrite($out, $data)) {
                    throw new InvalidPackage('unwritable', 'A package file cannot be written.');
                }
            }
        } finally {
            fclose($in);
        }
        if ($bytes !== $entry['size'] || hash_final($crc) !== sprintf('%08x', $entry['crc'])) {
            throw new InvalidPackage('damaged', "{$name} is damaged in the package (size or CRC-32).");
        }

        return ['sha256' => hash_final($sha), 'bytes' => $bytes, 'lines' => $lines + ("\n" === $last ? 0 : 1)];
    }
}
