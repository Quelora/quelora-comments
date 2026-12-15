<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http;

/**
 * Decision D70: no request writes an option (or a transient, which is an option without a persistent object
 * cache) to count or to cache, with or without a persistent object cache, whatever the answer.
 */
final class NoOptionWritesTest extends HttpTestCase
{
    /**
     * Option writes seen while requests were served.
     *
     * @var list<string>
     */
    private array $writes = [];

    public function test_requests_write_no_option_without_a_persistent_cache(): void
    {
        $this->assertNoPersistentCache();
        $this->assertNoOptionWrites();
    }

    public function test_requests_write_no_option_with_a_persistent_cache(): void
    {
        $this->usePersistentCache();
        $this->assertNoOptionWrites();
    }

    /**
     * Serves a mix of answers (200, 201, 304, 400, 401, 403, 429, 500) while recording option writes, through the
     * options API and in raw SQL.
     */
    private function assertNoOptionWrites(): void
    {
        // Minting creates the token secret option: done before recording, as the site would have it already.
        $member = $this->member();
        $auth = ['Authorization' => 'Bearer ' . $member['token']];
        $this->likesBy($member['profileId'], 10, $this->clock->now);

        $record = function (string $option): void {
            $this->writes[] = $option;
        };
        $sql = function (string $query): string {
            global $wpdb;
            $write = 1 === preg_match('/^\s*(INSERT|UPDATE|REPLACE|DELETE)\b/i', $query);
            if ($write && str_contains($query, $wpdb->options)) {
                $this->writes[] = $query;
            }

            return $query;
        };
        add_action('added_option', $record);
        add_action('updated_option', $record);
        add_action('deleted_option', $record);
        add_filter('query', $sql);
        try {
            $thread = '/posts/' . self::ENTITY . '/thread';
            $etag = $this->dispatch('GET', $thread)->get_headers()['ETag'];
            $this->serve('GET', $thread, ['If-None-Match' => $etag]);
            $this->dispatch('GET', $thread, $auth);
            $this->dispatch('GET', '/posts/not-an-entity/thread');
            $this->dispatch('GET', '/health', ['X-Client-Id' => null]);
            $this->dispatch('GET', '/health', ['X-Client-Id' => 'QU-OTHER000-00000']);
            $this->dispatch('PUT', '/posts/' . self::ENTITY . '/like');
            $this->dispatch('PUT', '/posts/' . self::ENTITY . '/like', $auth);
            $this->dispatch('POST', '/comments/' . self::ENTITY . '/comment', $auth, ['text' => 'Hello']);
            $this->dispatch('GET', '/probe/fail');
            for ($i = 0; $i < 12; ++$i) {
                $this->dispatch('GET', '/config');
                $this->dispatch('GET', $thread);
            }
            $this->newRequest();
            $this->dispatch('GET', $thread);
        } finally {
            remove_action('added_option', $record);
            remove_action('updated_option', $record);
            remove_action('deleted_option', $record);
            remove_filter('query', $sql);
        }

        $this->assertSame([], $this->writes);
    }
}
