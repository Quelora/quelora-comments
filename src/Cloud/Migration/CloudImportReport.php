<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Migration;

/**
 * The report of Quelora Cloud's import of the migration's package (the cloud's `import.report`), kept with the
 * hand-over and shown by the Cloud tab and WP-CLI: the counts per collection (`inserted`, `updated`, `unchanged`,
 * `removed`, `skipped`), a sample of the skipped documents (with their `line`), the collections and folders the cloud
 * did not import (`notImported`: extensions such as gamification), its warnings (settings modules it does not keep)
 * and the settings it applied or kept its own. Only those members, bounded and typed: the record is an option of the
 * site, and the text is the cloud's (shown escaped).
 */
final class CloudImportReport
{
    /** The counts of a collection, in the order shown. */
    public const COUNTS = ['inserted', 'updated', 'unchanged', 'removed', 'skipped'];

    /** At most this many collections, skipped documents, names and warnings are kept. */
    private const LIMIT = 100;

    /** At most this many characters of a name, an id or a text. */
    private const TEXT = 300;

    /**
     * The report as kept.
     *
     * @return array{collections: array<string, array<string, int>>,
     *               skipped: list<array{collection: string, id: string, reason: string, line: int|null}>,
     *               notImported: list<string>, warnings: list<string>,
     *               settings: array{applied: list<string>, keptCloud: list<string>}}
     */
    public static function of(mixed $report): array
    {
        $report = is_array($report) ? $report : [];
        $collections = [];
        foreach (is_array($report['collections'] ?? null) ? $report['collections'] : [] as $name => $counts) {
            if (!is_string($name) || !is_array($counts) || count($collections) >= self::LIMIT) {
                continue;
            }
            $row = [];
            foreach (self::COUNTS as $count) {
                $row[$count] = is_int($counts[$count] ?? null) ? max(0, $counts[$count]) : 0;
            }
            $collections[self::text($name)] = $row;
        }
        $skipped = [];
        foreach (is_array($report['skipped'] ?? null) ? $report['skipped'] : [] as $entry) {
            if (!is_array($entry) || count($skipped) >= self::LIMIT) {
                continue;
            }
            $skipped[] = [
                'collection' => self::text($entry['collection'] ?? ''),
                'id' => self::text($entry['_id'] ?? ($entry['id'] ?? '')),
                'reason' => self::text($entry['reason'] ?? ''),
                'line' => is_int($entry['line'] ?? null) ? $entry['line'] : null,
            ];
        }

        return [
            'collections' => $collections,
            'skipped' => $skipped,
            'notImported' => self::texts($report['notImported'] ?? null),
            'warnings' => self::texts($report['warnings'] ?? null),
            'settings' => [
                'applied' => self::texts($report['settings']['applied'] ?? null),
                'keptCloud' => self::texts($report['settings']['keptCloud'] ?? null),
            ],
        ];
    }

    /**
     * The counts of every collection added up.
     *
     * @param array<string, mixed> $report A report as of() keeps it.
     * @return array<string, int>
     */
    public static function totals(array $report): array
    {
        $totals = array_fill_keys(self::COUNTS, 0);
        foreach (is_array($report['collections'] ?? null) ? $report['collections'] : [] as $counts) {
            foreach (self::COUNTS as $count) {
                $totals[$count] += is_array($counts) && is_int($counts[$count] ?? null) ? $counts[$count] : 0;
            }
        }

        return $totals;
    }

    /**
     * The documents Quelora Cloud skipped: the total, the count of each collection that has some, and the reasons of
     * the report's sample grouped, most frequent first (the sample holds at most 100 entries).
     *
     * @param array<string, mixed> $report A report as of() keeps it.
     * @return array{total: int, collections: array<string, int>, reasons: array<string, int>}
     */
    public static function skipped(array $report): array
    {
        $collections = [];
        foreach (is_array($report['collections'] ?? null) ? $report['collections'] : [] as $name => $counts) {
            $count = is_array($counts) && is_int($counts['skipped'] ?? null) ? $counts['skipped'] : 0;
            if ($count > 0) {
                $collections[(string) $name] = $count;
            }
        }
        $reasons = [];
        foreach (is_array($report['skipped'] ?? null) ? $report['skipped'] : [] as $entry) {
            $reason = is_array($entry) && is_string($entry['reason'] ?? null) && '' !== $entry['reason']
                ? $entry['reason']
                : 'unknown';
            $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
        }
        arsort($reasons);

        return ['total' => array_sum($collections), 'collections' => $collections, 'reasons' => $reasons];
    }

    /**
     * skipped() as one line of English, for WP-CLI: `comments 4000, profilelikes 2 (reasons in the cloud's sample:
     * duplicate_key 95, not_in_tenant 5)`.
     *
     * @param array{total: int, collections: array<string, int>, reasons: array<string, int>} $skipped
     */
    public static function skippedText(array $skipped): string
    {
        $pairs = static function (array $counts): string {
            $parts = [];
            foreach ($counts as $name => $count) {
                $parts[] = $name . ' ' . $count;
            }

            return implode(', ', $parts);
        };
        $text = $pairs($skipped['collections']);

        return [] === $skipped['reasons']
            ? $text
            : $text . ' (reasons in the cloud\'s sample: ' . $pairs($skipped['reasons']) . ')';
    }

    /**
     * A list of short texts.
     *
     * @return list<string>
     */
    private static function texts(mixed $values): array
    {
        $texts = [];
        foreach (is_array($values) ? $values : [] as $value) {
            if ((is_string($value) || is_int($value)) && count($texts) < self::LIMIT) {
                $texts[] = self::text($value);
            }
        }

        return $texts;
    }

    /**
     * A value as a short single-line text.
     */
    private static function text(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);

        return mb_substr($text, 0, self::TEXT);
    }
}
