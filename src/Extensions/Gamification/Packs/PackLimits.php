<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Packs;

/**
 * The limits of a pack (specs/gamification.md §7.2). The defaults are the spec's; the tests use smaller ones.
 */
final class PackLimits
{
    /** A gibibyte. */
    public const GIB = 1_073_741_824;

    /**
     * @param int $packBytes     Largest pack file (compressed), checked when an upload or a download starts and
     *                           while it grows.
     * @param int $unpackedBytes Largest total of the entries once unpacked; the walk stops as soon as it is passed.
     * @param int $entries       Most entries (headers) in the archive.
     * @param int $manifestBytes Largest `manifest.json`.
     * @param int $imageBytes    Largest image file an item names.
     * @param int $items         Most items in the manifest.
     * @param int $ratio         Highest ratio of unpacked to packed bytes once $ratioFloor bytes are unpacked: an
     *                           archive bomb unpacks to hundreds of times its size, image packs to about once.
     * @param int $ratioFloor    Unpacked bytes below which the ratio is not checked (small text-only packs
     *                           compress well).
     */
    public function __construct(
        public int $packBytes = self::GIB,
        public int $unpackedBytes = self::GIB,
        public int $entries = 10_000,
        public int $manifestBytes = 4_194_304,
        public int $imageBytes = 10_485_760,
        public int $items = 5_000,
        public int $ratio = 100,
        public int $ratioFloor = 33_554_432
    ) {
    }
}
