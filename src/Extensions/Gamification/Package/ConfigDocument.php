<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Package;

use Quelora\Comments\Cloud\Export\ExportBatch;
use Quelora\Comments\Cloud\Export\ExportSource;
use Quelora\Comments\Extensions\Gamification\GamificationConfig;

/**
 * `gamificationconfigs` of a migration package: one document, the site's settings (option
 * `quelora_gamification_config`) with the extension's switch as `enabled` (specs/gamification.md §3.2, §10.2).
 */
final class ConfigDocument implements ExportSource
{
    public const COLLECTION = 'gamificationconfigs';

    /**
     * @param GamificationConfig $config  The settings.
     * @param bool               $enabled Whether the extension is on.
     */
    public function __construct(private GamificationConfig $config, private bool $enabled)
    {
    }

    public function collection(): string
    {
        return self::COLLECTION;
    }

    public function count(): int
    {
        return $this->config->exists() ? 1 : 0;
    }

    public function batch(string $after, int $limit): ExportBatch
    {
        if ('' !== $after || !$this->config->exists()) {
            return new ExportBatch([], $after, false);
        }
        $document = ExportDocuments::config($this->config->read(), $this->enabled);

        return new ExportBatch([$document], (string) $document['_id']['$oid'], false);
    }
}
