<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Profiles;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Profiles\ProfileEdit;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;

/**
 * Covers how `PATCH /profile/update-fields` resolves a body (specs/public-api.md §6): the original's checks, in its
 * order and with its messages, and the password refusal of a site whose passwords belong to WordPress.
 */
final class ProfileEditTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, string, int}>
     */
    public static function refusals(): iterable
    {
        yield 'handle format' => [['name' => 'x!'], 'Invalid username format.', 200];
        yield 'handle taken' => [['name' => 'takenname'], 'Username is already taken.', 200];
        yield 'password without the current one' => [['password' => 'Strong-Pass'], 'Current password required.', 200];
        yield 'weak password' => [
            ['password' => 'weakpass', 'password_original' => 'Old-Pass-1'],
            'Password too weak.',
            200,
        ];
        yield 'strong password, never checked' => [
            ['password' => 'Strong Pass!', 'password_original' => 'Right-Pass-1'],
            'Current password incorrect.',
            200,
        ];
        yield 'vault pepper' => [
            ['vaultPepper' => 'not-a-sha256'],
            'Invalid vaultPepper format. Expected SHA-256 hex string.',
            400,
        ];
        yield 'the handle is checked before the password' => [
            ['name' => 'x!', 'password' => 'weak'],
            'Invalid username format.',
            200,
        ];
    }

    /**
     * @dataProvider refusals
     * @param array<string, mixed> $body
     */
    public function testRefusesWithTheOriginalsMessage(array $body, string $message, int $status): void
    {
        $edit = $this->resolve($body);

        $this->assertSame($message, $edit->refusal);
        $this->assertSame($status, $edit->status);
        $this->assertFalse($edit->changed);
    }

    public function testAcceptsANewHandleAndNames(): void
    {
        $edit = $this->resolve(['name' => 'newname', 'given_name' => ' <b>Ana</b> ', 'family_name' => null]);

        $this->assertNull($edit->refusal);
        $this->assertTrue($edit->changed);
        $this->assertSame('newname', $edit->name);
        $this->assertSame('Ana', $edit->givenName);
        $this->assertNull($edit->familyName);
    }

    public function testKeepsWhatTheBodyLeavesOut(): void
    {
        $edit = $this->resolve(['name' => 'member', 'given_name' => 'Fixture', 'vaultPepper' => str_repeat('A', 64)]);

        $this->assertNull($edit->refusal);
        $this->assertFalse($edit->changed);
        $this->assertSame('User', $edit->familyName);
    }

    public function testAnEmptyHandleChangesNothing(): void
    {
        $edit = $this->resolve(['name' => '', 'family_name' => 'Other']);

        $this->assertSame('member', $edit->name);
        $this->assertTrue($edit->changed);
    }

    public function testNamesAreCutToTheColumn(): void
    {
        $edit = $this->resolve(['given_name' => str_repeat('é', 300)]);

        $this->assertSame(255, mb_strlen((string) $edit->givenName));
    }

    /**
     * Resolves a body against the profile "member" (Fixture User); "takenname" belongs to somebody else.
     *
     * @param array<string, mixed> $body
     */
    private function resolve(array $body): ProfileEdit
    {
        $now = '2026-01-01 00:00:00.000';
        $profile = new ProfileRecord(
            str_repeat('a', 24),
            str_repeat('b', 64),
            'member',
            $now,
            $now,
            $now,
            $now,
            $now,
            givenName: 'Fixture',
            familyName: 'User'
        );

        return ProfileEdit::resolve(
            $profile,
            $body,
            static fn (string $name): bool => 'takenname' === $name,
            static fn (string $text): string => trim(strip_tags($text))
        );
    }
}
