<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Post;

use Quelora\Comments\Infrastructure\Settings\ConfigTree;
use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\JsonOption;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * The site's defaults for posts: option `quelora_post_config`, the cloud client's `postConfig` (decision D10,
 * specs/data-model.md §11.3). It holds any subset of the Post.config tree.
 */
final class SitePostConfigStore
{
    /**
     * What a site that never saved its post defaults gets: the dashboard's form defaults
     * (`DEFAULT_CONFIG.postConfig` of `quelora-dashboard/src/hooks/useClient.js`), which is also what the settings
     * screens show for such a site, so what the administrator sees is what applies.
     */
    public const DEFAULTS = [
        'interaction' => [
            'allow_comments' => true,
            'allow_likes' => true,
            'allow_shares' => true,
            'allow_replies' => true,
        ],
        'moderation' => [
            'enable_toxicity_filter' => true,
            'enable_content_moderation' => false,
            'moderation_prompt' => '',
            'banned_words' => [],
        ],
        'limits' => [
            'comment_text' => 200,
            'reply_text' => 200,
        ],
        'editing' => [
            'allow_edits' => true,
            'allow_delete' => true,
            'edit_time_limit' => 5,
        ],
        'audio' => [
            'enable_mic_transcription' => false,
            'save_comment_audio' => false,
            'max_recording_seconds' => 60,
            'bitrate' => 16000,
        ],
        'comments' => [
            'allowGif' => false,
        ],
    ];

    private JsonOption $option;

    public function __construct(OptionStore $options)
    {
        $this->option = new JsonOption($options, OptionNames::POST_CONFIG);
    }

    /**
     * The site's post defaults as they apply: the stored tree merged over DEFAULTS. This is the site layer of the
     * post configuration (EffectivePostConfig) and the `postConfig` the admin API returns (it holds no secret).
     *
     * @return array<mixed>
     */
    public function current(): array
    {
        return ConfigTree::merge(self::DEFAULTS, $this->option->read());
    }

    /**
     * Validates and saves post defaults sent by the settings screens.
     *
     * The incoming tree is merged over the stored one instead of replacing it: the general post-settings dialog
     * sends only some sections, and replacing would erase the others (Defect D1 of specs/admin-api.md §6).
     *
     * @param array<mixed> $postConfig Decoded JSON object.
     *
     * @return array<mixed> current() after the save.
     *
     * @throws InvalidSettings With the original message; nothing is saved.
     */
    public function save(array $postConfig): array
    {
        SitePostConfigRules::check($postConfig);
        $this->option->write(ConfigTree::merge($this->option->read(), $postConfig));

        return $this->current();
    }
}
