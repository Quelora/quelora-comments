<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Profiles;

use Quelora\Comments\Domain\Profiles\InterfaceLanguage;
use Quelora\Comments\Domain\Profiles\PicturePolicy;
use Quelora\Comments\Domain\Profiles\ProfileProvisioner;
use Quelora\Comments\Domain\Profiles\UniqueNameGenerator;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Domain\Profiles\WordPressUsers;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository\RepositoryTestCase;

/**
 * Covers the account callbacks the plugin registers, through the WordPress functions that fire them:
 * `profile_update` keeps identity fields in step, `deleted_user` soft-deletes and anonymizes the profile.
 */
final class ProfileHooksTest extends RepositoryTestCase
{
    public function test_an_account_update_refreshes_names_email_and_avatar_but_not_the_handle(): void
    {
        $userId = $this->userId('before@example.org', 'Before', 'Name');
        $profile = $this->interact($userId);

        wp_update_user([
            'ID' => $userId,
            'first_name' => 'After',
            'last_name' => 'Other',
            'user_email' => 'After@Example.org',
        ]);

        $updated = $this->profiles()->findById($profile->id);
        $this->assertNotNull($updated);
        $this->assertSame('After', $updated->givenName);
        $this->assertSame('Other', $updated->familyName);
        $this->assertSame('after@example.org', $updated->email);
        $this->assertSame(get_avatar_url($userId), $updated->picture);
        $this->assertSame('before', $updated->name, 'The handle is never regenerated.');
        $this->assertSame($profile->author, $updated->author);
    }

    public function test_an_account_update_keeps_a_picture_the_member_chose(): void
    {
        $userId = $this->userId('pic@example.org');
        $profile = $this->interact($userId);
        $this->profiles()->replacePicture($profile->id, 'data:image/png;base64,AAAA');

        wp_update_user(['ID' => $userId, 'first_name' => 'Changed']);

        $updated = $this->profiles()->findById($profile->id);
        $this->assertNotNull($updated);
        $this->assertSame('Changed', $updated->givenName);
        $this->assertSame('data:image/png;base64,AAAA', $updated->picture);
    }

    public function test_an_account_update_creates_no_profile(): void
    {
        $userId = $this->userId('never@example.org');

        wp_update_user(['ID' => $userId, 'first_name' => 'Never']);

        $this->assertSame(0, $this->countRows('quelora_profiles', 'wp_user_id', (string) $userId));
    }

    public function test_deleting_the_account_marks_the_profile_deleted_and_removes_personal_data(): void
    {
        $userId = $this->userId('gone@example.org', 'Gone', 'Person');
        $profile = $this->interact($userId);
        $this->profiles()->updateIdentity($profile->id, 'Gone', 'Person', 'gone@example.org', 'https://example.com/a');
        $post = $this->makePost();
        $this->makeComment($post, $profile);

        $this->deleteUser($userId);

        $erased = $this->profiles()->findById($profile->id);
        $this->assertNotNull($erased, 'The row stays: comments and counters reference it.');
        $this->assertTrue($erased->isDeleted);
        $this->assertNull($erased->givenName);
        $this->assertNull($erased->familyName);
        $this->assertNull($erased->email);
        $this->assertNull($erased->picture);
        $this->assertNull($erased->background);
        $this->assertNull($erased->locale);
        $this->assertNull($erased->wpUserId);
        $this->assertMatchesRegularExpression('/^user(\d{4})?$/D', $erased->name, 'The e-mail-derived handle goes.');
        $this->assertSame($profile->author, $erased->author);
        $this->assertSame(1, $erased->commentsCount);
        $this->assertNull($this->profiles()->findByName('gone'), 'The old handle is no longer stored.');
    }

    public function test_deleting_the_account_deletes_the_uploaded_images(): void
    {
        $userId = $this->userId('uploads@example.org');
        $profile = $this->interact($userId);
        $uploads = wp_get_upload_dir();
        $files = [];
        foreach (['picture' => 'avatars', 'background' => 'backgrounds'] as $column => $folder) {
            wp_mkdir_p($uploads['basedir'] . '/quelora/' . $folder);
            $name = '/quelora/' . $folder . '/' . $profile->author . '-1.png';
            file_put_contents($uploads['basedir'] . $name, 'image');
            $files[] = $uploads['basedir'] . $name;
            $this->profiles()->replaceImage($profile->id, $column, $uploads['baseurl'] . $name);
        }

        $this->deleteUser($userId);

        foreach ($files as $file) {
            $this->assertFileDoesNotExist($file);
        }
    }

    public function test_deleting_an_account_without_a_profile_changes_nothing(): void
    {
        $other = $this->interact($this->userId('stays@example.org'));
        $userId = $this->userId('none@example.org');

        $this->deleteUser($userId);

        $this->assertEquals($other, $this->profiles()->findById($other->id));
    }

    public function test_on_multisite_removing_a_member_from_the_site_keeps_the_profile(): void
    {
        if (!is_multisite()) {
            $this->markTestSkipped('Multisite only: composer test:integration:multisite.');
        }
        $userId = $this->userId('member@example.org');
        $profile = $this->interact($userId);

        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($userId);

        $this->assertEquals($profile, $this->profiles()->findById($profile->id), 'The account still exists.');
    }

    public function test_on_multisite_changes_made_while_another_site_is_current_are_skipped(): void
    {
        if (!is_multisite()) {
            $this->markTestSkipped('Multisite only: composer test:integration:multisite.');
        }
        $userId = $this->userId('switched@example.org', 'Before');
        $profile = $this->interact($userId);
        $other = self::factory()->blog->create();

        switch_to_blog($other);
        wp_update_user(['ID' => $userId, 'first_name' => 'After']);
        restore_current_blog();

        $this->assertEquals($profile, $this->profiles()->findById($profile->id));
    }

    private function userId(string $email, string $first = '', string $last = ''): int
    {
        return self::factory()->user->create([
            'user_email' => $email,
            'first_name' => $first,
            'last_name' => $last,
        ]);
    }

    /**
     * The user's first interaction, which creates the profile.
     */
    private function interact(int $userId): ProfileRecord
    {
        $identity = (new WordPressUsers())->identity($userId);
        $this->assertNotNull($identity);
        $profiles = $this->profiles();

        return (new ProfileProvisioner(
            $profiles,
            new UserProfiles($profiles),
            new UniqueNameGenerator(
                static fn (string $name): bool => $profiles->nameExists($name),
                static fn (int $min, int $max): int => random_int($min, $max),
                $this->clock
            ),
            new PicturePolicy(static fn (): string => wp_get_upload_dir()['baseurl']),
            $this->ids,
            $this->clock,
            static fn (): string => InterfaceLanguage::forLocale(get_locale())
        ))->ensure($identity);
    }

    /**
     * Deletes the account the way an administrator does: from the site, or from the network on multisite.
     */
    private function deleteUser(int $userId): void
    {
        if (is_multisite()) {
            require_once ABSPATH . 'wp-admin/includes/ms.php';
            wpmu_delete_user($userId);

            return;
        }
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($userId);
    }
}
