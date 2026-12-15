<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Admin;

use Closure;
use Quelora\Comments\Extensions\ExtensionFailure;
use Quelora\Comments\Extensions\ExtensionSwitch;
use Quelora\Comments\Extensions\Gamification\Content\ContentTranslations;
use Quelora\Comments\Extensions\Gamification\GamificationConfig;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\ApiDate;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use stdClass;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET` and `PUT /gamification/config` of the admin API (specs/gamification.md §6.2): the extension's settings and
 * its switch. They are the extension's settings routes (Extension::settingsControllers()), registered whether it is
 * on or off, and answered by this controller in both modes (cloud policy `local`).
 *
 * `enabled: true` turns gamification on before answering (its tables and defaults, ExtensionSwitch::enable());
 * `false` turns it off and keeps the data. In cloud mode gamification is the cloud's (§10.1): the settings are read,
 * never written, and nothing turns it on (decision D119).
 */
final class ConfigController extends AdminController
{
    public const PATH = '/gamification/config';

    /** The refusal of every write in cloud mode (§6.2). */
    public const CLOUD_MODE = 'Gamification is managed by the cloud while the site is in cloud mode';

    /** The refusal when turning it on failed (a migration failed or runs in another request). */
    public const ENABLE_FAILED = 'Gamification could not be turned on. Try again in a minute.';

    /** `resetStrategy` values, stored and answered only (Q4). */
    private const RESET_STRATEGIES = ['NEVER', 'MONTHLY', 'YEARLY'];

    /** @var Closure(): bool */
    private Closure $cloud;

    /** @var Closure(): array{name: string, singularName: string, symbol: string} */
    private Closure $currency;

    /**
     * @param Closure(): bool                                                  $cloud    Whether the site is in cloud
     *                                                                                   mode.
     * @param Closure(): array{name: string, singularName: string, symbol: string} $currency The default currency, in
     *                                                                                   the site language.
     */
    public function __construct(
        private ExtensionSwitch $switch,
        private GamificationConfig $config,
        private ObjectIdGenerator $ids,
        private Clock $clock,
        Closure $cloud,
        Closure $currency
    ) {
        $this->cloud = $cloud;
        $this->currency = $currency;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                self::PATH,
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->json($this->document()),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'PUT',
                self::PATH,
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->update($request),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    /**
     * Validates the whole body first, then turns the switch and saves the settings.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function update(WP_REST_Request $request): WP_REST_Response
    {
        try {
            $body = Input::body($request);
            $enabled = array_key_exists('enabled', $body) ? Fields::boolean($body['enabled'], 'Invalid enabled') : null;
            $changes = self::changes($body);
            if (($this->cloud)()) {
                throw new Invalid(self::CLOUD_MODE);
            }
        } catch (Invalid $invalid) {
            return $invalid->response();
        }
        if (true === $enabled && !$this->switch->isEnabled()) {
            try {
                $this->switch->enable();
            } catch (ExtensionFailure) {
                return (new Invalid(self::ENABLE_FAILED))->response();
            }
            // The first enable wrote the defaults in this request.
            $this->config->forget();
        } elseif (false === $enabled) {
            $this->switch->disable();
        }
        if ([] !== $changes) {
            $this->save($changes);
        }

        return $this->json(['success' => true, 'config' => $this->document()]);
    }

    /**
     * The settings the body changes, validated: `currency.name`, `currency.singularName`, `currency.symbol`,
     * `currency.translations`, `resetStrategy`, `effects.gifRequiresItem`.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed> Paths (`currency.name`) to values.
     * @throws Invalid
     */
    private static function changes(array $body): array
    {
        $changes = [];
        if (array_key_exists('currency', $body)) {
            $currency = Fields::object($body['currency'], 'Invalid currency');
            foreach (['name' => 32, 'singularName' => 32, 'symbol' => 8] as $field => $max) {
                if (array_key_exists($field, $currency)) {
                    $changes['currency.' . $field] = Fields::text($currency[$field], 1, $max, 'Invalid currency');
                }
            }
            if (array_key_exists('translations', $currency)) {
                // The whole object: it replaces the stored one (§3.13).
                $changes['currency.translations'] = Fields::translations(
                    ContentTranslations::CURRENCY,
                    $currency['translations']
                );
            }
        }
        if (array_key_exists('resetStrategy', $body)) {
            $changes['resetStrategy'] = Fields::oneOf(
                $body['resetStrategy'],
                self::RESET_STRATEGIES,
                'Invalid resetStrategy'
            );
        }
        if (array_key_exists('effects', $body)) {
            $effects = Fields::object($body['effects'], 'Invalid effects');
            if (array_key_exists('gifRequiresItem', $effects)) {
                $changes['effects.gifRequiresItem'] = Fields::boolean(
                    $effects['gifRequiresItem'],
                    'Invalid effects'
                );
            }
        }

        return $changes;
    }

    /**
     * Writes the changes over the stored settings (or the defaults, before the first enable).
     *
     * @param array<string, mixed> $changes
     */
    private function save(array $changes): void
    {
        $settings = $this->settings();
        foreach ($changes as $path => $value) {
            [$group, $field] = array_pad(explode('.', $path, 2), 2, null);
            if (null === $field) {
                $settings[$group] = $value;
            } elseif ([] === $value) {
                // No translation left.
                unset($settings[$group][$field]);
            } else {
                $settings[$group][$field] = $value;
            }
        }
        $settings['updated_at'] = SqlDateTime::fromMilliseconds($this->clock->milliseconds());
        $this->config->save($settings);
    }

    /**
     * The stored settings completed with the defaults of any part missing.
     *
     * @return array{_id: string, currency: array<string, mixed>, resetStrategy: string, updated_at: string,
     *               effects: array{gifRequiresItem: bool}}
     */
    private function settings(): array
    {
        $stored = $this->config->read();
        $currency = ($this->currency)();
        foreach (array_keys($currency) as $field) {
            if (is_string($stored['currency'][$field] ?? null)) {
                $currency[$field] = $stored['currency'][$field];
            }
        }
        $translations = ContentTranslations::read(
            ContentTranslations::CURRENCY,
            $stored['currency']['translations'] ?? null
        );
        if ([] !== $translations) {
            $currency['translations'] = $translations;
        }
        $reset = $stored['resetStrategy'] ?? null;
        $updated = $stored['updated_at'] ?? null;

        return [
            '_id' => is_string($stored['_id'] ?? null) ? $stored['_id'] : $this->ids->generate(),
            'currency' => $currency,
            'resetStrategy' => in_array($reset, self::RESET_STRATEGIES, true) ? $reset : 'NEVER',
            'updated_at' => is_string($updated)
                ? $updated
                : SqlDateTime::fromMilliseconds($this->clock->milliseconds()),
            'effects' => ['gifRequiresItem' => true === ($stored['effects']['gifRequiresItem'] ?? null)],
        ];
    }

    /**
     * The GET body: the stored document with the switch as `enabled`; before the first enable, the cloud's answer
     * for a missing document (§6.2).
     *
     * @return array<string, mixed>
     */
    private function document(): array
    {
        $enabled = $this->switch->isEnabled();
        if (!$this->config->exists()) {
            return [
                'cid' => AdminCid::LOCAL,
                'enabled' => $enabled,
                'currency' => ($this->currency)() + ['translations' => new stdClass()],
                'resetStrategy' => 'NEVER',
            ];
        }
        $settings = $this->settings();
        $currency = $settings['currency'];
        // Additive (§3.13): the currency's translations, `{}` when there is none.
        $translations = is_array($currency['translations'] ?? null) ? $currency['translations'] : [];
        $currency['translations'] = ContentTranslations::object($translations);

        return [
            '_id' => $settings['_id'],
            'cid' => AdminCid::LOCAL,
            'enabled' => $enabled,
            'currency' => $currency,
            'resetStrategy' => $settings['resetStrategy'],
            'updated_at' => ApiDate::fromSql($settings['updated_at']),
            'effects' => $settings['effects'],
            '__v' => 0,
        ];
    }
}
