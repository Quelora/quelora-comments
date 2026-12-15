<?php

/**
 * The few WordPress functions that classes tested without WordPress call, in the shape the unit tests need. Loaded
 * by tests/bootstrap.php for the unit suite only: the integration suite has WordPress's own.
 *
 * WordPress.org asks plugins to call wp_parse_url(), wp_strip_all_tags() and wp_delete_file() instead of PHP's
 * parse_url(), strip_tags() and unlink(); outside WordPress they do what PHP's functions do here.
 */

declare(strict_types=1);

if (!function_exists('wp_parse_url')) {
    /**
     * @return mixed
     */
    function wp_parse_url(string $url, int $component = -1)
    {
        return parse_url($url, $component);
    }
}

if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags(string $text, bool $removeBreaks = false): string
    {
        $text = (string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $text);
        $text = strip_tags($text);
        if ($removeBreaks) {
            $text = (string) preg_replace('/[\r\n\t ]+/', ' ', $text);
        }

        return trim($text);
    }
}

if (!function_exists('wp_delete_file')) {
    function wp_delete_file(string $file): void
    {
        @unlink($file);
    }
}
