<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud\Export;

use Quelora\Comments\Cloud\Export\ExportDownload;
use WPDieException;

/**
 * The package's only way out (stage 5.6): `admin-post.php?action=quelora_comments_export_download` with the
 * administrator's nonce. Other roles, visitors and a missing or foreign nonce are refused before the file is read.
 */
final class ExportDownloadTest extends ExportTestCase
{
    /** @var list<array{path: string, file: string, size: int}> */
    private array $sent = [];

    public function tear_down(): void
    {
        unset($_REQUEST['_wpnonce'], $_GET['_wpnonce']);
        parent::tear_down();
    }

    public function test_only_the_logged_in_action_is_registered(): void
    {
        $this->assertNotFalse(has_action('admin_post_' . ExportDownload::ACTION));
        $this->assertFalse(has_action('admin_post_nopriv_' . ExportDownload::ACTION));
    }

    public function test_other_roles_are_refused_even_with_their_own_nonce(): void
    {
        $this->assertSame('done', $this->exportAll()['status']);
        foreach (['editor', 'author', 'subscriber'] as $role) {
            $this->logIn($role);
            $this->withNonce(wp_create_nonce(ExportDownload::ACTION));

            $this->assertRefused(403, fn () => do_action('admin_post_' . ExportDownload::ACTION), $role);
            $this->assertRefused(403, fn () => $this->download()->handle(), $role);
        }
        $this->assertSame([], $this->sent);
    }

    public function test_an_administrator_needs_the_nonce(): void
    {
        $this->assertSame('done', $this->exportAll()['status']);

        $this->assertRefused(403, fn () => $this->download()->handle(), 'no nonce');
        $this->withNonce('0123456789');
        $this->assertRefused(403, fn () => $this->download()->handle(), 'a wrong nonce');
        $this->assertSame([], $this->sent);
    }

    public function test_an_administrator_downloads_the_ready_package(): void
    {
        $this->assertSame('done', $this->exportAll()['status']);
        $url = (string) $this->state()['package']['downloadUrl'];
        parse_str((string) wp_parse_url(html_entity_decode($url), PHP_URL_QUERY), $query);
        $this->withNonce((string) $query['_wpnonce']);

        $this->download()->handle();

        $this->assertCount(1, $this->sent);
        $this->assertSame(self::packagePath(), $this->sent[0]['path']);
        $this->assertSame(filesize(self::packagePath()), $this->sent[0]['size']);
        $this->assertSame(self::storedRun()?->file, $this->sent[0]['file']);
    }

    public function test_nothing_to_download_before_an_export(): void
    {
        $this->logIn('administrator');
        $this->withNonce(wp_create_nonce(ExportDownload::ACTION));

        $this->assertRefused(404, fn () => $this->download()->handle(), 'no package');
    }

    private function download(): ExportDownload
    {
        return new ExportDownload($this->ownExport(1000)(), function (array $package): void {
            $this->sent[] = $package;
        });
    }

    private function withNonce(string $nonce): void
    {
        $_REQUEST['_wpnonce'] = $nonce;
        $_GET['_wpnonce'] = $nonce;
    }

    private function assertRefused(int $status, callable $request, string $who): void
    {
        try {
            $request();
        } catch (WPDieException $refused) {
            $code = $refused->getCode();
            $this->assertTrue(0 === $code || $status === $code, "{$who}: {$code}");
            return;
        }
        $this->fail("{$who}: not refused");
    }
}
