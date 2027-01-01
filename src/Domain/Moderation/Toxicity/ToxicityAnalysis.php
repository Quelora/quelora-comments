<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Toxicity;

use Quelora\Comments\Domain\Moderation\ModerationFailure;

/**
 * `toxicityService.analyze` (specs/services.md §5.3): picks the provider a `toxicity` configuration names, scores a
 * text with it and compares each score with its threshold. The settings screen's test (admin route S5) runs it on
 * the configuration being edited, the comment pipeline (SiteToxicityScorer) on the saved one.
 *
 * The provider's own entry of `providerDetails` gives its credentials when it holds a key or a URL; an entry without
 * either (the settings' defaults always add one per provider) leaves the legacy flat fields in charge, so a legacy
 * configuration keeps working.
 */
final class ToxicityAnalysis
{
    /** The normalized metrics, in the order thresholds are checked. */
    public const METRICS = ['toxicity', 'severe_toxicity', 'obscene', 'threat', 'insult', 'identity_attack'];

    /** Threshold of a metric without one, and of every metric when neither `thresholds` nor `threshold` is set. */
    public const DEFAULT_THRESHOLD = 0.8;

    /** The provider of a configuration that names none, lowercase. */
    private const DEFAULT_PROVIDER = 'detoxifi';

    /** Providers the plugin knows, lowercase. */
    private const KNOWN = ['detoxifi'];

    /**
     * Providers whose service ended, lowercase: a configuration that still names one (an import, the settings API)
     * scores nothing, as if the scoring were off. DropPerspective removes them from the stored settings.
     */
    private const ENDED = ['perspective'];

    /**
     * @param array<string, ToxicityProvider> $providers The available providers, by lowercase name (`detoxifi`).
     *                                                   A known provider without an implementation answers as a
     *                                                   failing one.
     */
    public function __construct(private array $providers = [])
    {
    }

    /**
     * Scores a text with a `toxicity` configuration whose secrets are plaintext.
     *
     * @param string       $text     The text.
     * @param string       $language Two-letter language of the text.
     * @param array<mixed> $config   The `toxicity` module; `[]` when there is none.
     */
    public function analyze(string $text, string $language, array $config): ToxicityResult
    {
        if ([] === $config) {
            return ToxicityResult::unscored();
        }
        if (false === ($config['enabled'] ?? null)) {
            return new ToxicityResult(true, []);
        }
        $name = self::provider($config);
        if (!in_array($name, self::KNOWN, true)) {
            return ToxicityResult::unscored();
        }
        $provider = $this->providers[$name] ?? null;
        if (null === $provider) {
            return ToxicityResult::unscored();
        }
        try {
            $scores = $provider->scores($text, $language, self::credentials($config, $name));
        } catch (ModerationFailure $failure) {
            return ToxicityResult::providerFailed($failure->getMessage());
        }

        $thresholds = self::thresholds($config);
        foreach ($scores as $metric => $score) {
            $limit = $thresholds[$metric] ?? self::DEFAULT_THRESHOLD;
            if (is_numeric($limit) && $score >= (float) $limit) {
                return new ToxicityResult(false, $scores);
            }
        }

        return new ToxicityResult(true, $scores);
    }

    /**
     * Whether the comment pipeline scores with a configuration (the gate of specs/services.md §5.1): it is enabled,
     * its provider's service still exists and it has a key or a URL. The original also required the legacy flat
     * `apiKey` (Defect D11), so a configuration made by the settings screen never ran; the intent is the screen's own
     * rule.
     *
     * @param array<mixed> $config The `toxicity` module, secrets in plaintext.
     */
    public static function runs(array $config): bool
    {
        if (true !== ($config['enabled'] ?? null)) {
            return false;
        }
        $name = self::provider($config);
        if (in_array($name, self::ENDED, true)) {
            return false;
        }
        $credentials = self::credentials($config, $name);

        return self::filled($credentials['apiKey'] ?? null) || self::filled($credentials['url'] ?? null);
    }

    /**
     * The configuration's provider, lowercase.
     *
     * @param array<mixed> $config
     */
    private static function provider(array $config): string
    {
        return strtolower(is_string($config['provider'] ?? null) ? $config['provider'] : self::DEFAULT_PROVIDER);
    }

    /**
     * The provider's entry of `providerDetails`, matched without regard to case, when it holds a key or a URL;
     * else the legacy flat fields.
     *
     * @param array<mixed> $config
     * @return array<string, mixed>
     */
    private static function credentials(array $config, string $name): array
    {
        $details = $config['providerDetails'] ?? null;
        if (is_array($details)) {
            foreach ($details as $key => $value) {
                $own = strtolower((string) $key) === $name && is_array($value);
                if ($own && (self::filled($value['apiKey'] ?? null) || self::filled($value['url'] ?? null))) {
                    return $value;
                }
            }
        }
        $options = is_array($config['configJson'] ?? null) ? $config['configJson'] : [];

        return [
            'apiKey' => $config['apiKey'] ?? null,
            'url' => $config['url'] ?? null,
            'languages' => $options['languages'] ?? null,
            'doNotStore' => $options['doNotStore'] ?? null,
        ];
    }

    /**
     * Whether a credential is a non-empty string.
     */
    private static function filled(mixed $value): bool
    {
        return is_string($value) && '' !== $value;
    }

    /**
     * `thresholds`, or the legacy `threshold` (default 0.8) for every metric.
     *
     * @param array<mixed> $config
     * @return array<mixed>
     */
    private static function thresholds(array $config): array
    {
        if (is_array($config['thresholds'] ?? null)) {
            return $config['thresholds'];
        }
        $legacy = $config['threshold'] ?? self::DEFAULT_THRESHOLD;

        return array_fill_keys(self::METRICS, $legacy);
    }
}
