<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Notices;

/**
 * The "What's new" of the admin app (decision D102): the newest entries of the changelog the plugin ships in its
 * `readme.txt` (`== Changelog ==`, one `= <version> =` heading per release and `*` items under it). Read from the
 * bundled file only when the dialog opens; nothing is fetched from anywhere.
 *
 * Items are plain text: WordPress.org's readme markup (`**bold**`, links) is shown as written, never as HTML.
 */
final class WhatsNew
{
    /** Releases shown at most. */
    public const RELEASES = 3;

    /** Items of one release shown at most. */
    private const ITEMS = 30;

    /**
     * @param string $readme The path of the plugin's `readme.txt`.
     */
    public function __construct(private string $readme)
    {
    }

    /**
     * The newest releases of the changelog, newest first, each with its items.
     *
     * @return list<array{version: string, items: list<string>}>
     */
    public function releases(int $limit = self::RELEASES): array
    {
        if (!is_file($this->readme) || !is_readable($this->readme)) {
            return [];
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the bundled readme.
        $text = file_get_contents($this->readme);

        return false === $text ? [] : self::parse($text, $limit);
    }

    /**
     * The releases of a readme's changelog.
     *
     * @return list<array{version: string, items: list<string>}>
     */
    public static function parse(string $readme, int $limit = self::RELEASES): array
    {
        $releases = [];
        foreach (self::sections($readme) as $version => $lines) {
            $items = array_slice(self::items($lines), 0, self::ITEMS);
            if ([] !== $items) {
                $releases[] = ['version' => mb_substr((string) $version, 0, 40), 'items' => $items];
            }
        }

        return array_slice($releases, 0, max(0, $limit));
    }

    /**
     * The lines under each `= version =` heading of the `== Changelog ==` section, in the readme's order.
     *
     * @return array<string, list<string>>
     */
    private static function sections(string $readme): array
    {
        $sections = [];
        $inside = false;
        $version = null;
        foreach (preg_split('/\r\n|\r|\n/', $readme) ?: [] as $line) {
            if (1 === preg_match('/^==\s*(.+?)\s*==\s*$/', $line, $section)) {
                $inside = 0 === strcasecmp($section[1], 'Changelog');
                $version = null;
            } elseif ($inside && 1 === preg_match('/^=\s*(.+?)\s*=\s*$/', $line, $heading)) {
                $version = $heading[1];
                $sections[$version] ??= [];
            } elseif ($inside && null !== $version) {
                $sections[$version][] = $line;
            }
        }

        return $sections;
    }

    /**
     * The items of a release: `*` or `-` bullets, a wrapped line joined to its item, blank lines ending one.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    private static function items(array $lines): array
    {
        $items = [];
        $open = false;
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ('' === $trimmed) {
                $open = false;
            } elseif (1 === preg_match('/^[*-]\s+(.*)$/', $trimmed, $bullet)) {
                $items[] = $bullet[1];
                $open = true;
            } elseif ($open) {
                $items[count($items) - 1] .= ' ' . $trimmed;
            } else {
                $items[] = $trimmed;
                $open = true;
            }
        }

        return array_values(array_map(static fn (string $item): string => mb_substr($item, 0, 1000), $items));
    }
}
