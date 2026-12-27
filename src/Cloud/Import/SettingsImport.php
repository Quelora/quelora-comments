<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;
use Quelora\Comments\Infrastructure\Crypto\InvalidEncryptionKey;
use Quelora\Comments\Infrastructure\Settings\ConfigTree;
use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\Post\PostConfig;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteDefaults;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;

/**
 * `client.json` → options (specs/data-model.md §15.4): the cloud's modules the plugin stores (moderation, toxicity,
 * translation, language, captcha, authWidget, giphy, entityConfig) replace the site's, their secrets encrypted with
 * the site's key; a module the package does not carry, and the plugin's own `followers` (D89), stay as they are (the
 * plugin's `richContent`, D133, and `thread`, D146, are imported only from a package that carries them: the cloud's
 * never does); a masked secret keeps the stored one, and the cloud's AI moderation key is not imported: the site
 * holds none (SiteDefaults::DISCARDED_KEYS). `postConfig`, sanitized, is saved as the site's post
 * configuration. Every other section is the cloud's (`login`, `cors`, push, e-mail, …) and is listed as left out. A
 * part the site's rules refuse is not saved and is named in the report; the rest of the import goes on.
 */
final class SettingsImport
{
    public function __construct(private SiteSettingsStore $settings, private SitePostConfigStore $postConfig)
    {
    }

    /**
     * Applies a client document.
     *
     * @param array<string, mixed> $client The decoded `client.json`.
     * @return array{config: bool, postConfig: bool, errors: list<string>, ignored: list<string>}
     */
    public function apply(array $client): array
    {
        $errors = [];
        $ignored = [];
        $configSaved = false;
        $config = is_array($client['config'] ?? null) ? $client['config'] : [];
        $modules = array_values(array_diff(SiteDefaults::STORED_MODULES, ['followers']));
        if ([] !== $config) {
            $tree = $this->settings->load()->forBrowser();
            foreach ($config as $name => $module) {
                $name = (string) $name;
                if (in_array($name, $modules, true) && is_array($module)) {
                    $tree[$name] = $module;
                } elseif (!in_array($name, SiteDefaults::SYNTHETIC_MODULES, true)) {
                    $ignored[] = $name;
                }
            }
            try {
                $this->settings->save($tree);
                $configSaved = true;
            } catch (InvalidSettings $invalid) {
                $errors[] = 'config: ' . $invalid->getMessage();
            } catch (InvalidEncryptionKey | CryptoUnavailable) {
                $errors[] = 'config: the site cannot encrypt the provider keys.';
            }
        }
        $postSaved = false;
        $postConfig = $client['postConfig'] ?? null;
        if (is_array($postConfig) && [] !== $postConfig) {
            try {
                // Sanitized as a post's configuration first (keys the plugin does not know dropped, values of the wrong
                // type back to the defaults), so the cloud's extras do not make the site's rules refuse the whole tree.
                $merged = ConfigTree::merge($this->postConfig->current(), $postConfig);
                $this->postConfig->save(PostConfig::validate($merged));
                $postSaved = true;
            } catch (InvalidSettings $invalid) {
                $errors[] = 'postConfig: ' . $invalid->getMessage();
            }
        }

        return ['config' => $configSaved, 'postConfig' => $postSaved, 'errors' => $errors, 'ignored' => $ignored];
    }
}
