<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http;

use Quelora\Comments\Infrastructure\Http\UploadedFile;
use WP_UnitTestCase;

/**
 * Uploads are stored by WordPress's uploader (WordPress.org "Common issues": use wp_handle_upload(), not
 * move_uploaded_file()), at the path the caller chose, with WordPress's checks and filters.
 */
final class UploadedFileTest extends WP_UnitTestCase
{
    /** A 1×1 PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private string $folder;

    public function set_up(): void
    {
        parent::set_up();
        $this->folder = untrailingslashit((string) wp_upload_dir(null, false)['basedir']) . '/quelora-upload-test';
        wp_mkdir_p($this->folder);
    }

    public function tear_down(): void
    {
        foreach (glob($this->folder . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->folder);
        parent::tear_down();
    }

    public function test_a_file_is_stored_at_the_chosen_path(): void
    {
        $target = $this->folder . '/' . str_repeat('a', 32) . '.png';

        $this->assertTrue(UploadedFile::moveTo($this->upload(), $target, ['png' => 'image/png'], UploadedFile::MOCK));
        $this->assertSame(base64_decode(self::PNG), file_get_contents($target));
    }

    public function test_wordpress_refuses_a_file_whose_bytes_are_not_an_accepted_type(): void
    {
        $target = $this->folder . '/' . str_repeat('b', 32) . '.png';
        $file = $this->upload('<?php echo "not an image";');

        $this->assertFalse(UploadedFile::moveTo($file, $target, ['png' => 'image/png'], UploadedFile::MOCK));
        $this->assertFileDoesNotExist($target);
    }

    public function test_without_types_the_caller_checks_the_content(): void
    {
        $target = $this->folder . '/pack.gpack';

        $this->assertTrue(UploadedFile::moveTo($this->upload('archive bytes'), $target, null, UploadedFile::MOCK));
        $this->assertSame('archive bytes', file_get_contents($target));
    }

    public function test_a_file_another_plugin_renamed_is_refused_and_removed(): void
    {
        $rename = static function (array $file): array {
            $file['name'] = 'renamed.png';

            return $file;
        };
        add_filter('wp_handle_mock_upload_prefilter', $rename);
        $target = $this->folder . '/' . str_repeat('c', 32) . '.png';

        $stored = UploadedFile::moveTo($this->upload(), $target, ['png' => 'image/png'], UploadedFile::MOCK);
        remove_filter('wp_handle_mock_upload_prefilter', $rename);

        $this->assertFalse($stored);
        $this->assertFileDoesNotExist($target);
        $this->assertFileDoesNotExist($this->folder . '/renamed.png');
    }

    public function test_a_real_upload_must_be_one_php_received(): void
    {
        $target = $this->folder . '/' . str_repeat('d', 32) . '.png';

        $this->assertFalse(UploadedFile::moveTo($this->upload(), $target, ['png' => 'image/png']));
        $this->assertFileDoesNotExist($target);
    }

    /**
     * An entry of `$_FILES` for a temporary file with these bytes.
     *
     * @return array<string, mixed>
     */
    private function upload(?string $bytes = null): array
    {
        $bytes ??= (string) base64_decode(self::PNG);
        $path = wp_tempnam('quelora-upload-test');
        file_put_contents($path, $bytes);

        return [
            'name' => 'upload.png',
            'type' => 'image/png',
            'tmp_name' => $path,
            'error' => UPLOAD_ERR_OK,
            'size' => strlen($bytes),
        ];
    }
}
