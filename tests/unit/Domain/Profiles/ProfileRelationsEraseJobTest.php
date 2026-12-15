<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Profiles;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Profiles\ProfileRelationsEraseJob;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;

/**
 * Covers the payload of the relations job of decision D107: it carries the profile id only, and a malformed one
 * names no profile, so the job has nothing to do rather than failing on every retry.
 */
final class ProfileRelationsEraseJobTest extends TestCase
{
    private const PROFILE = '6b1354000a1b2c3d4e000001';

    public function testThePayloadCarriesOnlyTheProfileId(): void
    {
        $payload = ProfileRelationsEraseJob::payload(self::PROFILE);

        self::assertSame(['profile' => self::PROFILE], $payload);
        self::assertSame(self::PROFILE, ProfileRelationsEraseJob::profileId($payload));
        self::assertSame(
            self::PROFILE,
            ProfileRelationsEraseJob::profileId((array) json_decode((string) json_encode($payload), true)),
            'The queue stores the payload as JSON.'
        );
    }

    public function testAMalformedPayloadNamesNoProfile(): void
    {
        $payloads = [
            [],
            ['profile' => null],
            ['profile' => 42],
            ['profile' => 'not-an-id'],
            ['other' => self::PROFILE],
        ];
        foreach ($payloads as $payload) {
            self::assertNull(ProfileRelationsEraseJob::profileId($payload), (string) json_encode($payload));
        }
        self::assertNull(ProfileRelationsEraseJob::profileId(['profile' => strtoupper(self::PROFILE)]));
    }

    public function testTheTypeIsAValidJobType(): void
    {
        $registry = new JobRegistry();
        $registry->register(ProfileRelationsEraseJob::TYPE, new class implements JobHandler {
            public function handle(array $payload, Deadline $deadline): void
            {
            }
        });

        self::assertSame(JobRegistry::DEFAULT_MAX_ATTEMPTS, $registry->maxAttempts(ProfileRelationsEraseJob::TYPE));
    }
}
