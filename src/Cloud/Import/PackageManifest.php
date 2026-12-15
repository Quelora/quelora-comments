<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use DateTimeImmutable;
use Quelora\Comments\Infrastructure\Settings\ClientId;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages for JSON and logs, not HTML.

/**
 * The `manifest.json` of a package from Quelora Cloud (specs/migration-format.md "`manifest.json`"), checked before
 * anything else is read (step 1): the format, a schema version this plugin reads (any lower one too), the direction
 * `cloud-to-self-hosted`, the tenant's `cid`, the creation time, and each file's name, count and SHA-256.
 *
 * A folder of files (an extension's images, specs/gamification.md §10.2) is listed in `collections` by its folder,
 * `{"dir": "<folder>/", "count", "sha256"}`, the digest being that of its files' digests (FileDigests), and kept in
 * `directories`.
 *
 * @phpstan-type ManifestFile array{file: string, count: int, sha256: string}
 * @phpstan-type ManifestFolder array{dir: string, count: int, sha256: string}
 */
final class PackageManifest
{
    public const FILE = 'manifest.json';

    public const FORMAT = 'quelora-migration';

    /** The highest schema version this importer reads. */
    public const SCHEMA_VERSION = 1;

    public const DIRECTION = 'cloud-to-self-hosted';

    private const NAME = '/^[a-z][a-z0-9_]{0,63}$/D';

    private const SHA256 = '/^[0-9a-f]{64}$/D';

    private const FOLDER = '#^[a-z][a-z0-9_]{0,63}(?:/[a-z0-9_]{1,64}){0,3}/$#D';

    /**
     * @param string                       $cid         `site.cid`.
     * @param string                       $siteUrl     `site.url` ('' when absent).
     * @param int                          $createdAt   `created_at` in milliseconds since the epoch.
     * @param array<string, ManifestFile>  $collections The collection files by collection.
     * @param array{file: string, sha256: string}|null $client `client.json`, when the package has one.
     * @param array<string, int>           $excluded    Documents left in the cloud, by collection.
     * @param list<string>                 $fields      Fields left in the cloud.
     * @param list<string>                 $warnings    The package's warnings, shown as they are.
     * @param array{name: string, version: string} $generator Who made it.
     * @param int                          $schemaVersion The package's schema version.
     * @param array<string, ManifestFolder> $directories The folders of files by collection.
     */
    public function __construct(
        public string $cid,
        public string $siteUrl,
        public int $createdAt,
        public array $collections,
        public ?array $client,
        public array $excluded,
        public array $fields,
        public array $warnings,
        public array $generator,
        public int $schemaVersion,
        public array $directories = []
    ) {
    }

    /**
     * Reads and checks a manifest.
     *
     * @throws InvalidPackage
     */
    public static function parse(string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new InvalidPackage('invalid_manifest', 'manifest.json is not a JSON object.');
        }
        if (self::FORMAT !== ($data['format'] ?? null)) {
            throw new InvalidPackage('format', 'This is not a Quelora migration package.');
        }
        $version = $data['schema_version'] ?? null;
        if (!is_int($version) || $version < 1) {
            throw new InvalidPackage('invalid_manifest', 'The package has no valid schema_version.');
        }
        if ($version > self::SCHEMA_VERSION) {
            throw new InvalidPackage(
                'schema_version',
                'The package was made by a newer Quelora Cloud: update the plugin, then import it.'
            );
        }
        if (self::DIRECTION !== ($data['direction'] ?? null)) {
            throw new InvalidPackage(
                'direction',
                'This package was made for Quelora Cloud by a site: import a package exported from Quelora Cloud.'
            );
        }
        $site = is_array($data['site'] ?? null) ? $data['site'] : [];
        $cid = $site['cid'] ?? null;
        if (!is_string($cid) || !ClientId::isValid($cid)) {
            throw new InvalidPackage('invalid_manifest', 'The package names no valid site.cid.');
        }
        $created = $data['created_at'] ?? null;
        $createdAt = null;
        if (is_string($created) && 1 === preg_match('/^\d{4}-\d{2}-\d{2}T/', $created)) {
            try {
                $createdAt = (int) (new DateTimeImmutable($created))->format('Uv');
            } catch (\Exception) {
                $createdAt = null;
            }
        }
        if (null === $createdAt) {
            throw new InvalidPackage('invalid_manifest', 'The package has no valid created_at.');
        }

        $collections = [];
        $directories = [];
        foreach (is_array($data['collections'] ?? null) ? $data['collections'] : [] as $name => $entry) {
            $name = (string) $name;
            if (is_array($entry) && array_key_exists('dir', $entry)) {
                if (
                    1 !== preg_match(self::NAME, $name) || !is_string($entry['dir'])
                    || 1 !== preg_match(self::FOLDER, $entry['dir'])
                    || !is_int($entry['count'] ?? null) || $entry['count'] < 0
                    || !is_string($entry['sha256'] ?? null)
                    || 1 !== preg_match(self::SHA256, strtolower($entry['sha256']))
                ) {
                    throw new InvalidPackage('invalid_manifest', "The manifest's entry for {$name} is not valid.");
                }
                $directories[$name] = [
                    'dir' => $entry['dir'],
                    'count' => $entry['count'],
                    'sha256' => strtolower($entry['sha256']),
                ];
                continue;
            }
            if (
                1 !== preg_match(self::NAME, $name) || !is_array($entry)
                || ($entry['file'] ?? null) !== $name . '.jsonl'
                || !is_int($entry['count'] ?? null) || $entry['count'] < 0
                || !is_string($entry['sha256'] ?? null) || 1 !== preg_match(self::SHA256, strtolower($entry['sha256']))
            ) {
                throw new InvalidPackage('invalid_manifest', "The manifest's entry for {$name} is not valid.");
            }
            $collections[$name] = [
                'file' => $name . '.jsonl',
                'count' => $entry['count'],
                'sha256' => strtolower($entry['sha256']),
            ];
        }
        $client = null;
        if (isset($data['client'])) {
            $entry = $data['client'];
            if (
                !is_array($entry) || 'client.json' !== ($entry['file'] ?? null) || !is_string($entry['sha256'] ?? null)
                || 1 !== preg_match(self::SHA256, strtolower($entry['sha256']))
            ) {
                throw new InvalidPackage('invalid_manifest', "The manifest's client entry is not valid.");
            }
            $client = ['file' => 'client.json', 'sha256' => strtolower($entry['sha256'])];
        }

        $excluded = [];
        $fields = [];
        foreach (is_array($data['excluded'] ?? null) ? $data['excluded'] : [] as $key => $value) {
            if ('fields' === $key && is_array($value)) {
                $fields = array_values(array_map(
                    static fn ($field): string => substr((string) $field, 0, 100),
                    array_filter($value, 'is_string')
                ));
            } elseif (is_int($value) && $value > 0) {
                $excluded[substr((string) $key, 0, 100)] = $value;
            }
        }
        $warnings = [];
        foreach (is_array($data['warnings'] ?? null) ? $data['warnings'] : [] as $warning) {
            if (is_string($warning) && count($warnings) < 50) {
                $warnings[] = substr($warning, 0, 500);
            }
        }
        $generator = is_array($data['generator'] ?? null) ? $data['generator'] : [];

        return new self(
            strtoupper($cid),
            is_string($site['url'] ?? null) ? $site['url'] : '',
            $createdAt,
            $collections,
            $client,
            $excluded,
            array_slice($fields, 0, 200),
            $warnings,
            [
                'name' => substr((string) ($generator['name'] ?? ''), 0, 100),
                'version' => substr((string) ($generator['version'] ?? ''), 0, 50),
            ],
            $version,
            $directories
        );
    }

    /**
     * The stored form.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'cid' => $this->cid,
            'siteUrl' => $this->siteUrl,
            'createdAt' => $this->createdAt,
            'collections' => $this->collections,
            'client' => $this->client,
            'excluded' => $this->excluded,
            'fields' => $this->fields,
            'warnings' => $this->warnings,
            'generator' => $this->generator,
            'schemaVersion' => $this->schemaVersion,
            'directories' => $this->directories,
        ];
    }

    /**
     * A manifest from its stored form, or null.
     */
    public static function fromArray(mixed $value): ?self
    {
        if (!is_array($value) || !is_string($value['cid'] ?? null) || !is_int($value['createdAt'] ?? null)) {
            return null;
        }
        /** @var array<string, ManifestFile> $collections */
        $collections = is_array($value['collections'] ?? null) ? $value['collections'] : [];
        /** @var array{file: string, sha256: string}|null $client */
        $client = is_array($value['client'] ?? null) ? $value['client'] : null;
        /** @var array<string, int> $excluded */
        $excluded = is_array($value['excluded'] ?? null) ? $value['excluded'] : [];
        /** @var list<string> $fields */
        $fields = is_array($value['fields'] ?? null) ? $value['fields'] : [];
        /** @var list<string> $warnings */
        $warnings = is_array($value['warnings'] ?? null) ? $value['warnings'] : [];
        /** @var array<string, ManifestFolder> $directories */
        $directories = is_array($value['directories'] ?? null) ? $value['directories'] : [];
        /** @var array{name: string, version: string} $generator */
        $generator = is_array($value['generator'] ?? null) ? $value['generator'] : ['name' => '', 'version' => ''];

        return new self(
            $value['cid'],
            (string) ($value['siteUrl'] ?? ''),
            $value['createdAt'],
            $collections,
            $client,
            $excluded,
            $fields,
            $warnings,
            $generator,
            (int) ($value['schemaVersion'] ?? 1),
            $directories
        );
    }
}
