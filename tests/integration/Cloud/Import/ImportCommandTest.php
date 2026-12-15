<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud\Import;

use Closure;
use Quelora\Comments\Cloud\Cli\CloudImportCommand;
use Quelora\Comments\Cloud\Import\CloudImport;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Plugin;
use ReflectionProperty;

/**
 * `wp quelora-comments cloud-import` (specs/migration-format.md "Import"): the same import as the Cloud tab, from a
 * file on the server, with what stays behind printed before anything is written and the report at the end.
 */
final class ImportCommandTest extends ImportTestCase
{
    /** @var list<string> */
    private array $output = [];

    public function set_up(): void
    {
        parent::set_up();
        self::emptyCommunity();
    }

    public function test_check_then_confirm_from_a_file(): void
    {
        $package = $this->cloudPackage(['comments' => [self::comment()]]);

        $this->command()->check([$package], ['wait' => '1']);

        $lines = $this->take();
        $this->assertStringStartsWith('log: Import: ready', $lines[0]);
        $this->assertStringStartsWith('log: Package of ' . self::CID . ' (', $lines[1]);
        $this->assertContains('log: Holds: comments 1.', $lines);
        $this->assertContains('log: Stays behind in Quelora Cloud: enterpriseprofiles 3, pushsubscriptions 2.', $lines);
        $this->assertContains('log: Fields not imported: profiles.passkeys.', $lines);
        $this->assertSame(
            'success: Checked. Import it with `wp quelora-comments cloud-import confirm --users=create|unlinked`.',
            end($lines)
        );
        $this->assertSame([], self::snapshot()['comments'], 'Nothing is written before the confirmation.');

        // Registration is closed: the choice is required.
        $this->command()->confirm([], ['wait' => '1']);
        $this->assertStringStartsWith('error: ', $this->take()[0]);
        $this->assertSame([], self::snapshot()['comments']);

        $this->command()->confirm([], ['users' => 'unlinked', 'switch' => false, 'wait' => '1']);

        $lines = $this->take();
        $this->assertContains('log:   comments: 1 read, 1 imported, 0 skipped.', $lines);
        $this->assertContains('log: Posts linked: 0; without a WordPress post: 0.', $lines);
        $this->assertContains('log: The mode is unchanged.', $lines);
        $this->assertSame('success: Import: done', end($lines));
        $this->assertCount(1, self::snapshot()['comments']);

        $this->command()->status([], []);
        $this->assertSame('success: Import: done', (string) end($this->output));
        $this->take();

        $this->command()->retry([], []);
        $this->assertStringStartsWith('error: ', $this->take()[0]);

        $this->command()->cancel([], []);
        $this->assertSame(['success: The import is gone.'], $this->take());
        $this->command()->status([], []);
        $this->assertSame(['success: No import.'], $this->take());
        $this->assertCount(1, self::snapshot()['comments'], 'What an import wrote stays.');
    }

    public function test_a_refused_package_says_why(): void
    {
        $this->command()->check([$this->cloudPackage([], ['direction' => 'self-hosted-to-cloud'])], ['wait' => '1']);

        $lines = $this->take();
        $this->assertStringStartsWith('log: Import: refused', $lines[0]);
        $this->assertStringStartsWith('error: The package is refused: ', (string) end($lines));

        $this->command()->check(['/nonexistent/package.zip'], []);
        $this->assertStringStartsWith('error: ', $this->take()[0]);
    }

    /**
     * The command over the loaded plugin's import, its output kept here.
     */
    private function command(): CloudImportCommand
    {
        global $wpdb;
        $property = new ReflectionProperty(Plugin::class, 'cloudImport');
        if (PHP_VERSION_ID < 80100) {
            // Needed for a private property before PHP 8.1; deprecated since 8.5.
            $property->setAccessible(true);
        }
        /** @var Closure(): CloudImport $import */
        $import = $property->getValue(Plugin::create(QUELORA_COMMENTS_FILE, $wpdb));
        $printer = fn (string $kind): Closure => function (string $message) use ($kind): void {
            $this->output[] = "{$kind}: {$message}";
        };

        return new CloudImportCommand(
            $import,
            $printer('log'),
            $printer('success'),
            $printer('error'),
            $printer('warning'),
            function (): void {
                do_action(JobScheduler::RUN_HOOK);
                $this->makeJobsDue();
            },
            static fn (): int => time()
        );
    }

    /**
     * The lines printed since the last call.
     *
     * @return list<string>
     */
    private function take(): array
    {
        $lines = $this->output;
        $this->output = [];

        return $lines;
    }

    /**
     * A comment document of the cloud.
     */
    private static function comment(): string
    {
        return (string) wp_json_encode([
            '_id' => ['$oid' => '6a0000000000000000004001'],
            'post' => ['$oid' => '6a0000000000000000004002'],
            'entity' => ['$oid' => '6a0000000000000000004003'],
            'profile_id' => ['$oid' => '6a0000000000000000004004'],
            'author' => 'synthetic-cloud-author',
            'text' => 'Written in the cloud',
            'visible' => true,
            'created_at' => ['$date' => ['$numberLong' => '1767323045678']],
            'updated_at' => ['$date' => ['$numberLong' => '1767323045678']],
        ]);
    }
}
