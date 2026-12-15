<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Packs;

use Closure;

// phpcs:disable WordPress.WP.AlternativeFunctions -- streaming a large local file; WP_Filesystem cannot.

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON and to WP-CLI, never as HTML.

/**
 * Reads a pack (specs/gamification.md §7.1, §7.2): a tar archive, optionally gzip-compressed, read forwards in small
 * slices with PHP's zlib functions, so a large or hostile pack never sits in memory and nothing is ever extracted by
 * a tool that writes links or follows them (G28).
 *
 * Every header is checked before its entry is used, and a walk over the whole archive checks them all, which is what
 * the import does before it writes anything (PackImportJob): the header checksum; the entry type, regular files and
 * folders only (symbolic and hard links, devices and pipes refuse the pack, as do sparse files and the types this
 * reader does not know); the name (relative, UTF-8, no `..` segment, no `\`, no NUL or control character, at most
 * 255 bytes, unique once `.` segments and repeated slashes are removed); the count of entries; the declared total and
 * the bytes actually unpacked, against the limits; and the ratio of unpacked to packed bytes (archive bombs). ZIP,
 * bzip2, xz and zstd archives are recognised and refused with their own reason. POSIX ustar names with a prefix, PAX
 * `path` and `size` records and GNU long names are read; PAX global headers are skipped.
 */
final class TarReader
{
    private const BLOCK = 512;

    /** Packed bytes read at once: a slice of a gzip stream unpacks to at most about 16 MB. */
    private const SLICE = 16_384;

    /** Unpacked bytes handed to a visitor at once. */
    private const CHUNK = 65_536;

    /** Largest PAX or GNU long-name header read. */
    private const META_BYTES = 65_536;

    /** @var resource|null */
    private $handle = null;

    private ?\InflateContext $inflate = null;

    private string $buffer = '';

    private int $position = 0;

    private int $packed = 0;

    private int $unpacked = 0;

    private bool $exhausted = false;

    /**
     * @param string $path The pack's file.
     */
    public function __construct(private string $path, private PackLimits $limits)
    {
    }

    /**
     * Walks the archive from its start, checking every header, and hands each regular file from the `$skip`-th on to
     * `$visit` with a reader of its content (each call answers the next slice, null at the end). Content a visitor
     * does not read is skipped. A visitor that answers false stops the walk there.
     *
     * @param (Closure(string, int, Closure(): ?string): bool)|null $visit Receives the normalised name, the size and
     *                                                                      the content's reader; null only checks.
     * @param int $skip Regular files to pass over before the first visit (a walk resumed after a stop).
     * @return array{files: array<string, int>, next: int, complete: bool} The regular files met (name => size), the
     *     index of the next file to visit, and whether the walk reached the archive's end.
     * @throws PackRefused When the archive breaks a rule of §7.2 or cannot be read.
     */
    public function walk(?Closure $visit = null, int $skip = 0): array
    {
        $this->open();
        try {
            return $this->entries($visit, $skip);
        } finally {
            $this->close();
        }
    }

    /**
     * The archive's name of a path once `.` segments and repeated slashes are removed; refuses an unsafe one.
     *
     * @throws PackRefused UNSAFE_NAME.
     */
    public static function normalName(string $name): string
    {
        if (
            '' === $name
            || strlen($name) > 255
            || !mb_check_encoding($name, 'UTF-8')
            || 1 === preg_match('/[\x00-\x1F\x7F\\\\]/', $name)
            || '/' === $name[0]
            || 1 === preg_match('/^[A-Za-z]:/', $name)
        ) {
            throw PackRefused::because(PackRefused::UNSAFE_NAME);
        }
        $parts = [];
        foreach (explode('/', $name) as $segment) {
            if ('..' === $segment) {
                throw PackRefused::because(PackRefused::UNSAFE_NAME);
            }
            if ('' !== $segment && '.' !== $segment) {
                $parts[] = $segment;
            }
        }

        return implode('/', $parts);
    }

    /**
     * @param (Closure(string, int, Closure(): ?string): bool)|null $visit
     * @return array{files: array<string, int>, next: int, complete: bool}
     * @throws PackRefused
     */
    private function entries(?Closure $visit, int $skip): array
    {
        $files = [];
        $folders = [];
        $entries = 0;
        $declared = 0;
        $index = 0;
        $pax = [];
        $longName = null;
        while (true) {
            $header = $this->block();
            if (null === $header) {
                // The end without the two empty blocks: accepted once something was read, as GNU tar does.
                if (0 === $entries) {
                    throw PackRefused::because(PackRefused::NOT_A_PACK);
                }
                break;
            }
            if (str_repeat("\0", self::BLOCK) === $header) {
                if (0 === $entries) {
                    throw PackRefused::because(PackRefused::NOT_A_PACK);
                }
                break;
            }
            if (!self::checksumMatches($header)) {
                throw PackRefused::because(0 === $entries ? PackRefused::NOT_A_PACK : PackRefused::DAMAGED);
            }
            if (++$entries > $this->limits->entries) {
                throw PackRefused::because(PackRefused::TOO_MANY_ENTRIES);
            }
            $type = $header[156];
            $size = self::number(substr($header, 124, 12));
            switch ($type) {
                case 'x':
                    $pax = self::pax($this->meta($size));
                    continue 2;
                case 'g':
                    $this->meta($size);
                    continue 2;
                case 'L':
                    $longName = rtrim($this->meta($size), "\0");
                    continue 2;
                case '1':
                case '2':
                case 'K':
                    throw PackRefused::because(PackRefused::LINK_ENTRY);
                case '3':
                case '4':
                case '6':
                    throw PackRefused::because(PackRefused::SPECIAL_ENTRY);
                case '0':
                case "\0":
                case '5':
                    break;
                default:
                    throw PackRefused::because(PackRefused::UNSUPPORTED_ENTRY);
            }
            if (isset($pax['linkpath'])) {
                throw PackRefused::because(PackRefused::LINK_ENTRY);
            }
            $name = $pax['path'] ?? $longName ?? self::headerName($header);
            if (isset($pax['size'])) {
                $size = (int) $pax['size'];
            }
            $pax = [];
            $longName = null;
            $normal = self::normalName($name);
            if ('5' === $type) {
                if ('' !== $normal) {
                    if (isset($files[$normal])) {
                        throw PackRefused::because(PackRefused::DUPLICATE_NAME);
                    }
                    $folders[$normal] = true;
                }
                $this->skip(self::padded($size));
                continue;
            }
            if ('' === $normal) {
                throw PackRefused::because(PackRefused::UNSAFE_NAME);
            }
            if (isset($files[$normal]) || isset($folders[$normal])) {
                throw PackRefused::because(PackRefused::DUPLICATE_NAME);
            }
            $declared += $size;
            if ($declared > $this->limits->unpackedBytes) {
                throw PackRefused::because(PackRefused::UNPACKED_TOO_LARGE);
            }
            $files[$normal] = $size;
            if (null === $visit || $index++ < $skip) {
                $this->skip(self::padded($size));
                continue;
            }
            $left = $size;
            $reader = function () use (&$left): ?string {
                if ($left <= 0) {
                    return null;
                }
                $data = $this->take(min(self::CHUNK, $left));
                $left -= strlen($data);

                return $data;
            };
            $more = $visit($normal, $size, $reader);
            $this->skip($left + self::padded($size) - $size);
            if (!$more) {
                return ['files' => $files, 'next' => $index, 'complete' => false];
            }
        }

        return ['files' => $files, 'next' => $index, 'complete' => true];
    }

    /**
     * Opens the file and recognises its compression.
     *
     * @throws PackRefused
     */
    private function open(): void
    {
        $this->buffer = '';
        $this->position = 0;
        $this->packed = 0;
        $this->unpacked = 0;
        $this->exhausted = false;
        $this->inflate = null;
        $size = is_file($this->path) ? filesize($this->path) : false;
        $handle = false === $size ? false : @fopen($this->path, 'rb');
        if (false === $handle) {
            throw PackRefused::because(PackRefused::STORAGE);
        }
        $this->handle = $handle;
        if ($size > $this->limits->packBytes) {
            throw PackRefused::because(PackRefused::PACK_TOO_LARGE);
        }
        $magic = (string) fread($handle, 6);
        rewind($handle);
        if (str_starts_with($magic, "\x1f\x8b")) {
            $inflate = inflate_init(ZLIB_ENCODING_GZIP);
            if (false === $inflate) {
                throw PackRefused::because(PackRefused::STORAGE);
            }
            $this->inflate = $inflate;
        } elseif (str_starts_with($magic, "PK\x03\x04") || str_starts_with($magic, "PK\x05\x06")) {
            throw PackRefused::because(PackRefused::NOT_A_PACK);
        } elseif (
            str_starts_with($magic, 'BZh')
            || str_starts_with($magic, "\xFD7zXZ\x00")
            || str_starts_with($magic, "\x28\xB5\x2F\xFD")
            || str_starts_with($magic, "7z\xBC\xAF\x27\x1C")
        ) {
            throw PackRefused::because(PackRefused::UNSUPPORTED_COMPRESSION);
        }
    }

    private function close(): void
    {
        if (null !== $this->handle) {
            fclose($this->handle);
        }
        $this->handle = null;
        $this->inflate = null;
        $this->buffer = '';
        $this->position = 0;
    }

    /**
     * The next header block, or null at the archive's end.
     *
     * @throws PackRefused
     */
    private function block(): ?string
    {
        $this->fill(self::BLOCK);
        if (strlen($this->buffer) - $this->position < self::BLOCK) {
            if (strlen($this->buffer) === $this->position) {
                return null;
            }
            throw PackRefused::because(PackRefused::DAMAGED);
        }

        return $this->take(self::BLOCK);
    }

    /**
     * The content of a PAX or GNU header entry, and its padding skipped.
     *
     * @throws PackRefused
     */
    private function meta(int $size): string
    {
        if ($size > self::META_BYTES) {
            throw PackRefused::because(PackRefused::UNSUPPORTED_ENTRY);
        }
        $data = $this->take($size);
        $this->skip(self::padded($size) - $size);

        return $data;
    }

    /**
     * Exactly `$length` unpacked bytes.
     *
     * @throws PackRefused DAMAGED when the archive ends first.
     */
    private function take(int $length): string
    {
        if ($length <= 0) {
            return '';
        }
        $this->fill($length);
        if (strlen($this->buffer) - $this->position < $length) {
            throw PackRefused::because(PackRefused::DAMAGED);
        }
        $data = substr($this->buffer, $this->position, $length);
        $this->position += $length;
        $this->compact();

        return $data;
    }

    /**
     * Passes over `$length` unpacked bytes.
     *
     * @throws PackRefused
     */
    private function skip(int $length): void
    {
        while ($length > 0) {
            $available = strlen($this->buffer) - $this->position;
            if (0 === $available && null === $this->inflate && null !== $this->handle) {
                // A plain tar: seek instead of reading; a cut archive shows at the next read.
                fseek($this->handle, $length, SEEK_CUR);
                $this->packed += $length;
                $this->count($length);

                return;
            }
            if (0 === $available) {
                $this->fill(min($length, self::CHUNK));
                $available = strlen($this->buffer) - $this->position;
                if (0 === $available) {
                    throw PackRefused::because(PackRefused::DAMAGED);
                }
            }
            $step = min($length, $available);
            $this->position += $step;
            $length -= $step;
            $this->compact();
        }
    }

    /**
     * Unpacks until `$length` bytes wait in the buffer or the file ends.
     *
     * @throws PackRefused
     */
    private function fill(int $length): void
    {
        while (strlen($this->buffer) - $this->position < $length && !$this->exhausted && null !== $this->handle) {
            $chunk = (string) fread($this->handle, self::SLICE);
            if ('' === $chunk) {
                $this->exhausted = true;
                if (null !== $this->inflate && ZLIB_STREAM_END !== inflate_get_status($this->inflate)) {
                    throw PackRefused::because(PackRefused::DAMAGED);
                }
                break;
            }
            $this->packed += strlen($chunk);
            if (null === $this->inflate) {
                $data = $chunk;
            } else {
                if (ZLIB_STREAM_END === inflate_get_status($this->inflate)) {
                    // Data after the gzip stream: not read (the tar inside ends before it, or is cut short).
                    $this->exhausted = true;
                    break;
                }
                $data = @inflate_add($this->inflate, $chunk, ZLIB_SYNC_FLUSH);
                if (false === $data) {
                    throw PackRefused::because(PackRefused::DAMAGED);
                }
            }
            $this->count(strlen($data));
            $this->buffer .= $data;
        }
    }

    /**
     * Counts unpacked bytes against the limits.
     *
     * @throws PackRefused
     */
    private function count(int $bytes): void
    {
        $this->unpacked += $bytes;
        // The tar's own blocks (headers, padding, the end) come on top of the entries' sizes.
        if ($this->unpacked > $this->limits->unpackedBytes + 16 * self::BLOCK * max(1, $this->limits->entries)) {
            throw PackRefused::because(PackRefused::UNPACKED_TOO_LARGE);
        }
        if (
            $this->unpacked > $this->limits->ratioFloor
            && $this->unpacked > $this->limits->ratio * max(1, $this->packed)
        ) {
            throw PackRefused::because(PackRefused::COMPRESSION_RATIO);
        }
    }

    private function compact(): void
    {
        if ($this->position > self::CHUNK) {
            $this->buffer = substr($this->buffer, $this->position);
            $this->position = 0;
        }
    }

    /**
     * Whether a header's checksum is right (unsigned, or signed as some old writers made it).
     */
    private static function checksumMatches(string $header): bool
    {
        $field = trim(substr($header, 148, 8), " \0");
        if ('' === $field || 1 !== preg_match('/^[0-7]+$/D', $field)) {
            return false;
        }
        $expected = (int) octdec($field);
        $blank = substr_replace($header, '        ', 148, 8);
        $unsigned = array_sum(unpack('C*', $blank) ?: []);
        $signed = array_sum(unpack('c*', $blank) ?: []);

        return $expected === $unsigned || $expected === $signed;
    }

    /**
     * A numeric header field (octal); the base-256 form only holds sizes far above the limits.
     *
     * @throws PackRefused
     */
    private static function number(string $field): int
    {
        if ('' !== $field && 0 !== (ord($field[0]) & 0x80)) {
            throw PackRefused::because(PackRefused::UNSUPPORTED_ENTRY);
        }
        $digits = trim($field, " \0");
        if ('' === $digits) {
            return 0;
        }
        if (1 !== preg_match('/^[0-7]+$/D', $digits)) {
            throw PackRefused::because(PackRefused::DAMAGED);
        }

        return (int) octdec($digits);
    }

    /**
     * The name of a header: the POSIX prefix and name, up to their first NUL.
     */
    private static function headerName(string $header): string
    {
        $name = self::field(substr($header, 0, 100));
        if ("ustar\0" === substr($header, 257, 6)) {
            $prefix = self::field(substr($header, 345, 155));
            if ('' !== $prefix) {
                $name = $prefix . '/' . $name;
            }
        }

        return $name;
    }

    private static function field(string $raw): string
    {
        $end = strpos($raw, "\0");

        return false === $end ? $raw : substr($raw, 0, $end);
    }

    /**
     * The records of a PAX header that matter here (`path`, `size`, `linkpath`); sparse files are refused.
     *
     * @return array<string, string>
     * @throws PackRefused
     */
    private static function pax(string $data): array
    {
        $records = [];
        $at = 0;
        $length = strlen($data);
        while ($at < $length) {
            if ("\0" === $data[$at]) {
                break;
            }
            $space = strpos($data, ' ', $at);
            $size = false === $space ? '' : substr($data, $at, $space - $at);
            if (1 !== preg_match('/^[1-9][0-9]{0,6}$/D', $size) || $at + (int) $size > $length) {
                throw PackRefused::because(PackRefused::DAMAGED);
            }
            $record = substr($data, (int) $space + 1, $at + (int) $size - (int) $space - 1);
            $at += (int) $size;
            if (!str_ends_with($record, "\n") || false === strpos($record, '=')) {
                throw PackRefused::because(PackRefused::DAMAGED);
            }
            [$key, $value] = explode('=', substr($record, 0, -1), 2);
            if (str_starts_with($key, 'GNU.sparse.')) {
                throw PackRefused::because(PackRefused::UNSUPPORTED_ENTRY);
            }
            if ('size' === $key && 1 !== preg_match('/^[0-9]{1,18}$/D', $value)) {
                throw PackRefused::because(PackRefused::DAMAGED);
            }
            if (in_array($key, ['path', 'size', 'linkpath'], true)) {
                $records[$key] = $value;
            }
        }

        return $records;
    }

    /**
     * A size rounded up to whole blocks.
     */
    private static function padded(int $size): int
    {
        return (int) (ceil($size / self::BLOCK) * self::BLOCK);
    }
}
