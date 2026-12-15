<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository;

use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileSettings;
use Quelora\Comments\Infrastructure\Database\RowNotFound;

/**
 * Covers `quelora_profiles`: storage, lookups, unique indexes and `updateSettings`.
 */
final class ProfileRepositoryTest extends RepositoryTestCase
{
    public function test_a_profile_round_trips_with_its_types(): void
    {
        $profile = new ProfileRecord(
            id: $this->ids->generate(),
            author: hash('sha256', '12'),
            name: 'Nolan12',
            lastActivityDate: '2026-12-05 00:00:00.001',
            trustLastCalc: '2026-12-05 00:00:00.002',
            lastActivityViewed: '2026-12-05 00:00:00.003',
            createdAt: '2026-12-05 00:00:00.004',
            updatedAt: '2026-12-05 00:00:00.005',
            givenName: 'Nölan',
            email: 'nolan@example.org',
            picture: 'data:image/png;base64,AAAA',
            isBanned: true,
            trustScore: 12.75,
            trustLevel: 3,
            settings: new ProfileSettings(notificationsEmail: false, interfaceDefaultTheme: 'dark'),
            wpUserId: 12
        );
        $this->profiles()->insert($profile);

        $found = $this->profiles()->findById($profile->id);

        $this->assertEquals($profile, $found);
        $this->assertEquals($profile, $this->profiles()->findByAuthor($profile->author));
        $this->assertEquals($profile, $this->profiles()->findByName('Nolan12'));
        $this->assertEquals($profile, $this->profiles()->findByWpUserId(12));
        $this->assertNull($this->profiles()->findByName('nolan12'), 'Names compare case-sensitively.');
        $this->assertTrue($this->profiles()->nameExists('Nolan12'));
        $this->assertFalse($this->profiles()->nameExists('NOLAN12'));
    }

    public function test_author_is_unique(): void
    {
        $profile = $this->makeProfile('first');
        $twin = $this->profileRecord('second', $profile->author, null);

        $this->assertDuplicate('author', fn () => $this->profiles()->insert($twin));
    }

    public function test_name_is_unique(): void
    {
        $this->makeProfile('taken');
        $twin = $this->profileRecord('taken', hash('sha256', 'other'), null);

        $this->assertDuplicate('name', fn () => $this->profiles()->insert($twin));
    }

    public function test_wp_user_id_is_unique(): void
    {
        $this->makeProfile('first', 5);
        $twin = $this->profileRecord('second', hash('sha256', 'second'), 5);

        $this->assertDuplicate('wp_user_id', fn () => $this->profiles()->insert($twin));
    }

    public function test_the_name_validator_of_the_original_schema_applies(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->profiles()->insert($this->profileRecord('no', hash('sha256', 'no'), null));
    }

    public function test_update_settings_sets_one_column_and_updated_at(): void
    {
        $profile = $this->makeProfile('settings');
        $this->clock->advance(500);

        $updated = $this->profiles()->updateSettings($profile->author, 'settings.notifications.types.likes', 'false');

        $this->assertFalse($updated->settings->notificationsPostLikes);
        $this->assertTrue($updated->settings->notificationsWeb);
        $this->assertSame('2026-12-05 00:00:00.500', $updated->updatedAt);
        $this->assertNull($updated->locale);
    }

    public function test_update_settings_keeps_locale_in_step_with_the_language(): void
    {
        $profile = $this->makeProfile('language');

        $updated = $this->profiles()->updateSettings($profile->author, 'interface.defaultLanguage', 'en');

        $this->assertSame('en', $updated->settings->interfaceDefaultLanguage);
        $this->assertSame('en', $updated->locale);
    }

    public function test_update_settings_of_a_string_setting(): void
    {
        $profile = $this->makeProfile('privacy');

        $updated = $this->profiles()->updateSettings($profile->author, 'activityVisibility', 'onlyme');

        $this->assertSame('onlyme', $updated->settings->privacyShowActivity);
    }

    public function test_update_settings_of_an_unknown_profile(): void
    {
        $this->expectException(RowNotFound::class);
        $this->expectExceptionMessage('Profile not found');

        $this->profiles()->updateSettings(hash('sha256', 'nobody'), 'notifications.web', true);
    }

    private function profileRecord(string $name, string $author, ?int $wpUserId): ProfileRecord
    {
        return new ProfileRecord(
            id: $this->ids->generate(),
            author: $author,
            name: $name,
            lastActivityDate: $this->now(),
            trustLastCalc: $this->now(),
            lastActivityViewed: $this->now(),
            createdAt: $this->now(),
            updatedAt: $this->now(),
            wpUserId: $wpUserId
        );
    }

    /**
     * @param callable(): mixed $write
     */
    private function assertDuplicate(string $key, callable $write): void
    {
        try {
            $write();
            $this->fail("Expected a duplicate on {$key}.");
        } catch (DuplicateRow $duplicate) {
            $this->assertSame($key, $duplicate->key());
        }
    }
}
