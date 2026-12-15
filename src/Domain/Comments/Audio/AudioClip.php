<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Comments\Audio;

/**
 * A recording as a comment request sends it (plan specs/audio-comments.md §4.1, §7.2): base64 of a WebM file, at most
 * 2 MiB decoded. A `data:audio/webm…;base64,` prefix is accepted and dropped; nothing is decoded beyond the header
 * check, and the server never transcodes.
 *
 * @immutable
 */
final class AudioClip
{
    /** The largest recording accepted, decoded bytes. */
    public const MAX_BYTES = 2097152;

    /** The EBML magic number every WebM file starts with. */
    private const EBML_MAGIC = "\x1A\x45\xDF\xA3";

    /** The bytes the WebM DocType must appear in. */
    private const HEADER_BYTES = 64;

    /**
     * @param string $base64 The recording, base64 without a prefix.
     * @param int    $bytes  The decoded size.
     * @param string $seal   The seal it was checked against, lowercase hex; empty until AudioCheck checked it.
     */
    private function __construct(public string $base64, public int $bytes, public string $seal = '')
    {
    }

    /**
     * This recording with the seal it was checked against.
     */
    public function sealed(string $seal): self
    {
        return new self($this->base64, $this->bytes, strtolower($seal));
    }

    /**
     * The recording of a request's `audio`, or null when it is not a WebM file in base64 within the size limit.
     */
    public static function parse(mixed $audio): ?self
    {
        if (!is_string($audio) || '' === $audio) {
            return null;
        }
        $base64 = $audio;
        if (str_starts_with($audio, 'data:')) {
            $comma = strpos($audio, ',');
            $header = false === $comma ? '' : strtolower(substr($audio, 5, $comma - 5));
            if (!str_starts_with($header, 'audio/webm') || !str_ends_with($header, ';base64')) {
                return null;
            }
            $base64 = substr($audio, (int) $comma + 1);
        }
        // Size first, so an oversized body is not decoded; then the alphabet, since base64_decode() skips spaces.
        if (
            strlen($base64) > intdiv(self::MAX_BYTES + 2, 3) * 4
            || 0 === preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $base64)
        ) {
            return null;
        }
        $decoded = base64_decode($base64, true);
        if (false === $decoded || '' === $decoded || strlen($decoded) > self::MAX_BYTES) {
            return null;
        }
        $header = substr($decoded, 0, self::HEADER_BYTES);
        if (!str_starts_with($header, self::EBML_MAGIC) || !str_contains($header, 'webm')) {
            return null;
        }

        return new self($base64, strlen($decoded));
    }

    /**
     * The length estimated from the size and the bitrate (the original's `estimateWebmOpusDuration`), seconds.
     */
    public function estimatedSeconds(int $bitrate): float
    {
        return $this->bytes / (max(1, $bitrate) / 8);
    }
}
