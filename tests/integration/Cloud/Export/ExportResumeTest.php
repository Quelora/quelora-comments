<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud\Export;

use Closure;
use Quelora\Comments\Cloud\Export\CloudExport;
use Quelora\Comments\Cloud\Export\ExportSource;
use Quelora\Comments\Cloud\Export\ExportBatch;
use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use RuntimeException;

/**
 * The export runs as one small step per job (shared hosting's time limits): a step that fails part-way is retried
 * without writing its documents twice, an export whose job ran out of attempts resumes on a retry, and an extension
 * may add its collections (the hook gamification uses from task 7.9).
 */
final class ExportResumeTest extends ExportTestCase
{
    /** @var list<array{string, Closure, int}> */
    private array $filters = [];

    public function tear_down(): void
    {
        foreach ($this->filters as [$hook, $callback, $priority]) {
            remove_filter($hook, $callback, $priority);
        }
        parent::tear_down();
    }

    public function test_a_step_that_fails_after_writing_is_retried_without_duplicates(): void
    {
        global $wpdb;
        ExportSeed::insert($wpdb);
        $export = $this->ownExport(1)();
        // Every fourth save of the run fails: the step wrote its documents, but its progress is lost.
        $saves = 0;
        $hook = 'pre_update_option_' . OptionNames::EXPORT;
        $this->filter($hook, static function (mixed $value) use (&$saves): mixed {
            ++$saves;
            if (0 === $saves % 4) {
                throw new RuntimeException('Synthetic failure after the step wrote its files.');
            }

            return $value;
        });

        $export->start();
        $state = $this->runOwn($export);

        $this->assertSame('done', $state['status'], (string) wp_json_encode($state));
        $this->assertGreaterThan(4, $saves);
        $this->assertPackageIsComplete();
    }

    public function test_an_export_out_of_attempts_is_failed_and_resumes_on_retry(): void
    {
        global $wpdb;
        ExportSeed::insert($wpdb);
        $export = $this->ownExport(1)();
        $broken = true;
        $this->filter('query', static function (string $query) use (&$broken): string {
            $comments = str_contains($query, 'quelora_comments`') && str_contains($query, 'ORDER BY _id');

            return $broken && $comments ? 'SELECT no_such_column FROM ' . $GLOBALS['wpdb']->prefix . 'options' : $query;
        });

        $export->start();
        $quiet = $wpdb->suppress_errors(true);
        try {
            $state = $this->runOwn($export);
        } finally {
            $wpdb->suppress_errors($quiet);
        }

        $this->assertSame('failed', $state['status']);
        $this->assertNotNull($state['error']);
        $this->assertNull($state['package']);
        $this->assertSame(2, $state['collections']['posts']['count'], 'The collections before comments are written.');

        $broken = false;
        $this->assertTrue($export->retry());
        $this->assertFalse($export->retry(), 'Only once while its job is queued.');
        $state = $this->runOwn($export);

        $this->assertSame('done', $state['status']);
        $this->assertPackageIsComplete();
    }

    public function test_an_extension_adds_its_collections_after_the_core_ones(): void
    {
        $points = new ExtensionPoints(static function (string $message): void {
        });
        (new ExtensionHooks($points, 'synthetic'))->exportSources(static fn (): array => [
            self::source('synthetics'),
            self::source('comments'),
            self::source('manifest.json'),
        ]);
        $export = $this->ownExport(1, $points)();

        $export->start();
        $state = $this->runOwn($export);

        $this->assertSame('done', $state['status']);
        $files = self::packageFiles(self::packagePath());
        $manifest = json_decode($files['manifest.json'], true, 512, JSON_THROW_ON_ERROR);
        // Taken and invalid names are skipped: the core's `comments` stays empty, no `manifest.json` collection.
        $this->assertSame([...array_keys(ExportSeed::COUNTS), 'synthetics'], array_keys($manifest['collections']));
        $this->assertSame(0, $manifest['collections']['comments']['count']);
        $this->assertSame(3, $manifest['collections']['synthetics']['count']);
        $this->assertSame(hash('sha256', $files['synthetics.jsonl']), $manifest['collections']['synthetics']['sha256']);
        $this->assertSame(
            '{"_id":{"$oid":"6a0000000000000000009001"},"n":{"$numberInt":"1"}}',
            explode("\n", $files['synthetics.jsonl'])[0]
        );
    }

    /**
     * Runs the own queue until the export settles, moving retried jobs to now between rounds.
     *
     * @return array<string, mixed>
     */
    private function runOwn(CloudExport $export): array
    {
        $this->assertNotNull($this->runner);
        for ($round = 0; $round < 200; ++$round) {
            $this->runner->run();
            $state = $export->describe();
            if ('running' !== $state['status']) {
                return json_decode((string) wp_json_encode($state), true);
            }
            $this->makeJobsDue();
        }
        $this->fail('The export did not settle.');
    }

    private function assertPackageIsComplete(): void
    {
        $files = self::packageFiles(self::packagePath());
        $manifest = json_decode($files['manifest.json'], true, 512, JSON_THROW_ON_ERROR);
        foreach (ExportSeed::COUNTS as $collection => $count) {
            $content = $files[$collection . '.jsonl'];
            $lines = array_values(array_filter(explode("\n", $content)));
            $this->assertCount($count, $lines, $collection);
            $this->assertCount($count, array_unique($lines), "{$collection}: no document twice");
            $this->assertSame($count, $manifest['collections'][$collection]['count']);
            $this->assertSame(hash('sha256', $content), $manifest['collections'][$collection]['sha256']);
        }
    }

    /**
     * Three documents of an extension's own collection.
     */
    private static function source(string $collection): ExportSource
    {
        return new class ($collection) implements ExportSource {
            private const IDS = ['6a0000000000000000009001', '6a0000000000000000009002', '6a0000000000000000009003'];

            public function __construct(private string $name)
            {
            }

            public function collection(): string
            {
                return $this->name;
            }

            public function count(): int
            {
                return count(self::IDS);
            }

            public function batch(string $after, int $limit): ExportBatch
            {
                $documents = [];
                $last = $after;
                foreach (self::IDS as $n => $id) {
                    if (strcmp($id, $after) > 0 && count($documents) < $limit) {
                        $documents[] = ['_id' => ['$oid' => $id], 'n' => ['$numberInt' => (string) ($n + 1)]];
                        $last = $id;
                    }
                }

                return new ExportBatch($documents, $last, strcmp($last, self::IDS[2]) < 0);
            }
        };
    }

    private function filter(string $hook, Closure $callback, int $priority = 10): void
    {
        add_filter($hook, $callback, $priority);
        $this->filters[] = [$hook, $callback, $priority];
    }
}
