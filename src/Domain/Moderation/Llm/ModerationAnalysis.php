<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Domain\Moderation\TokenUsage;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Text\JsString;

/**
 * `moderateService.moderate` (specs/services.md §6.3): sends the configured prompt, with the text in place of
 * `{text}` and the post's own rules appended (decision D23), to the provider a `moderation` configuration names,
 * records the tokens it used (§24) and reads the structured verdict of its reply (decision D24, VerdictFormat). The
 * comment pipeline runs it on the saved configuration (SiteContentModerator), the settings screen's test (admin
 * route S4) on the configuration being edited.
 *
 * Differences from the original: a reply that is not a verdict gives no verdict instead of approving (or rejecting
 * because it mentions `Comment Rejected`); an empty prompt is the settings screen's default prompt for the provider
 * instead of an empty message that every provider refused (§6.3 "Behavior to know").
 */
final class ModerationAnalysis
{
    /** The reason when the provider gave no verdict, as in the original. */
    public const PROVIDER_ERROR = 'Error moderating with the provider.';

    /** What introduces a post's own rules after the site's prompt (decision D23, specs/services.md §6.6). */
    public const POST_RULES = "\nAdditional rules for this article: ";

    /** The settings screen's default prompt for OpenAI (specs/services.md §6.6, verbatim). */
    public const OPENAI_PROMPT = 'Analyze the following comment: "{text}." Determine if it meets our community'
        . ' guidelines. Respond with "Comment Rejected" if the comment contains offensive language, discrimination,'
        . ' spam, or inappropriate content. Otherwise, respond with "Comment Approved."';

    /** The settings screen's default prompt for DeepSeek, also used for Grok and Gemini (§6.6, verbatim). */
    public const DEFAULT_PROMPT = 'Analyze the following comment: "{text}". Determine if it meets our community'
        . ' guidelines. Respond with "Comment Rejected" if the comment contains offensive language, discrimination,'
        . ' spam or inappropriate content. Otherwise, respond with "Comment Approved".';

    /**
     * Provider names a configuration may hold, and the provider each selects. `DeepSeek` is the value the settings
     * screen saves and `Deep` the one the original service knew (Defect D4); both select DeepSeek.
     */
    private const NAMES = [
        'OpenAI' => 'openai',
        'Grok' => 'grok',
        'Gemini' => 'gemini',
        'Deep' => 'deepseek',
        'DeepSeek' => 'deepseek',
    ];

    /**
     * @param array<string, LlmProvider> $providers The available providers, by lowercase name (`openai`, `grok`,
     *                                              `gemini`, `deepseek`). A known provider without an
     *                                              implementation answers as a failing one.
     * @param TokenUsage|null            $usage     Where the tokens of each answered request are counted; null
     *                                              counts nothing.
     */
    public function __construct(private array $providers = [], private ?TokenUsage $usage = null)
    {
    }

    /**
     * Moderates a text with a `moderation` configuration whose API key is plaintext.
     *
     * @param string       $text       The text.
     * @param array<mixed> $config     The `moderation` module.
     * @param string       $postPrompt The post's `moderation.moderation_prompt`; `""` when it has none.
     */
    public function moderate(string $text, array $config, string $postPrompt = ''): ModerationResult
    {
        if (!array_key_exists('enabled', $config) || !array_key_exists('provider', $config)) {
            return new ModerationResult(null, 'Error validating client moderation configuration.');
        }
        if (!JsValue::truthy($config['enabled'])) {
            return new ModerationResult(null, 'Moderation disabled.');
        }
        $name = is_string($config['provider']) ? $config['provider'] : '';
        if (!isset(self::NAMES[$name])) {
            return new ModerationResult(null, 'Provider not supported: ' . JsString::of($config['provider']));
        }

        $provider = $this->providers[self::NAMES[$name]] ?? null;
        if (null === $provider) {
            return self::failed($name . ': no implementation of the provider.');
        }
        try {
            $reply = $provider->complete(
                is_string($config['apiKey'] ?? null) ? $config['apiKey'] : '',
                self::options($config),
                self::prompt($text, $config, $postPrompt)
            );
        } catch (ModerationFailure $failure) {
            return self::failed($failure->getMessage());
        }
        // Spent tokens count whatever the answer says (§24: only requests that report tokens).
        $this->usage?->record(
            $provider->name(),
            $reply->model,
            TokenUsage::TASK_MODERATION,
            $reply->promptTokens,
            $reply->completionTokens,
            $reply->totalTokens
        );
        if (null === $reply->text) {
            return self::failed($provider->name() . ': ' . $reply->problem . '.');
        }
        $verdict = VerdictFormat::parse($reply->text);
        if (null === $verdict) {
            return self::failed($provider->name() . ': the answer is not a verdict.');
        }

        return new ModerationResult(!$verdict->approved, $verdict->reason);
    }

    /**
     * The prompt sent: the site's (its default when empty) with every `{text}` replaced, unescaped, as the original
     * did, then the post's own rules (decision D23), which are not searched for `{text}`.
     *
     * @param array<mixed> $config
     */
    private static function prompt(string $text, array $config, string $postPrompt): string
    {
        $prompt = is_string($config['prompt'] ?? null) ? $config['prompt'] : '';
        if ('' === trim($prompt)) {
            $prompt = 'OpenAI' === $config['provider'] ? self::OPENAI_PROMPT : self::DEFAULT_PROMPT;
        }
        $prompt = str_replace('{text}', $text, $prompt);

        return '' === trim($postPrompt) ? $prompt : $prompt . self::POST_RULES . $postPrompt;
    }

    /**
     * No verdict: the provider failed or its answer is not a verdict.
     */
    private static function failed(string $failure): ModerationResult
    {
        return new ModerationResult(null, self::PROVIDER_ERROR, $failure);
    }

    /**
     * Model parameters: `configJson` as an object or JSON text, else the legacy `config` object.
     *
     * @param array<mixed> $config
     * @return array<mixed>
     */
    private static function options(array $config): array
    {
        $options = $config['configJson'] ?? null;
        if (is_string($options) && '' !== $options) {
            $options = json_decode($options, true);
        }
        if (is_array($options) && [] !== $options) {
            return $options;
        }

        return is_array($config['config'] ?? null) ? $config['config'] : [];
    }
}
