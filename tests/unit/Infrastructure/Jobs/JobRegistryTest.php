<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Jobs;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;

/**
 * Covers the registry of job types.
 */
final class JobRegistryTest extends TestCase
{
    public function testKnowsTheHandlerAndAttemptsOfEachType(): void
    {
        $registry = new JobRegistry();
        $handler = self::handler();
        $registry->register('emails.send', $handler, 3);
        $registry->register('activity-purge', self::handler());

        self::assertSame($handler, $registry->handler('emails.send'));
        self::assertSame(3, $registry->maxAttempts('emails.send'));
        self::assertSame(JobRegistry::DEFAULT_MAX_ATTEMPTS, $registry->maxAttempts('activity-purge'));
        self::assertNull($registry->handler('missing'));
    }

    public function testAnUnknownTypeCannotBeEnqueued(): void
    {
        $this->expectException(UnknownJobType::class);

        (new JobRegistry())->maxAttempts('missing');
    }

    public function testRefusesMalformedAndDuplicateRegistrations(): void
    {
        $registry = new JobRegistry();
        $registry->register('ok', self::handler());
        $refused = 0;
        $cases = [['', 1], ['Upper', 1], [str_repeat('a', 65), 1], ['ok', 1], ['other', 0], ['other', 65536]];
        foreach ($cases as $case) {
            try {
                $registry->register($case[0], self::handler(), $case[1]);
            } catch (InvalidArgumentException $error) {
                ++$refused;
            }
        }

        self::assertSame(6, $refused);
    }

    public function testPausesTypesWhileTheirConditionHolds(): void
    {
        $registry = new JobRegistry();
        $cloudPaused = false;
        $registry->pauseWhile(static function () use (&$cloudPaused): bool {
            return $cloudPaused;
        }, ['cloud-a', 'cloud-b']);
        $registry->pauseWhile(static fn (): bool => true, ['local-a', 'cloud-a']);

        self::assertSame(['local-a', 'cloud-a'], $registry->pausedTypes());
        $cloudPaused = true;
        self::assertSame(['cloud-a', 'cloud-b', 'local-a'], $registry->pausedTypes(), 'Asked again each time.');
    }

    private static function handler(): JobHandler
    {
        return new class implements JobHandler {
            public function handle(array $payload, Deadline $deadline): void
            {
            }
        };
    }
}
