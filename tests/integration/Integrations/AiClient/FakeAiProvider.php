<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Integrations\AiClient;

use Closure;
use Throwable;
use WordPress\AiClient\AiClient;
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
 * An AI provider for WordPress's AI Client that lives in the tests: it is registered in the AI Client's registry as
 * a provider plugin registers its own, answers what a test tells it to and records what the AI Client asked of its
 * model. Nothing leaves the process and no real service is ever named.
 *
 * The registry has no way to forget a provider and lasts as long as the PHP process, so the provider stays
 * registered for the tests that run later: reset() leaves it not configured, which the AI Client treats as absent.
 */
final class FakeAiProvider extends AbstractProvider
{
    /** The provider's id in the registry. */
    public const ID = 'quelora-tests-ai';

    /** The provider's name, as the token usage records it. */
    public const NAME = 'Tests AI';

    /** The first model: the one the AI Client chooses when the request prefers none it has. */
    public const MODEL = 'tests-small';

    /** A second model, to prefer. */
    public const OTHER_MODEL = 'tests-large';

    /** The answer of a model that approves. */
    public const APPROVED = '{"verdict":"Comment Approved","reason":""}';

    /** Whether the site owner set the provider up (Settings → Connectors). */
    public static bool $configured = false;

    /** Whether its models generate text. */
    public static bool $textGeneration = true;

    /** Whether its models answer JSON with a schema. */
    public static bool $jsonOutput = true;

    /**
     * What a model answers: a text, null for an answer without text, what it throws, or a function of the prompt
     * that returns the text.
     *
     * @var string|Throwable|(Closure(string): string)|null
     */
    public static string|Throwable|Closure|null $answer = self::APPROVED;

    /** @var array{int, int, int} Prompt, completion and total tokens of an answer. */
    public static array $usage = [12, 3, 15];

    /**
     * What the AI Client asked of a model, oldest first.
     *
     * @var list<array{model: string, prompt: string, instruction: ?string, maxTokens: ?int, mimeType: ?string,
     *                 schema: ?array<string, mixed>, timeout: ?float}>
     */
    public static array $requests = [];

    /**
     * Registers the provider (once per process) and leaves it not configured.
     */
    public static function install(): void
    {
        self::register();
        self::reset();
    }

    /**
     * Registers the provider in the AI Client's registry, once per process.
     */
    private static function register(): void
    {
        $registry = AiClient::defaultRegistry();
        if (!$registry->hasProvider(self::class)) {
            $registry->registerProvider(self::class);
        }
    }

    /**
     * Back to a site without a provider set up.
     */
    public static function reset(): void
    {
        self::$configured = false;
        self::$textGeneration = true;
        self::$jsonOutput = true;
        self::$answer = self::APPROVED;
        self::$usage = [12, 3, 15];
        self::$requests = [];
    }

    /**
     * The site owner set the provider up, and its models answer this from now on. What was asked so far stays
     * recorded.
     *
     * @param string|Throwable|(Closure(string): string)|null $answer A text, null for an answer without text, what
     *                                                                the model throws, or a function of the prompt.
     * @param array{int, int, int}                            $usage  Prompt, completion and total tokens.
     */
    public static function answers(
        string|Throwable|Closure|null $answer = self::APPROVED,
        array $usage = [12, 3, 15]
    ): void {
        self::register();
        self::$configured = true;
        self::$answer = $answer;
        self::$usage = $usage;
    }

    /**
     * The models, as the directory lists them.
     *
     * @return list<ModelMetadata>
     */
    public static function models(): array
    {
        $capabilities = [self::$textGeneration ? CapabilityEnum::textGeneration() : CapabilityEnum::imageGeneration()];
        $options = [
            new SupportedOption(OptionEnum::inputModalities(), [[ModalityEnum::text()]]),
            new SupportedOption(OptionEnum::outputModalities(), [[ModalityEnum::text()]]),
            new SupportedOption(OptionEnum::systemInstruction()),
            new SupportedOption(OptionEnum::maxTokens()),
            new SupportedOption(
                OptionEnum::outputMimeType(),
                self::$jsonOutput ? ['text/plain', 'application/json'] : ['text/plain']
            ),
        ];
        if (self::$jsonOutput) {
            $options[] = new SupportedOption(OptionEnum::outputSchema());
        }

        return [
            new ModelMetadata(self::MODEL, 'Tests Small', $capabilities, $options),
            new ModelMetadata(self::OTHER_MODEL, 'Tests Large', $capabilities, $options),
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
        return new ProviderMetadata(self::ID, self::NAME, ProviderTypeEnum::cloud());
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
                return FakeAiProvider::models();
            }

            public function hasModelMetadata(string $modelId): bool
            {
                return in_array($modelId, [FakeAiProvider::MODEL, FakeAiProvider::OTHER_MODEL], true);
            }

            public function getModelMetadata(string $modelId): ModelMetadata
            {
                foreach (FakeAiProvider::models() as $model) {
                    if ($model->getId() === $modelId) {
                        return $model;
                    }
                }

                throw new InvalidArgumentException('No such model: ' . $modelId);
            }
        };
    }
}
