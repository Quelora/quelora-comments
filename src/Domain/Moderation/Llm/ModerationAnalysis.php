<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Domain\Moderation\TokenUsage;
use Quelora\Comments\Infrastructure\Settings\JsValue;

/**
 * `moderateService.moderate` (specs/services.md §6.3): sends the configured prompt, with the text in place of
 * `{text}` and the post's own rules appended (decision D23), to the language model, records the tokens it used (§24)
 * and reads the structured verdict of its reply (decision D24, VerdictFormat). The comment pipeline runs it on the
 * saved configuration (SiteContentModerator), the settings screen's test (admin route S4) on the configuration being
 * edited.
 *
 * The model is asked through WordPress's AI Client only (WordPress.org review of 2026-12-27): the `provider` a
 * configuration names, kept for Quelora Cloud's client document, chooses nothing here. When the AI Client cannot
 * answer, nothing is sent and the result says why (`unavailable`).
 *
 * Differences from the original: a reply that is not a verdict gives no verdict instead of approving (or rejecting
 * because it mentions `Comment Rejected`); an empty prompt is the settings screen's default prompt instead of an
 * empty message that every provider refused (§6.3 "Behavior to know").
 */
final class ModerationAnalysis
{
    /** The reason when the provider gave no verdict, as in the original. */
    public const PROVIDER_ERROR = 'Error moderating with the provider.';

    /** What introduces a post's own rules after the site's prompt (decision D23, specs/services.md §6.6). */
    public const POST_RULES = "\nAdditional rules for this article: ";

    /** The settings screen's default prompt (specs/services.md §6.6). */
    public const DEFAULT_PROMPT = 'Analyze the following comment: "{text}". Determine if it meets our community'
        . ' guidelines. Respond with "Comment Rejected" if the comment contains offensive language, discrimination,'
        . ' spam or inappropriate content. Otherwise, respond with "Comment Approved".';

    /** The reason of a result without a verdict because the AI Client cannot answer, by state. */
    private const UNAVAILABLE = [
        AiClient::NEEDS_WORDPRESS => 'AI moderation needs WordPress 7.0 or later.',
        AiClient::DISABLED => 'AI is turned off on this site.',
        AiClient::NO_PROVIDER => 'No AI provider with text generation is set up in Settings > Connectors.',
        AiClient::PREVENTED => 'The site prevented the request to the AI Client.',
    ];

    /**
     * @param LlmProvider     $provider The language model: WordPress's AI Client.
     * @param TokenUsage|null $usage    Where the tokens of each answered request are counted; null counts nothing.
     */
    public function __construct(private LlmProvider $provider, private ?TokenUsage $usage = null)
    {
    }

    /**
     * Moderates a text with a `moderation` configuration.
     *
     * @param string       $text       The text.
     * @param array<mixed> $config     The `moderation` module.
     * @param string       $postPrompt The post's `moderation.moderation_prompt`; `""` when it has none.
     */
    public function moderate(string $text, array $config, string $postPrompt = ''): ModerationResult
    {
        if (!array_key_exists('enabled', $config)) {
            return new ModerationResult(null, 'Error validating client moderation configuration.');
        }
        if (!JsValue::truthy($config['enabled'])) {
            return new ModerationResult(null, 'Moderation disabled.');
        }

        try {
            $reply = $this->provider->complete(self::options($config), self::prompt($text, $config, $postPrompt));
        } catch (AiUnavailable $unavailable) {
            return self::unavailable($unavailable->state());
        } catch (ModerationFailure $failure) {
            return self::failed($failure->getMessage());
        }
        $name = '' === $reply->provider ? $this->provider->name() : $reply->provider;
        // Spent tokens count whatever the answer says (§24: only requests that report tokens).
        $this->usage?->record(
            $name,
            $reply->model,
            TokenUsage::TASK_MODERATION,
            $reply->promptTokens,
            $reply->completionTokens,
            $reply->totalTokens
        );
        if (null === $reply->text) {
            return self::failed($name . ': ' . $reply->problem . '.');
        }
        $verdict = VerdictFormat::parse($reply->text);
        if (null === $verdict) {
            return self::failed($name . ': the answer is not a verdict.');
        }

        return new ModerationResult(!$verdict->approved, $verdict->reason);
    }

    /**
     * Whether a request with a `moderation` configuration can be answered: AiClient::READY, or why not. Nothing is
     * sent to a model, but the providers may be asked for their models: for the administration screens.
     *
     * @param array<mixed> $config The `moderation` module.
     */
    public function state(array $config): string
    {
        try {
            return $this->provider->state(self::options($config), self::prompt('', $config, ''));
        } catch (ModerationFailure) {
            // An unusable model name is a failure of the request, which the settings test reports; the AI Client
            // itself is asked without it.
            return $this->provider->state(
                array_diff_key(self::options($config), ['model' => true]),
                self::prompt('', $config, '')
            );
        }
    }

    /**
     * The reason of a result whose `unavailable` is $state.
     */
    public static function unavailableReason(string $state): string
    {
        return self::UNAVAILABLE[$state] ?? 'The AI Client cannot answer.';
    }

    /**
     * The prompt sent: the site's (the default when empty) with every `{text}` replaced, unescaped, as the original
     * did, then the post's own rules (decision D23), which are not searched for `{text}`.
     *
     * @param array<mixed> $config
     */
    private static function prompt(string $text, array $config, string $postPrompt): string
    {
        $prompt = is_string($config['prompt'] ?? null) ? $config['prompt'] : '';
        if ('' === trim($prompt)) {
            $prompt = self::DEFAULT_PROMPT;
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
     * No verdict: nothing could be asked.
     */
    private static function unavailable(string $state): ModerationResult
    {
        return new ModerationResult(null, self::unavailableReason($state), null, $state);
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
