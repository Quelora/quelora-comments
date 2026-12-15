<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Comments;

/**
 * Splits comment text into code and the rest, as the widget's Markdown parser reads it (plan specs/rich-content.md
 * §5.3, §5.8), so that the tag stripping of the save (TextCleaner, decision D21) leaves code as it was written
 * (decision D133 item 8, finding R13: `if (a<b && c>d) {}` was saved as `if (ad) {}`).
 *
 * - A fenced code block starts at a line whose trimmed text opens a fence: three or more backticks with no backtick
 *   in the info string, or three or more tildes. It runs, blank lines included, to the line whose trimmed text is a
 *   closing fence of the same character and at least the same length, or to the end of the text. The fence lines
 *   are part of the block. A line starting with `>` (a quote) never opens one.
 * - Outside fenced blocks, a code span is a run of backticks up to the next run of exactly as many; a run with no
 *   such closer is text.
 *
 * Linear in the length of the text.
 */
final class CodeSegments
{
    private const OPENING_BACKTICKS = '/^(`{3,})[^`]*$/';
    private const OPENING_TILDES = '/^(~{3,})/';

    /**
     * The text as consecutive segments; their concatenation is the text.
     *
     * @return list<array{code: bool, text: string}>
     */
    public static function split(string $text): array
    {
        $segments = [];
        $prose = '';
        $fence = null;
        $block = '';
        foreach (self::lines($text) as $line) {
            $trimmed = trim($line);
            if (null !== $fence) {
                $block .= $line;
                if (self::closes($trimmed, $fence)) {
                    $segments[] = ['code' => true, 'text' => $block];
                    $fence = null;
                    $block = '';
                }
                continue;
            }
            $fence = self::opening($trimmed);
            if (null === $fence) {
                $prose .= $line;
                continue;
            }
            array_push($segments, ...self::spans($prose));
            $prose = '';
            $block = $line;
        }
        if (null !== $fence) {
            $segments[] = ['code' => true, 'text' => $block];
        }
        array_push($segments, ...self::spans($prose));

        return array_values(array_filter($segments, static fn (array $segment): bool => '' !== $segment['text']));
    }

    /**
     * The lines of the text, each with its line break.
     *
     * @return list<string>
     */
    private static function lines(string $text): array
    {
        $lines = preg_split('/(?<=\n)/', $text);

        return false === $lines ? [$text] : $lines;
    }

    /**
     * The fence a trimmed line opens, or null.
     *
     * @return array{char: string, length: int}|null
     */
    private static function opening(string $trimmed): ?array
    {
        if (
            1 === preg_match(self::OPENING_BACKTICKS, $trimmed, $match)
            || 1 === preg_match(self::OPENING_TILDES, $trimmed, $match)
        ) {
            return ['char' => $match[1][0], 'length' => strlen($match[1])];
        }

        return null;
    }

    /**
     * Whether a trimmed line closes the fence.
     *
     * @param array{char: string, length: int} $fence
     */
    private static function closes(string $trimmed, array $fence): bool
    {
        return strlen($trimmed) >= $fence['length'] && strspn($trimmed, $fence['char']) === strlen($trimmed);
    }

    /**
     * Text outside fenced blocks as text and code spans.
     *
     * @return list<array{code: bool, text: string}>
     */
    private static function spans(string $text): array
    {
        if ('' === $text || false === strpos($text, '`')) {
            return [['code' => false, 'text' => $text]];
        }
        preg_match_all('/`+/', $text, $runs, PREG_OFFSET_CAPTURE);
        /** @var list<array{0: string, 1: int}> $runs */
        $runs = $runs[0];
        // For each run length, the indexes of the runs of that length, in order, and how far each list was read.
        $byLength = [];
        foreach ($runs as $index => $run) {
            $byLength[strlen($run[0])][] = $index;
        }
        $read = array_fill_keys(array_keys($byLength), 0);

        $segments = [];
        $from = 0;
        $count = count($runs);
        for ($index = 0; $index < $count; $index++) {
            $length = strlen($runs[$index][0]);
            $candidates = $byLength[$length];
            while ($read[$length] < count($candidates) && $candidates[$read[$length]] <= $index) {
                $read[$length]++;
            }
            if ($read[$length] >= count($candidates)) {
                continue;
            }
            $closer = $candidates[$read[$length]];
            $start = $runs[$index][1];
            $end = $runs[$closer][1] + $length;
            $segments[] = ['code' => false, 'text' => substr($text, $from, $start - $from)];
            $segments[] = ['code' => true, 'text' => substr($text, $start, $end - $start)];
            $from = $end;
            $index = $closer;
        }
        $segments[] = ['code' => false, 'text' => substr($text, $from)];

        return $segments;
    }
}
