<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Integrations\NativeComments;

use Quelora\Comments\Admin\NativeImportAction;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Integrations\NativeComments\ImportCommand;
use Quelora\Comments\Integrations\NativeComments\NativeImportJob;
use RuntimeException;
use WPDieException;

/**
 * The triggers of the import of native comments (stage 4.8): the status screen's button, for administrators with a
 * nonce only, and the `wp quelora-comments import` command.
 */
final class NativeImportTriggersTest extends NativeImportTestCase
{
    /** @var list<string> */
    private array $redirects = [];

    /** @var list<array{string, string}> */
    private array $output = [];

    public function tear_down(): void
    {
        unset($_REQUEST['_wpnonce']);
        parent::tear_down();
    }

    public function test_the_plugin_hooks_the_button_on_admin_post(): void
    {
        $this->assertNotFalse(has_action('admin_post_' . NativeImportAction::ACTION));
        $this->assertFalse(has_action('admin_post_nopriv_' . NativeImportAction::ACTION), 'Never for visitors.');
    }

    public function test_an_administrator_with_a_nonce_queues_the_import_once(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $_REQUEST['_wpnonce'] = wp_create_nonce(NativeImportAction::ACTION);

        $this->action()->handle();
        $this->action()->handle();

        $this->assertCount(2, $this->redirects);
        $this->assertStringContainsString('page=quelora-comments-status', $this->redirects[0]);
        $this->assertStringContainsString('quelora-import=queued', $this->redirects[0]);
        $this->assertStringContainsString('quelora-import=already', $this->redirects[1]);
        $this->assertSame(1, $this->openImports());
    }

    public function test_the_button_refuses_users_who_are_not_administrators(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $_REQUEST['_wpnonce'] = wp_create_nonce(NativeImportAction::ACTION);

        try {
            $this->action()->handle();
            $this->fail('An editor may not start the import.');
        } catch (WPDieException) {
            $this->assertSame([], $this->redirects);
            $this->assertSame(0, $this->openImports());
        }
    }

    public function test_the_button_refuses_a_request_without_a_valid_nonce(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        foreach ([null, 'not-a-nonce', wp_create_nonce('another-action')] as $nonce) {
            if (null === $nonce) {
                unset($_REQUEST['_wpnonce']);
            } else {
                $_REQUEST['_wpnonce'] = $nonce;
            }
            try {
                $this->action()->handle();
                $this->fail('A request without the nonce is refused.');
            } catch (WPDieException) {
                $this->assertSame(0, $this->openImports());
            }
        }
        $this->assertSame([], $this->redirects);
    }

    public function test_the_command_imports_everything_and_says_how_far_it_is(): void
    {
        $post = $this->wpPost();
        $reply = $this->nativeReply($post, $this->nativeComment($post));
        $this->nativeComment($post, ['comment_content' => '<br />']);

        $this->command()->run([], ['batch' => '1']);

        $this->assertSame(2, $this->rowCount(TableRegistry::COMMENTS));
        $this->assertSame(['log', 'log', 'log', 'log', 'success'], array_column($this->output, 0));
        $this->assertSame('Read up to comment ' . $reply . ': 1 imported, 0 skipped.', $this->output[1][1]);
        $this->assertSame(
            'Imported 2 comments, skipped 1 without text. 2 of 3 importable comments imported, 1 skipped, 0 remaining.',
            $this->output[4][1]
        );

        $this->output = [];
        $this->command()->run([], []);

        $this->assertSame(2, $this->rowCount(TableRegistry::COMMENTS));
        $this->assertStringStartsWith('Imported 0 comments, skipped 0 without text.', $this->output[1][1]);
    }

    public function test_the_command_refuses_a_bad_batch_size(): void
    {
        foreach (['0', '501', 'ten', '-1', '1.5'] as $size) {
            $this->output = [];
            try {
                $this->command()->run([], ['batch' => $size]);
                $this->fail("--batch={$size} is refused.");
            } catch (RuntimeException $stopped) {
                $this->assertSame('--batch must be a number from 1 to 500.', $stopped->getMessage());
            }
        }
    }

    public function test_the_command_queues_the_import_and_shows_its_status(): void
    {
        $post = $this->wpPost();
        $this->nativeComment($post);

        $this->command()->start([], []);
        $this->command()->start([], []);
        $this->command()->status([], []);

        $this->assertSame([
            ['success', 'The import was queued; WP-Cron runs it in the background.'],
            ['success', 'An import is already queued or running.'],
            ['log', '0 of 1 importable comments imported, 0 skipped, 1 remaining.'],
            ['log', 'Background import: waiting.'],
        ], $this->output);
        $this->assertSame(1, $this->openImports());
    }

    public function test_in_cloud_mode_the_import_is_refused_and_says_why(): void
    {
        $post = $this->wpPost();
        $this->nativeComment($post);
        update_option(OptionNames::MODE, CloudMode::CLOUD);
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $_REQUEST['_wpnonce'] = wp_create_nonce(NativeImportAction::ACTION);
        $why = 'The import works in local mode only: in cloud mode the comments live in Quelora Cloud.'
            . ' Import them in local mode, before moving to the cloud.';

        $this->action()->handle();
        foreach (['run', 'start'] as $subcommand) {
            try {
                $this->command()->{$subcommand}([], []);
                $this->fail($subcommand . ' is refused.');
            } catch (RuntimeException $stopped) {
                $this->assertSame($why, $stopped->getMessage());
            }
        }
        $this->command()->status([], []);

        $this->assertCount(1, $this->redirects);
        $this->assertStringContainsString('quelora-import=' . NativeImportAction::UNAVAILABLE, $this->redirects[0]);
        $this->assertSame(0, $this->openImports());
        $this->assertSame(0, $this->rowCount(TableRegistry::COMMENTS), 'The frozen tables take nothing (D96).');
        $this->assertSame(['log', $why], end($this->output));
        $this->assertFalse($this->import()->status()->available);
    }

    /**
     * The button's handler over the test's import, recording its redirects.
     */
    private function action(): NativeImportAction
    {
        return new NativeImportAction($this->import(), function (string $url): void {
            $this->redirects[] = $url;
        });
    }

    /**
     * The command over the test's import, recording its output; an error stops it, as WP_CLI::error() does.
     */
    private function command(): ImportCommand
    {
        return new ImportCommand(
            $this->import(),
            function (string $message): void {
                $this->output[] = ['log', $message];
            },
            function (string $message): void {
                $this->output[] = ['success', $message];
            },
            static function (string $message): void {
                throw new RuntimeException($message);
            }
        );
    }

    /**
     * Waiting or running import jobs.
     */
    private function openImports(): int
    {
        $wpdb = $this->db();

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE type = %s AND status IN (%s, %s)',
            $this->tables->name(TableRegistry::JOBS),
            NativeImportJob::TYPE,
            JobStatus::PENDING,
            JobStatus::RUNNING
        ));
    }
}
