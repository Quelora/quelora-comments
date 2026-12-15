<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Profiles;

use Closure;
use Quelora\Comments\Domain\Profiles\InterfaceLanguage;
use Quelora\Comments\Domain\Profiles\PicturePolicy;
use Quelora\Comments\Domain\Profiles\ProfileProvisioner;
use Quelora\Comments\Domain\Profiles\UniqueNameGenerator;
use Quelora\Comments\Domain\Profiles\UserIdentity;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Domain\Profiles\WordPressUsers;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository\RepositoryTestCase;

/**
 * Covers `ensureProfileExists` for WordPress users: creation on first interaction, races decided by the unique
 * indexes, the original name algorithm and the refresh of later interactions.
 */
final class ProfileProvisionerTest extends RepositoryTestCase
{
    private const UPLOADS = 'https://example.org/wp-content/uploads';

    /**
     * Values the random source returns, in order; random_int() once they run out.
     *
     * @var list<int>
     */
    private array $randoms = [];

    /**
     * Runs once, inside the name check, to simulate another request writing between the lookup and the insert.
     *
     * @var (Closure(): void)|null
     */
    private ?Closure $interleave = null;

    public function test_the_first_interaction_creates_exactly_one_profile(): void
    {
        $user = $this->user('Nolan.Smith@Example.org', 'Nolan', 'Smith');

        $profile = $this->provisioner()->ensure($user);
        $this->assertEquals($profile, $this->profiles()->findById($profile->id), 'The returned row is the stored one.');
        $this->clock->advance(5000);
        $again = $this->provisioner()->ensure($user);

        $this->assertSame(1, $this->countRows('quelora_profiles', 'wp_user_id', (string) $user->userId));
        $this->assertSame($profile->id, $again->id);
        $this->assertSame(hash('sha256', (string) $user->userId), $profile->author);
        $this->assertSame('nolansmith', $profile->name);
        $this->assertSame('Nolan', $profile->givenName);
        $this->assertSame('Smith', $profile->familyName);
        $this->assertSame('nolan.smith@example.org', $profile->email);
        $this->assertSame($user->picture, $profile->picture);
        $this->assertSame(get_locale(), $profile->locale);
        $this->assertSame($user->userId, $profile->wpUserId);
        $this->assertFalse($profile->isDeleted);
        $this->assertSame(1, $profile->trustLevel);
        $this->assertTrue($profile->settings->notificationsEmail);
        $this->assertSame('en', $profile->settings->interfaceDefaultLanguage, 'The test site is in English (D74).');
        foreach ([$profile->lastActivityDate, $profile->lastActivityViewed, $profile->createdAt] as $date) {
            $this->assertSame('2026-12-05 00:00:00.000', $date);
        }
        $this->assertSame('2026-12-05 00:00:05.000', $again->lastActivityDate, 'A later interaction is recorded.');
        $this->assertSame($profile->updatedAt, $again->updatedAt, 'Activity alone is not an update.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function siteLocales(): iterable
    {
        yield 'a language the widget ships' => ['pt_BR', 'pt'];
        yield 'a language it does not ship' => ['nl_NL', 'en'];
    }

    /**
     * @dataProvider siteLocales
     */
    public function test_a_new_profile_starts_in_the_site_language(string $locale, string $language): void
    {
        $filter = static fn (): string => $locale;
        add_filter('locale', $filter);
        try {
            $profile = $this->provisioner()->ensure($this->user('locale-' . $language . '@example.org'));
        } finally {
            remove_filter('locale', $filter);
        }

        $this->assertSame($language, $profile->settings->interfaceDefaultLanguage);
        $stored = $this->profiles()->findById($profile->id);
        $this->assertNotNull($stored);
        $this->assertSame($language, $stored->settings->interfaceDefaultLanguage);
    }

    public function test_an_existing_profile_keeps_its_language(): void
    {
        $user = $this->user('keeps@example.org');
        $profile = $this->provisioner()->ensure($user);
        $this->profiles()->updateSettings($profile->author, 'interface.defaultLanguage', 'ja');

        $again = $this->provisioner()->ensure($user);

        $this->assertSame('ja', $again->settings->interfaceDefaultLanguage);
    }

    public function test_a_lost_race_on_author_returns_the_existing_profile(): void
    {
        $user = $this->user('race@example.org');
        $winner = null;
        $this->interleave = function () use ($user, &$winner): void {
            $winner = $this->storedProfile('winner', $user->author, $user->userId);
        };

        $profile = $this->provisioner()->ensure($user);

        $this->assertNotNull($winner);
        $this->assertSame($winner->id, $profile->id, 'The insert hit the unique index; the winner is returned.');
        $this->assertSame(1, $this->countRows('quelora_profiles', 'author', $user->author));
    }

    public function test_a_lost_race_on_the_user_link_returns_the_existing_profile(): void
    {
        $user = $this->user('link@example.org');
        $winner = null;
        $this->interleave = function () use ($user, &$winner): void {
            // A profile imported from the cloud (author = sha256(email)) linked to the user meanwhile.
            $winner = $this->storedProfile('imported', hash('sha256', 'link@example.org'), $user->userId);
        };

        $profile = $this->provisioner()->ensure($user);

        $this->assertNotNull($winner);
        $this->assertSame($winner->id, $profile->id);
    }

    public function test_a_taken_name_gets_the_original_random_suffix(): void
    {
        $this->storedProfile('nolan', hash('sha256', 'someone'), null);
        $this->randoms = [4821];

        $profile = $this->provisioner()->ensure($this->user('nolan@example.org'));

        $this->assertSame('nolan4821', $profile->name);
    }

    public function test_a_long_taken_name_keeps_eleven_characters_before_the_suffix(): void
    {
        $this->storedProfile('christophermich', hash('sha256', 'someone'), null);
        $this->randoms = [1000];

        $profile = $this->provisioner()->ensure($this->user('christopher.michaels@example.org'));

        $this->assertSame('christopher1000', $profile->name);
    }

    public function test_a_name_taken_between_the_check_and_the_insert_is_generated_again(): void
    {
        $this->interleave = function (): void {
            $this->storedProfile('nolan', hash('sha256', 'faster'), null);
        };
        $this->randoms = [2468];

        $profile = $this->provisioner()->ensure($this->user('nolan@example.org'));

        $this->assertSame('nolan2468', $profile->name);
        $this->assertSame(1, $this->countRows('quelora_profiles', 'name', 'nolan'), 'The faster request kept it.');
    }

    public function test_without_an_email_the_name_comes_from_the_full_name_or_is_user(): void
    {
        $named = $this->provisioner()->ensure($this->user(null, 'Ana', 'Pérez'));
        $anonymous = $this->provisioner()->ensure($this->user(null));
        $this->randoms = [5678];
        $second = $this->provisioner()->ensure($this->user(null));

        $this->assertSame('anaprez', $named->name);
        $this->assertSame('user', $anonymous->name);
        $this->assertSame('user5678', $second->name);
        $this->assertNull($anonymous->email);
    }

    public function test_a_profile_found_by_author_is_returned_and_linked(): void
    {
        $user = $this->user('old@example.org');
        $stored = $this->storedProfile('synced', $user->author, null);

        $profile = $this->provisioner()->ensure($user);

        $this->assertSame($stored->id, $profile->id);
        $this->assertSame($user->userId, $profile->wpUserId);
        $this->assertSame('synced', $profile->name, 'A stored handle is never regenerated.');
    }

    public function test_a_later_interaction_refreshes_only_a_picture_the_member_did_not_choose(): void
    {
        $user = $this->user('pic@example.org');
        $profile = $this->provisioner()->ensure($user);
        $newAvatar = new UserIdentity($user->userId, $user->email, '', '', 'https://example.com/new.png', null);

        $this->clock->advance(1000);
        $refreshed = $this->provisioner()->ensure($newAvatar);
        $this->assertSame('https://example.com/new.png', $refreshed->picture);
        $this->assertSame('2026-12-05 00:00:01.000', $refreshed->updatedAt);

        $this->profiles()->replacePicture($profile->id, self::UPLOADS . '/quelora/avatar.webp');
        $kept = $this->provisioner()->ensure($newAvatar);
        $this->assertSame(self::UPLOADS . '/quelora/avatar.webp', $kept->picture);

        $this->profiles()->replacePicture($profile->id, 'data:image/png;base64,AAAA');
        $this->assertSame('data:image/png;base64,AAAA', $this->provisioner()->ensure($newAvatar)->picture);
    }

    public function test_names_and_email_of_an_existing_profile_are_not_refreshed_on_interaction(): void
    {
        $user = $this->user('first@example.org', 'First', 'Name');
        $this->provisioner()->ensure($user);
        $renamed = new UserIdentity($user->userId, 'second@example.org', 'Second', 'Other', $user->picture, null);

        $profile = $this->provisioner()->ensure($renamed);

        $this->assertSame('First', $profile->givenName);
        $this->assertSame('first@example.org', $profile->email);
    }

    public function test_a_name_that_keeps_colliding_surfaces_after_three_retries(): void
    {
        $user = $this->user('busy@example.org');
        $generator = new UniqueNameGenerator(
            static fn (string $name): bool => false,
            static fn (int $min, int $max): int => $min,
            $this->clock
        );
        $this->storedProfile('busy', hash('sha256', 'owner'), null);

        try {
            $this->provisioner($generator)->ensure($user);
            $this->fail('The collision must surface.');
        } catch (DuplicateRow $duplicate) {
            $this->assertSame('name', $duplicate->key());
        }
        $this->assertNull($this->profiles()->findByAuthor($user->author));
    }

    /**
     * The identity of a new WordPress user, read as production reads it.
     */
    private function user(?string $email, string $first = '', string $last = ''): UserIdentity
    {
        $id = self::factory()->user->create(['first_name' => $first, 'last_name' => $last]);
        // wp_insert_user() refuses an empty address; clear it afterwards to model accounts created without one.
        global $wpdb;
        $wpdb->update($wpdb->users, ['user_email' => $email ?? ''], ['ID' => $id]);
        clean_user_cache($id);
        $identity = (new WordPressUsers())->identity($id);
        $this->assertNotNull($identity);

        return $identity;
    }

    private function storedProfile(string $name, string $author, ?int $wpUserId): ProfileRecord
    {
        $profile = new ProfileRecord(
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
        $this->profiles()->insert($profile);

        return $profile;
    }

    private function provisioner(?UniqueNameGenerator $names = null): ProfileProvisioner
    {
        $profiles = $this->profiles();
        $names ??= new UniqueNameGenerator(
            function (string $name) use ($profiles): bool {
                $interleave = $this->interleave;
                $this->interleave = null;
                if (null !== $interleave) {
                    $interleave();
                    // The check ran before the other request wrote: it saw a free name.
                    return false;
                }

                return $profiles->nameExists($name);
            },
            fn (int $min, int $max): int => array_shift($this->randoms) ?? random_int($min, $max),
            $this->clock
        );

        return new ProfileProvisioner(
            $profiles,
            new UserProfiles($profiles),
            $names,
            new PicturePolicy(static fn (): string => self::UPLOADS),
            $this->ids,
            $this->clock,
            static fn (): string => InterfaceLanguage::forLocale(get_locale())
        );
    }
}
