<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Settings;

use Closure;
use Quelora\Comments\Domain\Moderation\Llm\ModerationAnalysis;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use WP_REST_Response;

/**
 * Whether WordPress's AI Client can answer the AI moderation, for Settings → AI moderation, which tells the
 * administrator what is missing: the moderation has no provider or key of its own (WordPress.org review of
 * 2026-12-27). Only `manage_options` users; policy local: it is about this site's WordPress, in every mode.
 *
 * - `GET /settings/ai-moderation`: `{"success": true, "state": string, "connectorsUrl": string}`. `state` is one of
 *   AiClient's: `ready`, `needs_wordpress` (WordPress older than 7.0), `disabled` (AI turned off on the site),
 *   `no_provider` (no provider with text generation set up in Settings → Connectors) or `prevented` (the site
 *   prevents the prompt). It is asked with the saved model parameters; no text is sent to a model.
 *   `connectorsUrl` is the address of Settings → Connectors, `""` where WordPress has no such screen.
 */
final class AiModerationController extends AdminController
{
    /** @var Closure(): string */
    private Closure $connectorsUrl;

    /**
     * @param SiteSettingsStore  $settings      The saved `moderation` module.
     * @param ModerationAnalysis $moderation    The moderation service.
     * @param Closure(): string  $connectorsUrl The address of Settings → Connectors, `""` without one.
     */
    public function __construct(
        private SiteSettingsStore $settings,
        private ModerationAnalysis $moderation,
        Closure $connectorsUrl
    ) {
        $this->connectorsUrl = $connectorsUrl;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/settings/ai-moderation',
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->json([
                    'success' => true,
                    'state' => $this->moderation->state($this->settings->load()->module('moderation')),
                    'connectorsUrl' => ($this->connectorsUrl)(),
                ]),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }
}
