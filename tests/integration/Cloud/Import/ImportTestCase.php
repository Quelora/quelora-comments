<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud\Import;

use Closure;
use Quelora\Comments\Cloud\Export\ExportStorage;
use Quelora\Comments\Cloud\Export\Manifest;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Integration\Cloud\Export\ExportTestCase;
use ReflectionFunction;
use WP_REST_Request;
use WP_REST_Response;
use ZipArchive;

/**
 * The import from Quelora Cloud (stage 5.8) through the loaded plugin: its admin routes, its job on the queue and its
 * files in the test site's uploads folder, removed after each test. Packages are built here with PHP's own ZIP
 * writer, from documents written by hand or by the plugin's export (the cloud's document format).
 */
abstract class ImportTestCase extends ExportTestCase
{
    /** The community tables, as the snapshot reads them. */
    protected const TABLES = [
        'posts',
        'profiles',
        'comments',
        'comment_translates',
        'profile_likes',
        'profile_bookmarks',
        'profile_shares',
        'profile_blocks',
        'profile_followers',
        'profile_follow_requests',
        'reports',
        'report_entries',
        'activities',
    ];

    /** The site's client id in these tests. */
    protected const CID = 'QU-IMPORTTS-SITE1';

    /** @var list<string> Package files written by a test. */
    protected array $temporary = [];

    public function set_up(): void
    {
        parent::set_up();
        ExportStorage::forImports()->removeAll();
        delete_option(OptionNames::IMPORT);
        delete_option(OptionNames::CLOUD_MIGRATION);
        update_option('users_can_register', 0);
        update_site_option('registration', 'none');
        update_option(OptionNames::CLIENT_ID, self::CID);
        self::reloadPlugin();
        $this->logIn('administrator');
    }

    public function tear_down(): void
    {
        ExportStorage::forImports()->removeAll();
        foreach ($this->temporary as $file) {
            wp_delete_file($file);
        }
        parent::tear_down();
    }

    /**
     * The site's client id.
     */
    protected static function siteCid(): string
    {
        return self::CID;
    }

    /**
     * Replaces the loaded plugin's callbacks with those of a new plugin, which reads the options again (its client id
     * among them); WP_UnitTestCase restores the hooks after each test.
     */
    protected static function reloadPlugin(): void
    {
        global $wp_filter, $wpdb;
        foreach ($wp_filter as $hook => $callbacks) {
            foreach ($callbacks->callbacks as $priority => $registered) {
                foreach ($registered as $callback) {
                    if (self::isPlugins($callback['function'])) {
                        remove_filter((string) $hook, $callback['function'], (int) $priority);
                    }
                }
            }
        }
        Plugin::create(QUELORA_COMMENTS_FILE, $wpdb)->register();
        $GLOBALS['wp_rest_server'] = null;
    }

    /**
     * Whether a callback is the plugin's (not a test's).
     */
    private static function isPlugins(mixed $function): bool
    {
        $class = null;
        if (is_array($function) && is_object($function[0])) {
            $class = get_class($function[0]);
        } elseif ($function instanceof Closure) {
            $class = (new ReflectionFunction($function))->getClosureScopeClass()?->getName();
        }

        return null !== $class && str_starts_with($class, 'Quelora\\Comments\\')
            && !str_starts_with($class, 'Quelora\\Comments\\Tests\\');
    }

    /**
     * A package of the cloud: the files given (collection name => lines, and optionally `client.json` => its JSON)
     * with a manifest computed for them; `$manifest` overrides members of the manifest.
     *
     * @param array<string, list<string>|string> $files
     * @param array<string, mixed>              $manifest
     */
    protected function cloudPackage(array $files, array $manifest = []): string
    {
        $collections = [];
        $contents = [];
        $client = null;
        foreach ($files as $name => $value) {
            if ('client.json' === $name) {
                $content = is_string($value) ? $value : '';
                $client = ['file' => 'client.json', 'sha256' => hash('sha256', $content)];
                $contents['client.json'] = $content;
                continue;
            }
            $lines = is_array($value) ? $value : [];
            $content = [] === $lines ? '' : implode("\n", $lines) . "\n";
            $contents[$name . '.jsonl'] = $content;
            $collections[$name] = [
                'file' => $name . '.jsonl',
                'count' => count($lines),
                'sha256' => hash('sha256', $content),
            ];
        }
        $document = array_merge([
            'format' => 'quelora-migration',
            'schema_version' => 1,
            'direction' => 'cloud-to-self-hosted',
            'generator' => ['name' => 'quelora-cloud', 'version' => 'test'],
            'created_at' => Manifest::time((int) floor(microtime(true) * 1000)),
            'site' => ['cid' => self::siteCid(), 'url' => 'https://example.test'],
            'collections' => (object) $collections,
            'excluded' => ['enterpriseprofiles' => 3, 'pushsubscriptions' => 2, 'fields' => ['profiles.passkeys']],
            'warnings' => ['Synthetic warning of the package.'],
        ], null === $client ? [] : ['client' => $client], $manifest);

        return $this->zip(['manifest.json' => (string) wp_json_encode($document)] + $contents);
    }

    /**
     * A ZIP of the files, deflated as Quelora Cloud's export writes them.
     *
     * @param array<string, string> $files
     */
    protected function zip(array $files): string
    {
        $path = (string) wp_tempnam('quelora-import-test.zip');
        $this->temporary[] = $path;
        $zip = new ZipArchive();
        $this->assertTrue(true === $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
            $zip->setCompressionName($name, ZipArchive::CM_DEFLATE);
        }
        $zip->close();

        return $path;
    }

    /**
     * Uploads a package in slices and asks for its check; returns the answer of the check.
     *
     * @return array<string, mixed>
     */
    protected function upload(string $path, int $slice = 4096): array
    {
        if (!current_user_can('manage_options')) {
            $this->logIn('administrator');
        }
        $data = (string) file_get_contents($path);
        $begun = $this->call('POST', '/cloud/import', ['size' => strlen($data), 'name' => 'quelora-export.zip']);
        $this->assertSame(201, $begun->get_status(), (string) wp_json_encode($this->body($begun)));
        for ($offset = 0; $offset < strlen($data); $offset += $slice) {
            $sent = $this->chunk($offset, substr($data, $offset, $slice));
            $this->assertSame(200, $sent->get_status(), (string) wp_json_encode($this->body($sent)));
        }
        $checked = $this->call('POST', '/cloud/import/check');
        $this->assertContains($checked->get_status(), [200, 202], (string) wp_json_encode($this->body($checked)));

        return (array) $this->body($checked)['import'];
    }

    /**
     * One slice of an upload, as the raw body.
     */
    protected function chunk(int $offset, string $data): WP_REST_Response
    {
        $request = new WP_REST_Request('POST', '/quelora/v1/admin/cloud/import/chunk');
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('Content-Type', 'application/octet-stream');
        $request->set_query_params(['offset' => (string) $offset]);
        $request->set_body($data);

        return rest_do_request($request);
    }

    /**
     * Uploads, checks and waits until the package is ready (or refused).
     *
     * @return array<string, mixed>
     */
    protected function checked(string $path): array
    {
        $this->upload($path);

        return $this->settleImport();
    }

    /**
     * Confirms and runs the import to its end.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    protected function confirmed(array $body = ['users' => 'unlinked']): array
    {
        $confirmed = $this->call('POST', '/cloud/import/confirm', $body);
        $this->assertSame(202, $confirmed->get_status(), (string) wp_json_encode($this->body($confirmed)));

        return $this->settleImport();
    }

    /**
     * A whole import: upload, check, confirm, run.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    protected function imported(string $path, array $body = ['users' => 'unlinked']): array
    {
        $ready = $this->checked($path);
        $this->assertSame('ready', $ready['status'], (string) wp_json_encode($ready));
        $done = $this->confirmed($body);
        $this->assertSame('done', $done['status'], (string) wp_json_encode($done));

        return $done;
    }

    /**
     * Runs the queue until the import neither checks nor imports.
     *
     * @return array<string, mixed>
     */
    protected function settleImport(int $rounds = 50): array
    {
        $state = [];
        for ($round = 0; $round < $rounds; ++$round) {
            do_action(JobScheduler::RUN_HOOK);
            $state = $this->importState();
            if (!in_array($state['status'], ['checking', 'importing'], true)) {
                return $state;
            }
            $this->makeJobsDue();
        }
        $this->fail('The import did not settle: ' . wp_json_encode($state));
    }

    /**
     * GET /cloud/import's `import`.
     *
     * @return array<string, mixed>
     */
    protected function importState(): array
    {
        $response = $this->call('GET', '/cloud/import');
        $this->assertSame(200, $response->get_status());

        return (array) $this->body($response)['import'];
    }

    /**
     * Every row of the community tables, by table, in `_id` order.
     *
     * @return array<string, list<array<string, string|null>>>
     */
    protected static function snapshot(): array
    {
        global $wpdb;
        $rows = [];
        foreach (self::TABLES as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test reading the plugin's own tables.
            $found = $wpdb->get_results(
                $wpdb->prepare('SELECT * FROM %i ORDER BY _id', $wpdb->prefix . 'quelora_' . $table),
                ARRAY_A
            );
            $rows[$table] = is_array($found) ? array_values($found) : [];
        }

        return $rows;
    }

    /**
     * Empties the community tables.
     */
    protected static function emptyCommunity(): void
    {
        global $wpdb;
        foreach (self::TABLES as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test emptying the plugin's own tables.
            $wpdb->query($wpdb->prepare('DELETE FROM %i', $wpdb->prefix . 'quelora_' . $table));
        }
    }

    /**
     * The files of a package the plugin's export made of the site's data, without its manifest.
     *
     * @return array<string, list<string>|string> Collection name => lines; `client.json` => its JSON.
     */
    protected function exportedFiles(): array
    {
        $state = $this->exportAll();
        $this->assertSame('done', $state['status'], (string) wp_json_encode($state));
        $files = [];
        foreach (self::packageFiles(self::packagePath()) as $name => $content) {
            if ('manifest.json' === $name) {
                continue;
            }
            if ('client.json' === $name) {
                $files[$name] = $content;
                continue;
            }
            $files[substr($name, 0, -6)] = array_values(array_filter(
                explode("\n", $content),
                static fn (string $line): bool => '' !== $line
            ));
        }

        return $files;
    }
}
