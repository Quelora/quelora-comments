<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Profiles;

use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Tests\Contract\Harness\ContractAssert;
use Quelora\Comments\Tests\Contract\Harness\ContractResponse;

/**
 * `POST /profile/update-media` (specs/public-api.md §6, decision D32) against the golden fixtures, and the upload
 * checks the original did not make. ProfileMediaContractPersistentCacheTest runs the same cases on a persistent
 * object cache.
 */
class ProfileMediaContractTest extends ProfilesTestCase
{
    /**
     * Files a test created, removed afterwards.
     *
     * @var list<string>
     */
    private array $created = [];

    public function tear_down(): void
    {
        foreach ($this->created as $file) {
            if (is_file($file)) {
                wp_delete_file($file);
            }
        }
        parent::tear_down();
    }

    public function test_an_upload_answers_as_recorded(): void
    {
        // Recorded after the e-mail notifications were turned off and the family name changed.
        $this->send('profile/settings');
        $this->send('profile/update-fields-names');

        $response = $this->sendAs('profile/update-media', $this->user1['token'], ['picture' => $this->image()]);
        $url = (string) $response->body->profile->picture;
        $this->remember($url);

        $uploads = wp_get_upload_dir();
        $this->assertMatchesRegularExpression(
            '#^' . preg_quote($uploads['baseurl'], '#') . '/quelora/avatars/' . $this->vars['AUTHOR']
            . '-\d{13}\.png$#',
            $url
        );
        $this->assertFileExists($this->path($url));
        // The original served uploads from its own host, and named every file `.webp`.
        $recorded = sprintf(
            'https://api.quelora.local/assets/avatars/%s-%d.webp',
            $this->vars['AUTHOR'],
            $this->clock->now
        );
        $json = str_replace(addcslashes($url, '/'), addcslashes($recorded, '/'), (string) json_encode($response->body));
        $response->body = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        self::withSettingsIds($response);
        ContractAssert::matches($this->fixture('profile/update-media'), $response);
    }

    public function test_upload_errors_answer_as_recorded(): void
    {
        $this->assertRecorded('profile/update-media-no-file');
        $invalid = $this->sendAs(
            'profile/update-media-invalid-field',
            $this->user1['token'],
            ['avatar' => $this->image()]
        );
        ContractAssert::matches($this->fixture('profile/update-media-invalid-field'), $invalid);
    }

    public function test_a_file_that_is_not_an_image_is_refused(): void
    {
        $text = $this->temporary('not an image');

        $response = $this->upload('picture', ['name' => 'image.webp', 'type' => 'image/webp', 'tmp_name' => $text]);

        $this->assertSame(400, $response->status);
        $this->assertEquals((object) ['status' => 'error', 'message' => 'Invalid image file.'], $response->body);
        $this->assertNull($this->storedPicture());
    }

    public function test_a_file_over_5_mb_is_refused(): void
    {
        $large = $this->temporary(str_repeat('a', 5 * 1024 * 1024 + 1));

        $response = $this->upload('picture', ['name' => 'image.webp', 'type' => 'image/webp', 'tmp_name' => $large]);
        $limited = $this->upload('picture', [
            'name' => 'image.webp',
            'type' => 'image/webp',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_INI_SIZE,
            'size' => 0,
        ]);

        // The original's upload limit answered from its global error handler.
        foreach ([$response, $limited] as $refused) {
            $this->assertSame(500, $refused->status);
            $this->assertEquals(
                (object) ['error' => (object) ['message' => 'File too large', 'status' => 500]],
                $refused->body
            );
        }
        $this->assertNull($this->storedPicture());
    }

    public function test_a_new_image_replaces_and_deletes_the_previous_one(): void
    {
        $first = (string) $this->upload('picture')->body->profile->picture;
        $second = (string) $this->upload('picture')->body->profile->picture;
        $background = (string) $this->upload('background')->body->profile->background;
        $this->remember($first, $second, $background);

        $this->assertNotSame($first, $second);
        $this->assertFileDoesNotExist($this->path($first));
        $this->assertFileExists($this->path($second));
        $this->assertStringContainsString('/quelora/backgrounds/' . $this->vars['AUTHOR'] . '-', $background);
        $this->assertStringEndsWith('.background.png', $background);
        $this->assertFileExists($this->path($background));
        $this->assertSame($second, $this->storedPicture());
    }

    public function test_the_uploaded_avatar_survives_later_visits(): void
    {
        $picture = (string) $this->upload('picture')->body->profile->picture;
        $this->remember($picture);

        $this->nextRequest();
        $response = $this->dispatch('GET', '/profile/get', ['Authorization' => 'Bearer ' . $this->user1['token']]);

        $this->assertSame($picture, $this->body($response)['profile']['picture']);
    }

    public function test_a_banned_member_cannot_change_images(): void
    {
        $this->ban($this->user1['profile']->id);

        $response = $this->upload('picture');

        $this->assertSame(403, $response->status);
        $this->assertEquals((object) ['message' => 'Your account has been suspended.'], $response->body);
        $this->assertNull($this->storedPicture());
    }

    /**
     * Uploads a file as user 1 (by default, a copy of the recorder's PNG avatar).
     *
     * @param array<string, mixed>|null $file A `$_FILES` entry.
     */
    private function upload(string $field, ?array $file = null): ContractResponse
    {
        $response = $this->sendAs('profile/update-media', $this->user1['token'], [$field => $file ?? $this->image()]);
        if (isset($response->body->profile)) {
            $profile = $response->body->profile;
            $this->remember((string) ($profile->picture ?? ''), (string) ($profile->background ?? ''));
        }

        return $response;
    }

    /**
     * A `$_FILES` entry for a copy of the recorder's avatar (a PNG), sent under the widget's name.
     *
     * @return array<string, mixed>
     */
    private function image(): array
    {
        $avatar = (string) file_get_contents(dirname(__DIR__, 4) . '/contract/record/assets/avatar.png');
        $copy = $this->temporary($avatar);

        return [
            'name' => 'image.webp',
            'type' => 'image/webp',
            'tmp_name' => $copy,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($copy),
        ];
    }

    /**
     * A temporary file with the content, removed after the test.
     */
    private function temporary(string $content): string
    {
        $file = wp_tempnam('quelora-upload');
        file_put_contents($file, $content);
        $this->created[] = $file;

        return $file;
    }

    /**
     * Removes the files behind uploaded URLs after the test.
     */
    private function remember(string ...$urls): void
    {
        foreach ($urls as $url) {
            if ('' !== $url) {
                $this->created[] = $this->path($url);
            }
        }
    }

    /**
     * The file behind an uploaded URL.
     */
    private function path(string $url): string
    {
        $uploads = wp_get_upload_dir();

        return $uploads['basedir'] . substr($url, strlen($uploads['baseurl']));
    }

    /**
     * User 1's stored picture.
     */
    private function storedPicture(): ?string
    {
        $value = $this->db()->get_var(
            $this->db()->prepare(
                'SELECT picture FROM %i WHERE _id = %s',
                $this->table(TableRegistry::PROFILES),
                $this->user1['profile']->id
            )
        );

        return null === $value ? null : (string) $value;
    }
}
