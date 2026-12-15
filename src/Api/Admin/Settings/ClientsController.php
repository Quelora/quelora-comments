<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Settings;

use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigRules;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteConfigRules;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\SiteDescription;
use Quelora\Comments\Infrastructure\Text\JsString;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The site's settings as the original's client (specs/admin-api.md S1 `GET /user/clients`, S2
 * `PUT /client/update-cid`).
 *
 * S2 checks everything it received before it writes anything, so a refused request changes nothing. Secrets follow
 * decision D46 (SiteSettingsStore::save()): the mask keeps the stored secret. `config.login` and `config.cors`, the
 * URLs and the dropped subtrees are ignored; `postConfig` is merged over the stored tree (Defect D1).
 */
final class ClientsController extends AdminController
{
    /** S2's refusal of a `cid` other than the site's. */
    public const ACCESS_DENIED = 'Access denied to this client';

    /**
     * @param SiteClient          $client      The site as a client object.
     * @param SiteSettingsStore   $settings    The `config` tree.
     * @param SitePostConfigStore $postConfig  The `postConfig` tree.
     * @param SiteDescription     $description The site's label.
     */
    public function __construct(
        private SiteClient $client,
        private SiteSettingsStore $settings,
        private SitePostConfigStore $postConfig,
        private SiteDescription $description
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/user/clients',
                AdminCapability::CONTENT,
                fn (): WP_REST_Response => $this->list(),
                cloud: CloudPolicy::S1
            ),
            new AdminRoute(
                'PUT',
                '/client/update-cid',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->update($request),
                cloud: CloudPolicy::S2
            ),
        ];
    }

    /**
     * S1: the site as the one client; without its configuration for users who may not change it.
     */
    private function list(): WP_REST_Response
    {
        $client = current_user_can(AdminCapability::SETTINGS)
            ? $this->client->forSettings()
            : $this->client->forModerators();

        return $this->json(['clients' => [$client]]);
    }

    /**
     * S2: saves the description, `config` and `postConfig`.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function update(WP_REST_Request $request): WP_REST_Response
    {
        $body = Input::body($request);
        $description = $body['description'] ?? null;
        if (!is_string($description) || '' === JsString::trim($description)) {
            return $this->error(400, 'Valid description is required');
        }
        if (!AdminCid::accepts($body['cid'] ?? null)) {
            return $this->error(403, self::ACCESS_DENIED);
        }

        try {
            $description = $this->description->check($description);
            $config = self::tree($body, 'config');
            $postConfig = self::tree($body, 'postConfig');
            if (null !== $config) {
                SiteConfigRules::check(SiteConfigRules::withoutLegacyKeys($config));
            }
            if (null !== $postConfig) {
                SitePostConfigRules::check($postConfig);
            }
            if (null !== $config) {
                $this->settings->save($config);
            }
            if (null !== $postConfig) {
                $this->postConfig->save($postConfig);
            }
            $this->description->save($description);
        } catch (InvalidSettings $invalid) {
            return $this->error(400, $invalid->getMessage());
        }

        return $this->json([
            'success' => true,
            'message' => 'Client updated successfully',
            'client' => $this->client->saved(),
        ]);
    }

    /**
     * A sub-object of the body when present and truthy (the original assigns it only then). The cloud adapter's S2
     * reads the body with the same rule.
     *
     * @param array<mixed> $body
     * @return array<mixed>|null
     * @throws InvalidSettings When it is present but not an object.
     */
    public static function tree(array $body, string $key): ?array
    {
        $value = $body[$key] ?? null;
        if (!JsValue::truthy($value)) {
            return null;
        }
        if (!is_array($value) || ([] !== $value && JsValue::isList($value))) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; a JSON error body.
            throw InvalidSettings::because(sprintf("Configuration for '%s' must be an object", $key));
        }

        return $value;
    }
}
