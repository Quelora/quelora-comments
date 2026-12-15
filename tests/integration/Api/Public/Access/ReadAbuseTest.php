<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Access;

use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Http\Access\AccessSettings;
use Quelora\Comments\Infrastructure\Http\Access\BlockList;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadLimiter;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadLimits;
use Quelora\Comments\Infrastructure\Http\RequestPipeline;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Api\Public\Posts\PostsTestCase;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryCounters;
use WP_REST_Response;

/**
 * The read limits and the block list on the real routes (task 6.9, decision D140): anonymous thread, replies and
 * nested reads count per address and answer 429 with `Retry-After` above the limit; each counted read is one upsert of
 * the address's row of the minute; members are not counted; with APCu or a persistent cache the table is written only
 * at the step; a blocked address answers 403 on every public route, a member's token included.
 */
final class ReadAbuseTest extends PostsTestCase
{
    /**
     * Statements run on the rate events table since recording started.
     *
     * @var list<string>
     */
    private array $statements = [];

    private bool $recording = false;

    public function set_up(): void
    {
        parent::set_up();
        add_filter('query', [$this, 'recordQuery']);
    }

    public function tear_down(): void
    {
        remove_filter('query', [$this, 'recordQuery']);
        parent::tear_down();
    }

    /**
     * `query` filter: keeps the statements on the rate events table while recording.
     */
    public function recordQuery(string $query): string
    {
        if ($this->recording && str_contains($query, $this->table(TableRegistry::RATE_EVENTS))) {
            $this->statements[] = $query;
        }

        return $query;
    }

    public function test_anonymous_thread_reads_are_refused_above_the_minute_limit(): void
    {
        $this->assertNoPersistentCache();
        $this->limits(10, 0);
        $thread = '/posts/' . $this->post->entity . '/thread';

        $this->recording = true;
        for ($i = 1; $i <= 10; ++$i) {
            $this->assertSame(200, $this->read($thread)->get_status(), 'Read ' . $i);
        }
        $refused = $this->read($thread);
        $this->recording = false;

        $this->assertSame(429, $refused->get_status());
        $this->assertSame(ReadLimiter::MESSAGE, $refused->get_data());
        $this->assertSame('60', $refused->get_headers()['Retry-After'] ?? null, 'The test clock starts a minute.');
        $this->assertSame('10', $refused->get_headers()['RateLimit-Limit'] ?? null);
        $writes = array_values(array_filter(
            $this->statements,
            static fn (string $query): bool => str_starts_with($query, 'INSERT')
        ));
        $this->assertCount(10, $writes, 'One upsert per admitted read, none for the refused one.');
        $this->assertCount(21, $this->statements, 'And one read each.');
        $this->assertSame([['read:cb007107', 10]], $this->rows(), 'One row for the address and minute.');
    }

    public function test_replies_and_nested_reads_count_with_threads_and_other_reads_do_not(): void
    {
        $this->limits(10, 0);
        $entity = $this->post->entity;
        $paths = [
            '/posts/' . $entity . '/thread',
            '/posts/' . $entity . '/replies/' . $this->vars['COMMENT_ID'],
            '/posts/' . $entity . '/nested?commentId=' . $this->vars['COMMENT_ID'],
        ];
        for ($i = 0; $i < 10; ++$i) {
            $this->assertSame(200, $this->read($paths[$i % 3])->get_status(), $paths[$i % 3]);
            $this->assertSame(200, $this->dispatch('GET', '/config')->get_status(), 'Not a comment list.');
        }

        foreach ($paths as $path) {
            $this->assertSame(429, $this->read($path)->get_status(), $path);
        }
        $this->assertSame(200, $this->dispatch('GET', '/posts/stats?entities=["' . $entity . '"]')->get_status());
        $this->assertSame([['read:cb007107', 10]], $this->rows());
    }

    public function test_the_hour_limit_and_the_window_ends(): void
    {
        // At the start of the next hour, so the twelve minutes below share one hour.
        $this->clock->now = (intdiv($this->clock->now, 3600000) + 1) * 3600000;
        $this->limits(0, 12);
        $thread = '/posts/' . $this->post->entity . '/thread';
        for ($i = 0; $i < 12; ++$i) {
            $this->assertSame(200, $this->read($thread)->get_status());
            $this->clock->advance(60000);
        }

        $refused = $this->read($thread);

        $this->assertSame(429, $refused->get_status());
        $this->assertSame((string) (3600 - 12 * 60), $refused->get_headers()['Retry-After'] ?? null);
        $this->assertCount(12, $this->rows(), 'One row per minute.');
        $this->clock->advance((3600 - 12 * 60) * 1000);
        $this->assertSame(200, $this->read($thread)->get_status(), 'A new hour admits again.');
    }

    public function test_members_are_not_counted_and_another_address_has_its_own_limit(): void
    {
        $this->limits(10, 0);
        $thread = '/posts/' . $this->post->entity . '/thread';
        for ($i = 0; $i < 10; ++$i) {
            $this->read($thread);
        }
        $this->assertSame(429, $this->read($thread)->get_status());

        for ($i = 0; $i < 15; ++$i) {
            $member = $this->dispatch('GET', $thread, ['Authorization' => 'Bearer ' . $this->user1['token']]);
            $this->assertSame(200, $member->get_status(), 'A member keeps the limits of D70 and D88.');
        }
        $forged = $this->dispatch('GET', $thread, ['Authorization' => 'Bearer not-a-token']);
        $this->assertSame(429, $forged->get_status(), 'An invalid token is anonymous (decision D4).');

        $this->clientIp = '2001:db8::7';
        $this->newRequest();
        $this->assertSame(200, $this->read($thread)->get_status());
        $this->assertSame([['read:20010db800000000', 1], ['read:cb007107', 10]], $this->rows());
        $this->clientIp = '2001:db8::8';
        $this->newRequest();
        $this->assertSame(200, $this->read($thread)->get_status());
        $buckets = array_column($this->rows(), 0);
        $this->assertSame(['read:20010db800000000', 'read:cb007107'], $buckets, 'The /64 shares one count.');
    }

    public function test_the_defaults_admit_ordinary_reading_and_sample_its_writes(): void
    {
        $thread = '/posts/' . $this->post->entity . '/thread';
        $this->recording = true;
        for ($i = 0; $i < 100; ++$i) {
            $this->assertSame(200, $this->read($thread)->get_status());
        }
        $this->recording = false;
        $writes = array_filter($this->statements, static fn (string $query): bool => str_starts_with($query, 'INSERT'));
        $this->assertCount(10, $writes, 'Below half of the limits one read in ten writes (the test draws in turn).');
        $this->assertCount(110, $this->statements, 'And every read reads the counts.');
        $this->assertSame([['read:cb007107', 100]], $this->rows(), 'Each write adds ten: the count stays exact.');
        $limits = (new AccessSettings(new WordPressOptionStore()))->readLimits();
        $this->assertSame([ReadLimits::PER_MINUTE, ReadLimits::PER_HOUR], [$limits->perMinute, $limits->perHour]);
    }

    public function test_with_apcu_or_a_persistent_cache_the_table_is_written_only_at_the_step(): void
    {
        $this->limits(25, 0);
        $thread = '/posts/' . $this->post->entity . '/thread';
        $this->apcu = new InMemoryCounters($this->clock);
        $this->newRequest();

        $this->recording = true;
        for ($i = 1; $i <= 25; ++$i) {
            $this->assertSame(200, $this->read($thread)->get_status(), 'Read ' . $i);
        }
        $this->assertSame(429, $this->read($thread)->get_status());
        $this->recording = false;

        $this->assertCount(2, $this->statements, 'The upserts at 10 and 20; nothing read from the table.');
        $this->assertSame([['read:cb007107', 20]], $this->rows());

        $this->clock->advance(60000);
        $this->apcu = null;
        $this->usePersistentCache();
        $this->statements = [];
        $this->recording = true;
        for ($i = 1; $i <= 9; ++$i) {
            $this->assertSame(200, $this->read($thread)->get_status());
        }
        $this->recording = false;
        $this->assertSame([], $this->statements, 'Below the step a persistent cache writes nothing.');
    }

    public function test_a_blocked_address_is_refused_on_every_public_route(): void
    {
        $blockList = new BlockList(new AccessSettings(new WordPressOptionStore()), static fn (): int => 1);
        $blockList->add('203.0.113.0/24', 'test');
        $this->newRequest();
        $thread = '/posts/' . $this->post->entity . '/thread';

        foreach (
            [
                $this->dispatch('GET', $thread),
                $this->dispatch('GET', $thread, ['Authorization' => 'Bearer ' . $this->user1['token']]),
                $this->dispatch('GET', '/config'),
                $this->dispatch('GET', '/health'),
                $this->dispatch('POST', '/comments/' . $this->post->entity . '/comment', [], ['text' => 'Hi']),
            ] as $index => $response
        ) {
            $this->assertSame(403, $response->get_status(), 'Request ' . $index);
            $this->assertSame(['message' => RequestPipeline::BLOCKED], $response->get_data());
            $this->assertSame('no-store', $response->get_headers()['Cache-Control'] ?? null);
        }
        $this->assertSame([], $this->rows(), 'A blocked read is not counted.');

        $this->clientIp = '198.51.100.7';
        $this->newRequest();
        $this->assertSame(200, $this->dispatch('GET', $thread)->get_status(), 'Another address reads.');

        $blockList->remove('203.0.113.0/24');
        $this->clientIp = self::IP;
        $this->newRequest();
        $this->assertSame(200, $this->dispatch('GET', $thread)->get_status(), 'Unblocked at once.');
    }

    public function test_an_ipv6_range_blocks_its_addresses(): void
    {
        (new BlockList(new AccessSettings(new WordPressOptionStore()), static fn (): int => 1))
            ->add('2001:db8:abcd::/48', '');
        $thread = '/posts/' . $this->post->entity . '/thread';

        $this->clientIp = '2001:db8:abcd:1::5';
        $this->newRequest();
        $this->assertSame(403, $this->dispatch('GET', $thread)->get_status());

        $this->clientIp = '2001:db8:abce::5';
        $this->newRequest();
        $this->assertSame(200, $this->dispatch('GET', $thread)->get_status());
    }

    private function limits(int $perMinute, int $perHour): void
    {
        (new AccessSettings(new WordPressOptionStore()))->saveReadLimits(new ReadLimits($perMinute, $perHour));
        $this->newRequest();
    }

    /**
     * An anonymous read, as a new request.
     */
    private function read(string $path): WP_REST_Response
    {
        $this->newRequest();

        return $this->dispatch('GET', $path);
    }

    /**
     * The read rows of the rate events table, as [bucket, count], oldest first.
     *
     * @return list<array{string, int}>
     */
    private function rows(): array
    {
        $rows = $this->db()->get_results(
            $this->db()->prepare(
                'SELECT bucket, event_count FROM %i WHERE bucket LIKE %s ORDER BY window_start, bucket',
                $this->table(TableRegistry::RATE_EVENTS),
                'read:%'
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): array => [(string) $row['bucket'], (int) $row['event_count']],
            is_array($rows) ? $rows : []
        );
    }
}
