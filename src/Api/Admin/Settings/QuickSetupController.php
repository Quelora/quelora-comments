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
use Quelora\Comments\Infrastructure\Settings\SetupState;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\SiteDescription;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The setup wizard's save (specs/admin-api.md S3 `PATCH /client/:cid/quick-setup`): the site's label, its content
 * placement (`config.entityConfig`) and its language.
 *
 * WordPress owns what the rest of the original's payload set: the site URL (read-only), logins (`config.login`) and
 * the widget's origin (`config.cors`, same-origin), so they are ignored. The language sets only
 * `config.language.default`, where the original replaced the module and erased the language-detection settings
 * (Defect D6). The rest of the configuration goes through the same validators and secret handling as S2: the
 * stored secrets are sent back masked, which keeps them.
 *
 * The placement is changed only when the request has a `config.entityConfig` object; the original also reset it when
 * the object was missing, which would drop the plugin's deterministic anchors (decision D17) on a partial request.
 * The site's post defaults are not seeded: a site that never saved them already has them (SitePostConfigStore), and
 * the original's seed (the Post.config defaults) would turn content moderation on for every post.
 *
 * A successful save completes the site's setup (SetupState): the admin app stops opening the wizard first. A refused
 * request leaves the site as it was.
 */
final class QuickSetupController extends AdminController
{
    /** S3's refusal of a `cid` other than the site's (with the original's full stop). */
    public const ACCESS_DENIED = 'Access denied to this client.';

    /**
     * @param SiteClient        $client      The site as a client object.
     * @param SiteSettingsStore $settings    The `config` tree.
     * @param SiteDescription   $description The site's label.
     * @param SetupState        $setup       Whether the site is set up.
     */
    public function __construct(
        private SiteClient $client,
        private SiteSettingsStore $settings,
        private SiteDescription $description,
        private SetupState $setup
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'PATCH',
                '/client/(?P<cid>[A-Za-z0-9_-]+)/quick-setup',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->setup($request),
                cloud: CloudPolicy::S3
            ),
        ];
    }

    /**
     * S3. Everything is checked before anything is written, so a refused request changes nothing.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function setup(WP_REST_Request $request): WP_REST_Response
    {
        if (!AdminCid::accepts(Input::path($request, 'cid'))) {
            return $this->error(403, self::ACCESS_DENIED);
        }
        $body = Input::body($request);

        try {
            $label = self::firstText($body['description'] ?? null, $body['siteName'] ?? null);
            $description = null === $label ? null : $this->description->check($label);
            $config = $this->settings->load()->forBrowser();
            $incoming = $body['config'] ?? null;
            $entity = JsValue::isObject($incoming) ? (((array) $incoming)['entityConfig'] ?? null) : null;
            if (JsValue::isObject($entity)) {
                $config['entityConfig'] = self::placement(
                    is_array($config['entityConfig'] ?? null) ? $config['entityConfig'] : [],
                    (array) $entity
                );
            }
            $language = $body['language'] ?? null;
            if (is_string($language) && '' !== trim($language)) {
                $module = is_array($config['language'] ?? null) ? $config['language'] : [];
                $config['language'] = ['default' => sanitize_text_field($language)] + $module;
            }
            $this->settings->save($config);
            if (null !== $description) {
                $this->description->save($description);
            }
            $this->setup->complete();
        } catch (InvalidSettings $invalid) {
            return $this->error(400, $invalid->getMessage());
        }

        return $this->json(['success' => true, 'client' => $this->client->afterQuickSetup()]);
    }

    /**
     * The wizard's placement over the stored one, as the original built it: each text field from the request, else
     * the stored value, else the original's default; `goTo` and `deterministic` only when the request sets them true.
     * The cloud adapter's S3 applies it to the cloud's `entityConfig`.
     *
     * @param array<mixed> $stored   The stored `entityConfig`, with its defaults.
     * @param array<mixed> $incoming The request's `entityConfig`.
     * @return array<mixed>
     */
    public static function placement(array $stored, array $incoming): array
    {
        $placement = JsValue::isObject($incoming['interactionPlacement'] ?? null)
            ? (array) $incoming['interactionPlacement']
            : [];
        $text = static fn (array $tree, string $key): mixed
            => JsValue::truthy($tree[$key] ?? null) ? $tree[$key] : null;

        return array_merge($stored, [
            'selector' => $text($incoming, 'selector') ?? $text($stored, 'selector') ?? 'article',
            'entityIdAttribute' => $text($incoming, 'entityIdAttribute')
                ?? $text($stored, 'entityIdAttribute')
                ?? 'id',
            'goTo' => true === ($incoming['goTo'] ?? null),
            'hrefAttribute' => $text($incoming, 'hrefAttribute') ?? $text($stored, 'hrefAttribute') ?? 'href',
            'interactionPlacement' => [
                'position' => $text($placement, 'position') ?? 'after',
                'relativeTo' => $text($placement, 'relativeTo') ?? '',
                'deterministic' => true === ($placement['deterministic'] ?? null),
            ],
        ]);
    }

    /**
     * `description || siteName`: the first value that is a non-empty string.
     */
    private static function firstText(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            if (is_string($value) && '' !== $value) {
                return $value;
            }
        }

        return null;
    }
}
