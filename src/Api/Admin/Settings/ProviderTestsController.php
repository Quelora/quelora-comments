<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Settings;

use Quelora\Comments\Domain\Moderation\Llm\ModerationAnalysis;
use Quelora\Comments\Domain\Moderation\Toxicity\ToxicityAnalysis;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminResponse;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\Site\SecretEndpoints;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\Site\ToxicitySecrets;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The provider tests of the settings screens, run on the configuration being edited: LLM moderation
 * (specs/admin-api.md S4 `POST /client/moderation`) and toxicity scoring (S5 `POST /client/:cid/test-toxicity`).
 *
 * The toxicity form sends secrets back as the mask (decision D46); the mask stands for the stored secret, which the
 * test uses, and only with the URL it was saved with (finding S-12: a new URL answers 400 and needs the key typed
 * again). A stored secret that cannot be decrypted counts as missing. The moderation has no secret: it asks
 * WordPress's AI Client, with the provider the site owner set up in Settings → Connectors. Nothing is saved.
 */
final class ProviderTestsController extends AdminController
{
    /**
     * @param SiteSettingsStore  $settings   The stored secrets, and S4's configuration when the body has none.
     * @param ModerationAnalysis $moderation The moderation service.
     * @param ToxicityAnalysis   $toxicity   The toxicity service.
     */
    public function __construct(
        private SiteSettingsStore $settings,
        private ModerationAnalysis $moderation,
        private ToxicityAnalysis $toxicity
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'POST',
                '/client/moderation',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->moderate($request),
                cloud: CloudPolicy::S4
            ),
            new AdminRoute(
                'POST',
                '/client/(?P<cid>[A-Za-z0-9_-]+)/test-toxicity',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->score($request),
                cloud: CloudPolicy::S5
            ),
        ];
    }

    /**
     * S4: `{success, isApproved, reason}`; no verdict counts as approved, as in the original, and the reason then
     * also says what went wrong with the provider (an HTTP status, a timeout, an answer that is not a verdict).
     *
     * When WordPress's AI Client cannot answer (WordPress older than 7.0, AI turned off, no provider with text
     * generation set up in Settings → Connectors, or the site prevents the prompt), nothing is sent: the reason says
     * so and `unavailable` names the state (AiClient), as the comment pipeline would let the comment pass unchecked.
     *
     * The original moderated with the saved configuration and the form's object as its `configJson` (Defect D3);
     * the form's own prompt and options are used here, the saved ones when the body has none. The request goes to
     * the site's real provider and its tokens are counted (specs/admin-api.md S4).
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function moderate(WP_REST_Request $request): WP_REST_Response
    {
        $body = Input::body($request);
        if (!AdminCid::accepts($body['cid'] ?? null)) {
            return AdminResponse::accessDenied();
        }
        $config = is_array($body['config'] ?? null) ? $body['config'] : $this->settings->load()->module('moderation');
        $text = is_string($body['text'] ?? null) ? $body['text'] : '';

        $result = $this->moderation->moderate($text, $config);
        $answer = [
            'success' => true,
            'isApproved' => true !== $result->isRejected,
            'reason' => null === $result->failure ? $result->reason : $result->reason . ' (' . $result->failure . ')',
        ];
        if (null !== $result->unavailable) {
            $answer['unavailable'] = $result->unavailable;
        }

        return $this->json($answer);
    }

    /**
     * S5: `{success, isPolite, scores}`.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function score(WP_REST_Request $request): WP_REST_Response
    {
        if (!AdminCid::accepts($request['cid'], ['new_client'])) {
            return AdminResponse::accessDenied();
        }
        $body = Input::body($request);
        $text = $body['text'] ?? null;
        if (!is_string($text) || '' === $text) {
            return $this->error(400, 'Text is required for analysis.');
        }
        $language = is_string($body['language'] ?? null) && '' !== $body['language'] ? $body['language'] : 'es';
        $config = is_array($body['toxicityConfig'] ?? null) ? $body['toxicityConfig'] : [];
        $settings = $this->settings->load();
        try {
            // Finding S-12: the stored key is tested only with the URL it was saved with.
            SecretEndpoints::check(['toxicity' => $config], ['toxicity' => $settings->module('toxicity')]);
        } catch (InvalidSettings $retype) {
            return $this->error(400, $retype->getMessage());
        }
        $config = ToxicitySecrets::revealed($config, $settings);

        // A provider failure answers no scores (S5 step 7), which the screen shows as a failed test; the comment
        // pipeline accepts the comment instead (SiteToxicityScorer).
        $result = $this->toxicity->analyze($text, $language, $config);

        return $this->json([
            'success' => true,
            'isPolite' => $result->isPolite,
            'scores' => null === $result->scores ? null : (object) $result->scores,
        ]);
    }
}
