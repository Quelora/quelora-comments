<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use RuntimeException;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the names of Akismet's methods.

/**
 * The two static methods of the Akismet plugin's `Akismet` class that the spam filter calls, with a key and an
 * answer set by the test, recording the requests. Call reset() before each test.
 */
final class FakeAkismet
{
    /** @var mixed What get_api_key() returns. */
    public static mixed $key = null;

    /** @var mixed What http_post() returns: Akismet's `[headers, body]`. */
    public static mixed $answer = null;

    /** @var bool Whether http_post() throws. */
    public static bool $throws = false;

    /** @var list<array{string, string}> The query and path of every http_post() call. */
    public static array $requests = [];

    /**
     * Forgets the previous test's key, answer and requests.
     */
    public static function reset(): void
    {
        self::$key = null;
        self::$answer = null;
        self::$throws = false;
        self::$requests = [];
    }

    /**
     * `Akismet::get_api_key()`.
     */
    public static function get_api_key(): mixed
    {
        return self::$key;
    }

    /**
     * `Akismet::http_post()`.
     */
    public static function http_post(string $request, string $path): mixed
    {
        self::$requests[] = [$request, $path];
        if (self::$throws) {
            throw new RuntimeException('Akismet broke.');
        }

        return self::$answer;
    }
}
