<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications\Email;

/**
 * The notification texts of the original's server locale files (specs/services.md §16), shipped unchanged under
 * `languages/quelora/` and looked up as `i18nService.t()` does: a dotted key in the language's file, then in English,
 * then the key itself.
 *
 * Two changes from the original, both from the specs: the language is cut to its first two letters (`es-AR` finds
 * `es`), and an HTML rendering puts `{name|bold}` in a real `<strong>` (decision D33) instead of Unicode bold, with
 * every value escaped (services.md §15.5). Placeholders are replaced in one pass, so a value that contains `{comment}`
 * stays as written instead of receiving the next value.
 */
final class EmailMessages
{
    /**
     * The language every lookup falls back to.
     */
    public const FALLBACK = 'en';

    private const PLACEHOLDER = '/\{(\w+)(\|bold)?\}/';

    /**
     * Decoded files by language, read once per process.
     *
     * @var array<string, array<mixed>>
     */
    private array $files = [];

    /**
     * @param string $directory The folder of the `{language}.json` files.
     */
    public function __construct(private string $directory)
    {
    }

    /**
     * The message as plain text (a subject line): values as given, `{name|bold}` without markup.
     *
     * @param array<string, string|int> $vars
     */
    public function text(string $key, string $language, array $vars = []): string
    {
        return $this->render($key, $language, $vars, false);
    }

    /**
     * The message as HTML: values escaped, `{name|bold}` in `<strong>`. The markup of the locale string itself is
     * kept (the original's verification and recovery messages are HTML).
     *
     * @param array<string, string|int> $vars
     */
    public function html(string $key, string $language, array $vars = []): string
    {
        return $this->render($key, $language, $vars, true);
    }

    /**
     * Whether texts exist in this language (its file is there and readable).
     */
    public function knows(string $language): bool
    {
        return [] !== $this->file(self::language($language));
    }

    /**
     * The two-letter language of a locale such as `es-AR`, `pt_BR` or `fr`, lowercased.
     */
    public static function language(string $locale): string
    {
        return strtolower(substr(explode('_', str_replace('-', '_', trim($locale)), 2)[0], 0, 2));
    }

    /**
     * @param array<string, string|int> $vars
     */
    private function render(string $key, string $language, array $vars, bool $html): string
    {
        if ('' === $key) {
            return '';
        }
        $language = self::language($language);
        $message = $this->resolve($this->file($language), $key);
        if (null === $message && self::FALLBACK !== $language) {
            $message = $this->resolve($this->file(self::FALLBACK), $key);
        }
        if (null === $message) {
            return $key;
        }

        return (string) preg_replace_callback(
            self::PLACEHOLDER,
            static function (array $match) use ($vars, $html): string {
                // A trailing group that did not take part is absent from the match.
                $bold = isset($match[2]);
                if (!array_key_exists($match[1], $vars)) {
                    // The original leaves an unknown `{var}` as written and empties an unknown `{var|bold}`.
                    return $bold ? '' : $match[0];
                }
                $value = (string) $vars[$match[1]];
                if (!$html) {
                    return $value;
                }
                $value = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

                return $bold ? '<strong>' . $value . '</strong>' : $value;
            },
            $message
        );
    }

    /**
     * Walks a dotted key; the walk must end on a string.
     *
     * @param array<mixed> $tree
     */
    private function resolve(array $tree, string $key): ?string
    {
        $node = $tree;
        foreach (explode('.', $key) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return null;
            }
            $node = $node[$part];
        }

        return is_string($node) ? $node : null;
    }

    /**
     * The decoded file of a language; a missing or unreadable file counts as empty.
     *
     * @return array<mixed>
     */
    private function file(string $language): array
    {
        if (isset($this->files[$language])) {
            return $this->files[$language];
        }
        $decoded = null;
        // Only two lowercase letters reach the path, so a locale cannot name another file.
        if (1 === preg_match('/^[a-z]{2}$/D', $language)) {
            $path = $this->directory . '/' . $language . '.json';
            $json = is_readable($path) ? file_get_contents($path) : false;
            $decoded = false === $json ? null : json_decode($json, true);
        }

        return $this->files[$language] = is_array($decoded) ? $decoded : [];
    }
}
