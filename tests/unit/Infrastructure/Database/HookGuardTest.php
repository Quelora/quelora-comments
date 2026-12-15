<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Database;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\HookGuard;
use RuntimeException;

/**
 * Covers how work done inside WordPress actions reports storage failures instead of breaking the action.
 */
final class HookGuardTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $reports = [];

    public function testRunsTheWork(): void
    {
        $ran = false;

        $this->guard()->run('save_post', function () use (&$ran): void {
            $ran = true;
        });

        self::assertTrue($ran);
        self::assertSame([], $this->reports);
    }

    public function testReportsDatabaseFailuresAndDuplicates(): void
    {
        $this->guard()->run('deleted_user', static function (): void {
            throw new DatabaseError('Could not update wp_quelora_profiles: gone away');
        });
        $this->guard()->run('deleted_user', static function (): void {
            throw new DuplicateRow('wp_quelora_profiles', 'name');
        });

        self::assertSame(
            [
                'Quelora Comments: deleted_user failed: Could not update wp_quelora_profiles: gone away',
                'Quelora Comments: deleted_user failed: Duplicate row in wp_quelora_profiles for unique index name.',
            ],
            $this->reports
        );
    }

    public function testOtherErrorsAreNotHidden(): void
    {
        $this->expectException(RuntimeException::class);

        $this->guard()->run('save_post', static function (): void {
            throw new RuntimeException('A bug, not a storage failure.');
        });
    }

    public function testTellsWhetherAnotherSiteIsCurrent(): void
    {
        self::assertFalse($this->guard()->otherSite());
        self::assertTrue((new HookGuard(static function (string $message): void {
        }, static fn (): bool => true))->otherSite());
    }

    private function guard(): HookGuard
    {
        return new HookGuard(
            function (string $message): void {
                $this->reports[] = $message;
            },
            static fn (): bool => false
        );
    }
}
