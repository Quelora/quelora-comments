<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\OptionLock;
use WP_UnitTestCase;

/**
 * Covers the options-table mutex against a real database.
 */
final class OptionLockTest extends WP_UnitTestCase
{
    private const NAME = 'quelora_comments_test_lock';

    private int $now = 1_000_000;

    public function test_only_one_holder_at_a_time(): void
    {
        $first = $this->lock();
        $second = $this->lock();

        $this->assertTrue($first->acquire());
        $this->assertFalse($second->acquire());

        $first->release();
        $this->assertTrue($second->acquire());
        $second->release();
    }

    public function test_expired_lock_is_taken_over(): void
    {
        $crashed = $this->lock();
        $this->assertTrue($crashed->acquire());

        $this->now += 61;
        $this->assertTrue($this->lock()->acquire());
    }

    public function test_unexpired_lock_is_respected(): void
    {
        $this->assertTrue($this->lock()->acquire());

        $this->now += 59;
        $this->assertFalse($this->lock()->acquire());
    }

    public function test_release_without_holding_is_harmless(): void
    {
        $this->lock()->release();

        $this->assertTrue($this->lock()->acquire());
    }

    public function test_a_former_holder_cannot_release_a_lock_taken_over(): void
    {
        $slow = $this->lock();
        $this->assertTrue($slow->acquire());

        $this->now += 61;
        $this->assertTrue($this->lock()->acquire());

        $slow->release();
        $this->assertFalse($this->lock()->acquire(), 'The new holder keeps its lock.');
    }

    public function test_renew_extends_the_expiry(): void
    {
        $holder = $this->lock();
        $this->assertTrue($holder->acquire());

        $this->now += 50;
        $this->assertTrue($holder->renew());
        $this->now += 50;
        $this->assertFalse($this->lock()->acquire(), 'Still held 100 s after acquire, 50 s after renew.');
    }

    public function test_renew_reports_a_lock_taken_over(): void
    {
        $slow = $this->lock();
        $this->assertTrue($slow->acquire());

        $this->now += 61;
        $this->assertTrue($this->lock()->acquire());

        $this->assertFalse($slow->renew());
        $this->assertFalse($this->lock()->renew(), 'A lock never acquired cannot be renewed.');
    }

    public function test_expired_row_without_a_token_is_taken_over(): void
    {
        add_option(self::NAME, (string) ($this->now - 1), '', false);

        $this->assertTrue($this->lock()->acquire());
    }

    public function test_database_errors_are_reported_instead_of_read_as_held(): void
    {
        global $wpdb;

        $options = $wpdb->options;
        $suppress = $wpdb->suppress_errors(true);
        $wpdb->options = $wpdb->prefix . 'quelora_missing_table';
        try {
            $this->expectException(DatabaseError::class);
            $this->expectExceptionMessage('Could not create the lock ' . self::NAME);
            $this->lock()->acquire();
        } finally {
            $wpdb->options = $options;
            $wpdb->suppress_errors($suppress);
        }
    }

    private function lock(): OptionLock
    {
        global $wpdb;

        return new OptionLock($wpdb, self::NAME, 60, fn (): int => $this->now);
    }
}
