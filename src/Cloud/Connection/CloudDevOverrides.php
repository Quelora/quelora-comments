<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Connection;

use Closure;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * Development overrides of the cloud connection (`quelora_comments_cloud_dev`, specs/cloud-mode.md §2):
 * `{"dashboardApiUrl": "...", "publicApiUrl": "...", "allowIntegrationJwt": true}`, set with WP-CLI on a development
 * site. They are honoured only when `wp_get_environment_type()` is `local` or `development`; anywhere else they are
 * ignored, and so are `http` URLs and private hosts, which only a development environment accepts.
 */
final class CloudDevOverrides
{
    private const ENVIRONMENTS = ['local', 'development'];

    /** @var Closure(): string */
    private Closure $environment;

    /**
     * @param OptionStore        $options     The site's options.
     * @param Closure(): string  $environment Returns `wp_get_environment_type()`.
     */
    public function __construct(private OptionStore $options, Closure $environment)
    {
        $this->environment = $environment;
    }

    /**
     * Whether the site runs on a development environment, where the overrides, `http` URLs and private hosts are
     * accepted.
     */
    public function honoured(): bool
    {
        return in_array(($this->environment)(), self::ENVIRONMENTS, true);
    }

    /**
     * The dashboard API URL override, or null.
     */
    public function dashboardApiUrl(): ?string
    {
        return $this->url('dashboardApiUrl');
    }

    /**
     * The public API URL override, or null.
     */
    public function publicApiUrl(): ?string
    {
        return $this->url('publicApiUrl');
    }

    /**
     * Whether requests that need a site key may be signed with the widget secret instead (decision D94's development
     * stopgap; the cloud must accept it, "C1-min").
     */
    public function allowIntegrationJwt(): bool
    {
        return $this->honoured() && true === ($this->read()['allowIntegrationJwt'] ?? null);
    }

    /**
     * What the status route shows: the honoured values only.
     *
     * @return array{honoured: bool, dashboardApiUrl: string|null, publicApiUrl: string|null,
     *               allowIntegrationJwt: bool}
     */
    public function describe(): array
    {
        return [
            'honoured' => $this->honoured(),
            'dashboardApiUrl' => $this->dashboardApiUrl(),
            'publicApiUrl' => $this->publicApiUrl(),
            'allowIntegrationJwt' => $this->allowIntegrationJwt(),
        ];
    }

    /**
     * A URL member when honoured and valid.
     */
    private function url(string $name): ?string
    {
        if (!$this->honoured()) {
            return null;
        }
        $value = $this->read()[$name] ?? null;

        return is_string($value) ? ConnectionString::baseUrl($value, true) : null;
    }

    /**
     * The option's object.
     *
     * @return array<mixed>
     */
    private function read(): array
    {
        $value = $this->options->get(OptionNames::CLOUD_DEV);
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return JsValue::isObject($value) ? $value : [];
    }
}
