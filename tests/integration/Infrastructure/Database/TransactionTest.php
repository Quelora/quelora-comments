<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database;

use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Covers both modes of the transaction helper against the real database.
 *
 * Savepoint mode is what every repository test uses (the test suite's own transaction stays open). The production
 * mode issues START TRANSACTION, which implicitly commits the suite's transaction; the tests of that mode therefore
 * leave nothing behind: they either roll back or delete and commit what they wrote.
 */
final class TransactionTest extends WP_UnitTestCase
{
    private const ID = '6b1354000a1b2c3d4e00aaaa';

    public function test_savepoint_mode_rolls_back_only_the_failed_work(): void
    {
        $transaction = new Transaction($this->db(), true);

        $transaction->run(function (): void {
            $this->insertRow(self::ID);
        });
        try {
            $transaction->run(function (): void {
                $this->insertRow('6b1354000a1b2c3d4e00bbbb');
                throw new RuntimeException('fail');
            });
            $this->fail('The exception is rethrown.');
        } catch (RuntimeException $expected) {
            $this->assertSame('fail', $expected->getMessage());
        }

        $this->assertTrue($this->exists(self::ID), 'Committed work survives.');
        $this->assertFalse($this->exists('6b1354000a1b2c3d4e00bbbb'), 'Failed work is rolled back.');
        $this->assertFalse($transaction->active());
    }

    public function test_a_failed_inner_unit_does_not_undo_the_outer_one(): void
    {
        $transaction = new Transaction($this->db(), true);

        $result = $transaction->run(function () use ($transaction): string {
            $this->insertRow(self::ID);
            try {
                $transaction->run(function (): void {
                    $this->insertRow('6b1354000a1b2c3d4e00bbbb');
                    throw new RuntimeException('inner');
                });
            } catch (RuntimeException) {
                // The caller chose to continue without the inner work.
            }
            $this->assertTrue($transaction->active());

            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertTrue($this->exists(self::ID));
        $this->assertFalse($this->exists('6b1354000a1b2c3d4e00bbbb'));
    }

    public function test_a_failed_outer_unit_undoes_its_completed_inner_units(): void
    {
        $transaction = new Transaction($this->db(), true);

        try {
            $transaction->run(function () use ($transaction): void {
                $transaction->run(function (): void {
                    $this->insertRow(self::ID);
                });
                throw new RuntimeException('outer');
            });
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertFalse($this->exists(self::ID));
    }

    public function test_production_mode_rolls_back_a_failed_transaction(): void
    {
        $transaction = new Transaction($this->db());

        try {
            $transaction->run(function (): void {
                $this->insertRow(self::ID);
                throw new RuntimeException('fail');
            });
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertFalse($this->exists(self::ID));
    }

    public function test_production_mode_commits_and_nests_with_savepoints(): void
    {
        $transaction = new Transaction($this->db());

        try {
            $transaction->run(function () use ($transaction): void {
                $this->insertRow(self::ID);
                try {
                    $transaction->run(function (): void {
                        $this->insertRow('6b1354000a1b2c3d4e00bbbb');
                        throw new RuntimeException('inner');
                    });
                } catch (RuntimeException) {
                    // Continue without the inner work.
                }
            });
            // A ROLLBACK cannot undo a COMMIT: the row is still there after one.
            $this->db()->query('ROLLBACK');

            $this->assertTrue($this->exists(self::ID), 'The outer work was committed.');
            $this->assertFalse($this->exists('6b1354000a1b2c3d4e00bbbb'), 'The inner savepoint was rolled back.');
        } finally {
            $this->db()->query($this->db()->prepare('DELETE FROM %i WHERE _id = %s', $this->table(), self::ID));
            $this->db()->query('COMMIT');
        }
    }

    public function test_after_commit_work_runs_at_once_outside_a_transaction(): void
    {
        $ran = [];

        (new Transaction($this->db(), true))->afterCommit(static function () use (&$ran): void {
            $ran[] = 'now';
        });

        $this->assertSame(['now'], $ran);
    }

    public function test_after_commit_work_waits_for_the_outermost_commit_in_order(): void
    {
        $transaction = new Transaction($this->db(), true);
        $ran = [];

        $transaction->run(function () use ($transaction, &$ran): void {
            $transaction->afterCommit(static function () use (&$ran, $transaction): void {
                $ran[] = ['outer', $transaction->active()];
            });
            $transaction->run(function () use ($transaction, &$ran): void {
                $this->insertRow(self::ID);
                $transaction->afterCommit(function () use (&$ran, $transaction): void {
                    $ran[] = ['inner', $transaction->active(), $this->exists(self::ID)];
                });
            });
            $this->assertSame([], $ran, 'Nothing runs before the outermost commit.');
        });

        $this->assertSame([['outer', false], ['inner', false, true]], $ran);
    }

    public function test_after_commit_work_is_dropped_with_the_work_that_rolled_back(): void
    {
        $transaction = new Transaction($this->db(), true);
        $ran = [];

        try {
            $transaction->run(static function () use ($transaction, &$ran): void {
                $transaction->afterCommit(static function () use (&$ran): void {
                    $ran[] = 'outer';
                });
                throw new RuntimeException('fail');
            });
        } catch (RuntimeException) {
            // Expected.
        }
        $transaction->run(static function () use ($transaction): void {
            // A later unit does not run what the failed one registered.
            $transaction->afterCommit(static function (): void {
            });
        });

        $this->assertSame([], $ran);
    }

    public function test_a_failed_inner_unit_drops_only_its_own_after_commit_work(): void
    {
        $transaction = new Transaction($this->db(), true);
        $ran = [];

        $transaction->run(static function () use ($transaction, &$ran): void {
            $transaction->run(static function () use ($transaction, &$ran): void {
                $transaction->afterCommit(static function () use (&$ran): void {
                    $ran[] = 'kept sibling';
                });
            });
            try {
                $transaction->run(static function () use ($transaction, &$ran): void {
                    $transaction->afterCommit(static function () use (&$ran): void {
                        $ran[] = 'dropped';
                    });
                    throw new RuntimeException('inner');
                });
            } catch (RuntimeException) {
                // The caller goes on without the inner work.
            }
        });

        $this->assertSame(['kept sibling'], $ran);
    }

    public function test_a_failed_outer_unit_drops_the_work_of_its_committed_inner_units(): void
    {
        $transaction = new Transaction($this->db(), true);
        $ran = [];

        try {
            $transaction->run(static function () use ($transaction, &$ran): void {
                $transaction->run(static function () use ($transaction, &$ran): void {
                    $transaction->afterCommit(static function () use (&$ran): void {
                        $ran[] = 'inner';
                    });
                });
                throw new RuntimeException('outer');
            });
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame([], $ran);
    }

    private function insertRow(string $id): void
    {
        $this->db()->insert(
            $this->table(),
            [
                '_id' => $id,
                'author' => 'author',
                'target_profile_id' => $id,
                'profile_id' => $id,
                'author_username' => 'name',
                'action_type' => 'like',
                'created_at' => '2026-12-05 00:00:00.000',
            ]
        );
    }

    private function exists(string $id): bool
    {
        return null !== $this->db()->get_var(
            $this->db()->prepare('SELECT 1 FROM %i WHERE _id = %s', $this->table(), $id)
        );
    }

    private function table(): string
    {
        return (new TableRegistry($this->db()->prefix))->name(TableRegistry::ACTIVITIES);
    }

    private function db(): \wpdb
    {
        global $wpdb;

        return $wpdb;
    }
}
