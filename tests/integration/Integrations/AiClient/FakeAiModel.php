<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Integrations\AiClient;

use Closure;
use Throwable;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
use WordPress\AiClient\Messages\Enums\MessagePartChannelEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\Contracts\ApiBasedModelInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;

/**
 * A model of FakeAiProvider: it records the request the AI Client hands it (the prompt, the model configuration and
 * the request options, as a model called over HTTP receives them) and answers what the test set.
 */
final class FakeAiModel implements ApiBasedModelInterface, TextGenerationModelInterface
{
    private ModelConfig $config;

    private ?RequestOptions $requestOptions = null;

    public function __construct(private ModelMetadata $metadata, private ProviderMetadata $providerMetadata)
    {
        $this->config = new ModelConfig();
    }

    public function metadata(): ModelMetadata
    {
        return $this->metadata;
    }

    public function providerMetadata(): ProviderMetadata
    {
        return $this->providerMetadata;
    }

    public function setConfig(ModelConfig $config): void
    {
        $this->config = $config;
    }

    public function getConfig(): ModelConfig
    {
        return $this->config;
    }

    public function setRequestOptions(RequestOptions $requestOptions): void
    {
        $this->requestOptions = $requestOptions;
    }

    public function getRequestOptions(): ?RequestOptions
    {
        return $this->requestOptions;
    }

    public function generateTextResult(array $prompt): GenerativeAiResult
    {
        $text = '';
        foreach ($prompt as $message) {
            foreach ($message->getParts() as $part) {
                $text .= (string) $part->getText();
            }
        }
        FakeAiProvider::$requests[] = [
            'model' => $this->metadata->getId(),
            'prompt' => $text,
            'instruction' => $this->config->getSystemInstruction(),
            'maxTokens' => $this->config->getMaxTokens(),
            'mimeType' => $this->config->getOutputMimeType(),
            'schema' => $this->config->getOutputSchema(),
            'timeout' => $this->requestOptions?->getTimeout(),
        ];

        $answer = FakeAiProvider::$answer;
        if ($answer instanceof Throwable) {
            throw $answer;
        }
        if ($answer instanceof Closure) {
            $answer = $answer($text);
        }
        // An answer without text holds the model's thinking only.
        $part = null === $answer
            ? new MessagePart('Thinking about it.', MessagePartChannelEnum::thought())
            : new MessagePart($answer);

        return new GenerativeAiResult(
            'tests-result',
            [new Candidate(new ModelMessage([$part]), FinishReasonEnum::stop())],
            new TokenUsage(...FakeAiProvider::$usage),
            $this->providerMetadata,
            $this->metadata
        );
    }
}
