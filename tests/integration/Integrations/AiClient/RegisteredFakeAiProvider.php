<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Integrations\AiClient;

use WordPress\AiClient\Common\Exception\InvalidArgumentException;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\AbstractProvider;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;

/**
 * The class of FakeAiProvider that the AI Client's registry holds: the provider as the AI Client's SDK wants it,
 * built on the SDK's own classes. It is loaded only on a WordPress that has the AI Client (7.0 or later); what it
 * answers and what it is asked live in FakeAiProvider, which every WordPress can load.
 */
final class RegisteredFakeAiProvider extends AbstractProvider
{
    /**
     * The models, as the directory lists them.
     *
     * @return list<ModelMetadata>
     */
    public static function models(): array
    {
        $capabilities = [
            FakeAiProvider::$textGeneration ? CapabilityEnum::textGeneration() : CapabilityEnum::imageGeneration(),
        ];
        $options = [
            new SupportedOption(OptionEnum::inputModalities(), [[ModalityEnum::text()]]),
            new SupportedOption(OptionEnum::outputModalities(), [[ModalityEnum::text()]]),
            new SupportedOption(OptionEnum::systemInstruction()),
            new SupportedOption(OptionEnum::maxTokens()),
            new SupportedOption(
                OptionEnum::outputMimeType(),
                FakeAiProvider::$jsonOutput ? ['text/plain', 'application/json'] : ['text/plain']
            ),
        ];
        if (FakeAiProvider::$jsonOutput) {
            $options[] = new SupportedOption(OptionEnum::outputSchema());
        }

        return [
            new ModelMetadata(FakeAiProvider::MODEL, 'Tests Small', $capabilities, $options),
            new ModelMetadata(FakeAiProvider::OTHER_MODEL, 'Tests Large', $capabilities, $options),
        ];
    }

    protected static function createModel(
        ModelMetadata $modelMetadata,
        ProviderMetadata $providerMetadata
    ): ModelInterface {
        return new FakeAiModel($modelMetadata, $providerMetadata);
    }

    protected static function createProviderMetadata(): ProviderMetadata
    {
        return new ProviderMetadata(FakeAiProvider::ID, FakeAiProvider::NAME, ProviderTypeEnum::cloud());
    }

    protected static function createProviderAvailability(): ProviderAvailabilityInterface
    {
        return new class implements ProviderAvailabilityInterface {
            public function isConfigured(): bool
            {
                return FakeAiProvider::$configured;
            }
        };
    }

    protected static function createModelMetadataDirectory(): ModelMetadataDirectoryInterface
    {
        return new class implements ModelMetadataDirectoryInterface {
            public function listModelMetadata(): array
            {
                return RegisteredFakeAiProvider::models();
            }

            public function hasModelMetadata(string $modelId): bool
            {
                return in_array($modelId, [FakeAiProvider::MODEL, FakeAiProvider::OTHER_MODEL], true);
            }

            public function getModelMetadata(string $modelId): ModelMetadata
            {
                foreach (RegisteredFakeAiProvider::models() as $model) {
                    if ($model->getId() === $modelId) {
                        return $model;
                    }
                }

                throw new InvalidArgumentException('No such model: ' . $modelId);
            }
        };
    }
}
