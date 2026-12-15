<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Settings\Site\Rules\ToxicityRules;

/**
 * The `toxicity` module: toxicity scoring of new comments (specs/data-model.md §11.2, specs/services.md §5),
 * in the per-provider format and the legacy flat one (`apiKey`, `threshold`, `url`).
 */
final class ToxicitySettings extends ModuleSection
{
    /**
     * `Perspective` or `Detoxifi`, as stored (the original matches it case-insensitively).
     */
    public function provider(): string
    {
        return $this->string(['provider'], 'Perspective');
    }

    /**
     * Per-metric thresholds that are set, as numbers between 0 and 1; a missing metric is left to the scorer.
     *
     * @return array<string, int|float>
     */
    public function thresholds(): array
    {
        $thresholds = [];
        foreach (ToxicityRules::METRICS as $metric) {
            $value = $this->number(['thresholds', $metric]);
            if (null !== $value) {
                $thresholds[$metric] = $value;
            }
        }

        return $thresholds;
    }

    /**
     * Legacy single threshold, used for every metric when `thresholds` is absent; null when unset.
     */
    public function legacyThreshold(): int|float|null
    {
        return $this->number(['threshold']);
    }

    /**
     * API key of a provider (`providerDetails.<provider>.apiKey`).
     *
     * @throws UndecryptableSecret When the stored key cannot be decrypted.
     */
    public function providerApiKey(string $provider): Secret
    {
        return $this->secret('providerDetails', $provider, 'apiKey');
    }

    /**
     * Endpoint override of a provider; `""` for the provider's default.
     */
    public function providerUrl(string $provider): string
    {
        return $this->string(['providerDetails', $provider, 'url']);
    }

    /**
     * Legacy flat API key.
     *
     * @throws UndecryptableSecret When the stored key cannot be decrypted.
     */
    public function legacyApiKey(): Secret
    {
        return $this->secret('apiKey');
    }

    /**
     * Legacy flat endpoint; `""` when unset.
     */
    public function legacyUrl(): string
    {
        return $this->string(['url']);
    }

    /**
     * Provider options (`configJson`), `[]` when unset.
     *
     * @return array<mixed>
     */
    public function configJson(): array
    {
        return $this->object(['configJson']);
    }
}
