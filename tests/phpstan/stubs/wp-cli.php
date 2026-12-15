<?php

/**
 * The part of WP-CLI's API the plugin calls, declared for PHPStan (WP-CLI ships no stubs package the project uses).
 * Scanned, never loaded.
 */

declare(strict_types=1);

class WP_CLI
{
    /**
     * @param callable|object|string $callable
     * @param array<string, mixed>   $args
     */
    public static function add_command(string $name, $callable, array $args = []): bool
    {
        return true;
    }

    public static function log(string $message): void
    {
    }

    public static function success(string $message): void
    {
    }

    public static function warning(string $message): void
    {
    }

    /**
     * @param string|\WP_Error|\Throwable $message
     * @param bool|int                    $exit
     * @return never
     */
    public static function error($message, $exit = true): void
    {
        exit(1);
    }
}
