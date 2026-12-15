<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

use stdClass;

/**
 * The package's `manifest.json` (specs/migration-format.md "`manifest.json`"), written last, when every checksum is
 * known. `site.cid` is the only place the package names the tenant (D99): its documents never carry `cid`.
 */
final class Manifest
{
    /** The file name in the package. */
    public const FILE = 'manifest.json';

    /** The client file, listed with its digest under `client`. */
    public const CLIENT_FILE = ClientDocument::FILE;

    /** The format's name. */
    public const FORMAT = 'quelora-migration';

    /** The format's version: bumped on any incompatible change of field names or meaning. */
    public const SCHEMA_VERSION = 1;

    /** The direction of a package this plugin writes. */
    public const DIRECTION = 'self-hosted-to-cloud';

    /**
     * The manifest of a run whose files are all written.
     *
     * @param ExportRun                                                       $run       The run.
     * @param array{url: string, cid: string, locale: string, timezone: string} $site     The site.
     * @param string                                                          $version   The plugin version.
     * @param string                                                          $createdAt ISO 8601 UTC with
     *                                                                                   milliseconds.
     * @return array<string, mixed>
     */
    public static function of(ExportRun $run, array $site, string $version, string $createdAt): array
    {
        $collections = [];
        foreach ($run->collections as $collection) {
            // A folder of files (ExportFiles) is listed by its folder; its digest is that of its files' digests.
            $collections[$collection->name] = (null === $collection->dir
                ? ['file' => $collection->file()]
                : ['dir' => $collection->dir]) + [
                    'count' => $collection->count,
                    'sha256' => (string) $collection->sha256,
                ];
        }

        return [
            'format' => self::FORMAT,
            'schema_version' => self::SCHEMA_VERSION,
            'direction' => self::DIRECTION,
            'generator' => ['name' => 'quelora-comments', 'version' => $version],
            'created_at' => $createdAt,
            'site' => $site,
            'collections' => $collections,
            'client' => ['file' => self::CLIENT_FILE, 'sha256' => (string) $run->clientSha256],
            'excluded' => new stdClass(),
            'warnings' => $run->warnings,
        ];
    }

    /**
     * ISO 8601 in UTC with milliseconds, as the package writes times.
     */
    public static function time(int $milliseconds): string
    {
        $seconds = (int) floor($milliseconds / 1000);

        return gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%03dZ', $milliseconds - $seconds * 1000);
    }
}
