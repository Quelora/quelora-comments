<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

/**
 * Writes the package's ZIP one entry at a time, appending to the archive, so each export job adds one file and the
 * archive is never rewritten (PHP's `ZipArchive` copies every earlier entry again whenever it reopens an archive to
 * add one). Needs no `zip` extension: entries are deflated with zlib when it is loaded, stored otherwise; names are
 * UTF-8; no ZIP64, so an entry or the archive is limited to 4 GiB, far above a comment site's package.
 *
 * Each call first cuts the archive back to the offset where its entry starts, so a call retried after a failure
 * part-way writes the same bytes again.
 *
 * @phpstan-type ZipEntry array{
 *     name: string, crc: int, compressed: int, size: int, offset: int, method: int, end: int
 * }
 */
final class ZipWriter
{
    private const LIMIT = 0xFFFFFFFF;

    private const CHUNK = 1048576;

    private const STORE = 0;

    private const DEFLATE = 8;

    /** General purpose flag 11: the name is UTF-8. */
    private const UTF8 = 0x0800;

    /**
     * Appends a file as an entry at `$offset`; returns the entry, whose `end` is where the next one starts.
     *
     * @param string $archive The archive's path (created by the first entry).
     * @param int    $offset  Where the entry starts: 0 for the first, the previous entry's `end` after.
     * @param string $file    The file's path.
     * @param string $name    The entry's name.
     * @param int    $time    Unix time of the entry.
     * @return ZipEntry
     * @throws ExportFailure When a file cannot be read or written, or is too large for the format.
     */
    public function add(string $archive, int $offset, string $file, string $name, int $time): array
    {
        $size = is_file($file) ? filesize($file) : false;
        $crc = is_file($file) ? hash_file('crc32b', $file) : false;
        if (false === $size || false === $crc) {
            throw ExportFailure::because('An export file cannot be read.');
        }
        if ($size > self::LIMIT || $offset > self::LIMIT) {
            throw ExportFailure::because('The export package is too large for the ZIP format.');
        }
        $method = function_exists('deflate_init') ? self::DEFLATE : self::STORE;
        $crc = (int) hexdec($crc);

        $out = $this->open($archive, $offset);
        try {
            $header = $this->localHeader($name, $crc, 0, $size, $method, $time);
            $this->write($out, $header);
            $compressed = $this->copy($file, $out, $method);
            if ($offset + strlen($header) + $compressed > self::LIMIT) {
                throw ExportFailure::because('The export package is too large for the ZIP format.');
            }
            // The compressed size is known only now: rewrite the header's field (offset 18).
            if (0 !== fseek($out, $offset + 18)) {
                throw ExportFailure::because('The export package cannot be written.');
            }
            $this->write($out, pack('V', $compressed));
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions -- streaming a large file.
            fclose($out);
        }

        return [
            'name' => $name,
            'crc' => $crc,
            'compressed' => $compressed,
            'size' => $size,
            'offset' => $offset,
            'method' => $method,
            'end' => $offset + strlen($header) + $compressed,
        ];
    }

    /**
     * Writes the central directory of the entries at `$offset` (the last entry's `end`) and ends the archive.
     *
     * @param list<ZipEntry> $entries
     * @return int The archive's length.
     * @throws ExportFailure When the archive cannot be written.
     */
    public function finish(string $archive, int $offset, array $entries, int $time): int
    {
        $directory = '';
        foreach ($entries as $entry) {
            [$dosTime, $dosDate] = self::dos($time);
            $directory .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50,
                20,
                20,
                self::UTF8,
                $entry['method'],
                $dosTime,
                $dosDate,
                $entry['crc'],
                $entry['compressed'],
                $entry['size'],
                strlen($entry['name']),
                0,
                0,
                0,
                0,
                0,
                $entry['offset']
            ) . $entry['name'];
        }
        $end = pack('VvvvvVVv', 0x06054b50, 0, 0, count($entries), count($entries), strlen($directory), $offset, 0);
        if ($offset + strlen($directory) + strlen($end) > self::LIMIT) {
            throw ExportFailure::because('The export package is too large for the ZIP format.');
        }
        $out = $this->open($archive, $offset);
        try {
            $this->write($out, $directory . $end);
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions -- see add().
            fclose($out);
        }

        return $offset + strlen($directory) + strlen($end);
    }

    /**
     * Opens the archive for writing at `$offset`, cutting anything after it.
     *
     * @return resource
     * @throws ExportFailure
     */
    private function open(string $archive, int $offset)
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions -- streaming a large file; WP_Filesystem cannot seek.
        $handle = @fopen($archive, 'c+b');
        if (false === $handle || !ftruncate($handle, $offset) || 0 !== fseek($handle, $offset)) {
            throw ExportFailure::because('The export package cannot be written.');
        }

        return $handle;
    }

    /**
     * Copies a file into the archive, deflated or stored; returns the bytes written.
     *
     * @param resource $out
     * @throws ExportFailure
     */
    private function copy(string $file, $out, int $method): int
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions -- streaming a large file.
        $in = @fopen($file, 'rb');
        if (false === $in) {
            throw ExportFailure::because('An export file cannot be read.');
        }
        $context = self::DEFLATE === $method ? deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]) : false;
        $written = 0;
        try {
            while (!feof($in)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions -- see above.
                $chunk = fread($in, self::CHUNK);
                if (false === $chunk) {
                    throw ExportFailure::because('An export file cannot be read.');
                }
                $data = false === $context ? $chunk : deflate_add($context, $chunk, ZLIB_NO_FLUSH);
                $written += $this->write($out, (string) $data);
            }
            if (false !== $context) {
                $written += $this->write($out, (string) deflate_add($context, '', ZLIB_FINISH));
            }
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions -- see above.
            fclose($in);
        }

        return $written;
    }

    /**
     * @param resource $out
     * @throws ExportFailure
     */
    private function write($out, string $data): int
    {
        if ('' === $data) {
            return 0;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions -- see add().
        $written = fwrite($out, $data);
        if (strlen($data) !== $written) {
            throw ExportFailure::because('The export package cannot be written.');
        }

        return $written;
    }

    private function localHeader(string $name, int $crc, int $compressed, int $size, int $method, int $time): string
    {
        [$dosTime, $dosDate] = self::dos($time);

        return pack(
            'VvvvvvVVVvv',
            0x04034b50,
            20,
            self::UTF8,
            $method,
            $dosTime,
            $dosDate,
            $crc,
            $compressed,
            $size,
            strlen($name),
            0
        ) . $name;
    }

    /**
     * MS-DOS time and date of a Unix time, in UTC (the format has no zone).
     *
     * @return array{int, int}
     */
    private static function dos(int $time): array
    {
        $parts = explode(' ', gmdate('Y n j G i s', $time));
        [$year, $month, $day, $hour, $minute, $second] = array_map('intval', $parts);

        return [
            ($hour << 11) | ($minute << 5) | intdiv($second, 2),
            (max(0, $year - 1980) << 9) | ($month << 5) | $day,
        ];
    }
}
