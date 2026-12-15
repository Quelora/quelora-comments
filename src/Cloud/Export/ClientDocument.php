<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

use Closure;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\SiteDescription;

/**
 * The package's `client.json` (specs/data-model.md §15.3): the tenant configuration with the tree of the cloud's
 * `Client.config`, from the `quelora_settings` and `quelora_post_config` options.
 *
 * No `cid` (it travels in the manifest, D99) and no `login` (D12: the cloud issues its own widget secret; the local
 * one, `quelora_comments_jwt_secret`, never leaves the site). Provider keys are in plain text: the cloud encrypts them
 * with its own key on import, and the package is a secret the Cloud tab says to keep safe.
 */
final class ClientDocument
{
    /** The file name in the package. */
    public const FILE = 'client.json';

    /** @var Closure(): string */
    private Closure $siteUrl;

    /**
     * @param SiteSettingsStore   $settings    The site configuration.
     * @param SitePostConfigStore $postConfig  The site's comment defaults.
     * @param SiteDescription     $description The client description.
     * @param Closure(): string   $siteUrl     The site's address (`home_url()`).
     */
    public function __construct(
        private SiteSettingsStore $settings,
        private SitePostConfigStore $postConfig,
        private SiteDescription $description,
        Closure $siteUrl
    ) {
        $this->siteUrl = $siteUrl;
    }

    /**
     * The document, and a warning for each secret that could not be decrypted (exported empty).
     *
     * @return array{document: array<string, mixed>, warnings: list<string>}
     */
    public function build(): array
    {
        $export = $this->settings->load()->forExport();
        $warnings = array_map(
            static fn (string $path): string => "The secret {$path} cannot be decrypted on this site and is empty in "
                . 'client.json: enter it again in the cloud.',
            $export['unreadable']
        );

        return [
            'document' => [
                'description' => $this->description->current(),
                'siteUrl' => ($this->siteUrl)(),
                'config' => self::reveal($export['config']),
                'postConfig' => $this->postConfig->current(),
                'enterpriseModules' => [],
                'communityPlugins' => [],
            ],
            'warnings' => $warnings,
        ];
    }

    /**
     * The configuration with each secret in plain text ('' when not stored): the only place the export reveals one.
     *
     * @param array<mixed> $tree
     * @return array<mixed>
     */
    private static function reveal(array $tree): array
    {
        foreach ($tree as $key => $value) {
            if ($value instanceof Secret) {
                $tree[$key] = $value->hasValue() ? $value->reveal() : '';
            } elseif (is_array($value)) {
                $tree[$key] = self::reveal($value);
            }
        }

        return $tree;
    }
}
