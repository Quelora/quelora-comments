<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud;

use Quelora\Comments\Cloud\Availability\CloudAvailability;

/**
 * Quelora Cloud's availability switch (decision D165, `https://comments.quelora.org/cloud.json`) as the integration
 * suite serves it: hooked by the bootstrap for every test, open by default, so the tests of the connection and the
 * move meet the cloud they expect. A test that wants another answer sets `$body` and `$status` (or `$failure` for a
 * transport error) and reads `$requests`; tear down puts the default back.
 */
final class CloudSwitchHttp
{
    /** The switch with the cloud open. */
    public const OPEN = '{"schema":1,"cloud":{"available":true,'
        . '"signup_url":"https://comments.quelora.org/en/sign-up"}}';

    /** The switch with the cloud closed. */
    public const CLOSED = '{"schema":1,"cloud":{"available":false,'
        . '"signup_url":"https://comments.quelora.org/en/sign-up"}}';

    public static string $body = self::OPEN;

    public static int $status = 200;

    public static bool $failure = false;

    /** @var list<array{url: string, args: array<string, mixed>}> */
    public static array $requests = [];

    /**
     * Back to the open switch, with no request recorded and no answer kept.
     */
    public static function reset(): void
    {
        delete_transient(CloudAvailability::TRANSIENT);
        self::$body = self::OPEN;
        self::$status = 200;
        self::$failure = false;
        self::$requests = [];
    }

    /**
     * The `pre_http_request` filter, after the tests' own answers and before the bootstrap's refusal.
     *
     * @param mixed                $preempt What an earlier callback returned.
     * @param array<string, mixed> $args    The request.
     * @param string               $url     The URL.
     * @return mixed
     */
    public static function answer($preempt, $args, $url)
    {
        if (false !== $preempt || CloudAvailability::URL !== (string) $url) {
            return $preempt;
        }
        self::$requests[] = ['url' => (string) $url, 'args' => is_array($args) ? $args : []];
        if (self::$failure) {
            return new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out');
        }

        return [
            'headers' => ['content-type' => 'application/json'],
            'body' => self::$body,
            'response' => ['code' => self::$status, 'message' => ''],
            'cookies' => [],
            'filename' => null,
        ];
    }
}
