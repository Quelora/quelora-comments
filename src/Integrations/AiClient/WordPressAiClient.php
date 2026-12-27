<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\AiClient;

use Quelora\Comments\Domain\Moderation\Llm\AiClient;
use Quelora\Comments\Domain\Moderation\Llm\AiClientProvider;
use Quelora\Comments\Domain\Moderation\Llm\AiRequest;
use Quelora\Comments\Domain\Moderation\Llm\AiUnavailable;
use Quelora\Comments\Domain\Moderation\Llm\LlmReply;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Throwable;
use WordPress\AiClient\AiClient as WordPressSdk;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WP_AI_Client_Prompt_Builder;
use WP_Error;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are logged, never output.

/**
 * WordPress's AI Client (`wp_ai_client_prompt()`, WordPress 7.0 and later): the plugin's only way to a language
 * model (WordPress.org review of 2026-12-27). The provider, its credentials and its models are the site owner's, set
 * up in Settings → Connectors; nothing here names a provider or holds a key.
 *
 * A request is the prompt with a system instruction, a token limit, a JSON answer with a schema and a timeout, plus
 * the preferred models when the settings name one. The timeout replaces the AI Client's own default of 30 seconds
 * for the request; a model that is not called over HTTP has none to honour.
 *
 * Failures are told by the AI Client's error code and HTTP status only: its messages come from the provider and may
 * quote the prompt.
 */
final class WordPressAiClient implements AiClient
{
    /** What an error of the AI Client means, by its code. */
    private const FAILURES = [
        'prompt_network_error' => 'the provider did not answer (network error or timeout)',
        'prompt_client_error' => 'the provider refused the request',
        'prompt_upstream_server_error' => 'the provider failed',
        'prompt_token_limit_reached' => 'the token limit was reached',
        'prompt_invalid_argument' => 'the request is not valid for the model',
    ];

    /**
     * Whether this WordPress has the AI Client and AI is not turned off. No provider is asked: it is cheap enough
     * for a public page view, and does not say whether a provider is set up (state() does).
     */
    public static function present(): bool
    {
        return function_exists('wp_ai_client_prompt') && function_exists('wp_supports_ai') && wp_supports_ai();
    }

    /**
     * The address of Settings → Connectors, where the site owner sets up an AI provider; `""` on a WordPress
     * without the screen (older than 7.0).
     */
    public static function connectorsUrl(): string
    {
        return function_exists('wp_ai_client_prompt') ? admin_url('options-connectors.php') : '';
    }

    /**
     * {@inheritDoc}
     */
    public function state(AiRequest $request): string
    {
        $missing = self::missing();
        if (null !== $missing) {
            return $missing;
        }
        try {
            return true === self::builder($request)->is_supported_for_text_generation()
                ? self::READY
                : self::unsupported($request);
        } catch (Throwable) {
            return self::NO_PROVIDER;
        }
    }

    /**
     * {@inheritDoc}
     */
    public function generate(AiRequest $request): LlmReply
    {
        $missing = self::missing();
        if (null !== $missing) {
            throw new AiUnavailable($missing);
        }
        try {
            $builder = self::builder($request);
            if (true !== $builder->is_supported_for_text_generation()) {
                throw new AiUnavailable(self::unsupported($request));
            }
            $result = $builder->generate_text_result();
            if (!$result instanceof WP_Error) {
                return self::reply($result);
            }
        } catch (AiUnavailable $unavailable) {
            throw $unavailable;
        } catch (Throwable $error) {
            // A provider's own error, which the AI Client did not turn into a WP_Error. Its class, never its message.
            throw new ModerationFailure(AiClientProvider::NAME . ': the request failed (' . $error::class . ').');
        }
        if ('prompt_prevented' === $result->get_error_code()) {
            // The site's filter answered otherwise than when it was asked whether the request is supported.
            throw new AiUnavailable(self::PREVENTED);
        }

        throw new ModerationFailure(self::failure($result));
    }

    /**
     * Why there is no AI Client to ask, or null when there is one.
     */
    private static function missing(): ?string
    {
        if (!function_exists('wp_ai_client_prompt') || !function_exists('wp_supports_ai')) {
            return self::NEEDS_WORDPRESS;
        }

        return wp_supports_ai() ? null : self::DISABLED;
    }

    /**
     * The AI Client's prompt for a request.
     */
    private static function builder(AiRequest $request): WP_AI_Client_Prompt_Builder
    {
        $builder = wp_ai_client_prompt($request->prompt)
            ->using_system_instruction($request->instruction)
            ->using_max_tokens($request->maxTokens)
            ->as_json_response($request->schema)
            ->using_request_options(RequestOptions::fromArray([RequestOptions::KEY_TIMEOUT => $request->timeout]));

        return [] === $request->models ? $builder : $builder->using_model_preference(...$request->models);
    }

    /**
     * Why WordPress said the request cannot be answered: the same request asked without the site's
     * `wp_ai_client_prevent_prompt` filter tells a prevented prompt from a site without a model for it.
     */
    private static function unsupported(AiRequest $request): string
    {
        try {
            $supported = WordPressSdk::prompt($request->prompt)
                ->usingSystemInstruction($request->instruction)
                ->usingMaxTokens($request->maxTokens)
                ->asJsonResponse($request->schema)
                ->isSupportedForTextGeneration();
        } catch (Throwable) {
            $supported = false;
        }

        return $supported ? self::PREVENTED : self::NO_PROVIDER;
    }

    /**
     * What an error of the AI Client says, without its message.
     */
    private static function failure(WP_Error $error): string
    {
        $code = (string) $error->get_error_code();
        $data = $error->get_error_data();
        $status = is_array($data) && is_numeric($data['status'] ?? null) ? (int) $data['status'] : 0;
        $failure = self::FAILURES[$code] ?? 'the request failed (' . self::label($code) . ')';
        $http = in_array($code, ['prompt_client_error', 'prompt_upstream_server_error'], true) && $status > 0;

        return AiClientProvider::NAME . ': ' . $failure . ($http ? ' (HTTP ' . $status . ')' : '') . '.';
    }

    /**
     * The reply of a result: its text, who answered and the tokens it used.
     */
    private static function reply(GenerativeAiResult $result): LlmReply
    {
        $usage = $result->getTokenUsage();
        try {
            $text = $result->toText();
        } catch (Throwable) {
            $text = null;
        }

        return new LlmReply(
            $text,
            self::label($result->getModelMetadata()->getId()),
            $usage->getPromptTokens(),
            $usage->getCompletionTokens(),
            $usage->getTotalTokens(),
            null === $text ? 'the answer has no text' : '',
            self::label($result->getProviderMetadata()->getName())
        );
    }

    /**
     * A name as the token usage and a log line may hold it: one line, at most 100 characters.
     */
    private static function label(string $name): string
    {
        $name = trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $name));

        return function_exists('mb_substr') ? mb_substr($name, 0, 100) : substr($name, 0, 100);
    }
}
