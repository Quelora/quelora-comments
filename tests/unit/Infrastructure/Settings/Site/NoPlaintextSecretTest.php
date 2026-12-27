<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Settings\Site;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettings;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Decision D46: no public method of the settings read model returns a secret in plain text, whatever a caller does
 * with the result (encode it, print it, dump it). Only Secret::reveal(), called on purpose, gives the plaintext.
 */
final class NoPlaintextSecretTest extends TestCase
{
    /**
     * Every secret path, each with a distinct plaintext.
     */
    private const SECRETS = [
        'moderation' => ['apiKey' => 'plain-moderation-0001'],
        'translation' => ['apiKey' => 'plain-translation-0002'],
        'language' => ['apiKey' => 'plain-language-0003'],
        'toxicity' => [
            'apiKey' => 'plain-toxicity-0004',
            'providerDetails' => [
                'Perspective' => ['apiKey' => 'plain-perspective-0005'],
                'Detoxifi' => ['apiKey' => 'plain-detoxifi-0006'],
            ],
        ],
        'captcha' => ['secretKey' => 'plain-captcha-0007'],
        'giphy' => ['apiKey' => 'plain-giphy-0008'],
    ];

    public function testNoPublicMethodLeaksAPlaintextSecret(): void
    {
        $settings = $this->settings();
        $checked = 0;

        foreach ($this->outputsOf($settings) as $label => $output) {
            foreach ($this->plaintexts() as $plaintext) {
                self::assertStringNotContainsString($plaintext, $output, $label);
            }
            ++$checked;
        }

        self::assertGreaterThan(20, $checked, 'The walk reached the sections too.');
    }

    public function testRevealGivesEverySecretBackOnPurpose(): void
    {
        $settings = $this->settings();

        self::assertFalse($settings->secret('moderation', 'apiKey')->hasValue(), 'The AI key is never stored.');
        self::assertSame('plain-translation-0002', $settings->secret('translation', 'apiKey')->reveal());
        self::assertSame('plain-language-0003', $settings->secret('language', 'apiKey')->reveal());
        self::assertSame('plain-toxicity-0004', $settings->toxicity()->legacyApiKey()->reveal());
        self::assertSame('plain-detoxifi-0006', $settings->toxicity()->providerApiKey('Detoxifi')->reveal());
        self::assertSame('plain-captcha-0007', $settings->captcha()->secretKey()->reveal());
        self::assertSame('plain-giphy-0008', $settings->giphy()->apiKey()->reveal());
    }

    private function settings(): SiteSettings
    {
        $store = new SiteSettingsStore(new InMemoryOptionStore(), new SecretCipher(FixedKeySource::vectorKey()));
        $store->save(self::SECRETS);

        return $store->load();
    }

    /**
     * Calls every public method of the object (and of the objects they return) with plausible arguments, and
     * renders each result the ways a careless caller might: JSON, print_r(), var_export().
     *
     * @return iterable<string, string>
     */
    private function outputsOf(object $object, string $prefix = ''): iterable
    {
        $class = new ReflectionClass($object);
        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || $method->isConstructor() || str_starts_with($method->getName(), '__')) {
                continue;
            }
            foreach ($this->argumentSets($method) as $arguments) {
                $label = sprintf(
                    '%s%s::%s(%s)',
                    $prefix,
                    $class->getShortName(),
                    $method->getName(),
                    implode(', ', array_map('strval', $arguments))
                );
                $result = $method->invokeArgs($object, $arguments);

                yield $label => (string) json_encode($result) . print_r($result, true) . var_export($result, true);

                if (is_object($result) && !$result instanceof Secret) {
                    yield from $this->outputsOf($result, $label . ' -> ');
                }
            }
        }
    }

    /**
     * @return list<list<string|bool>>
     */
    private function argumentSets(ReflectionMethod $method): array
    {
        if (0 === $method->getNumberOfParameters()) {
            return [[]];
        }
        $parameter = $method->getParameters()[0];
        $type = $parameter->getType();
        self::assertInstanceOf(ReflectionNamedType::class, $type);
        if ('bool' === $type->getName()) {
            // ModerationSettings::active() and threadModerationOn(): whether WordPress has the AI Client.
            return [[true], [false]];
        }
        self::assertSame('string', $type->getName(), $method->getName() . ' takes an unexpected argument.');

        if ($parameter->isVariadic()) {
            // secret(...$path) is the explicit server-side accessor: it returns a Secret, rendered masked.
            return [['moderation', 'apiKey'], ['toxicity', 'providerDetails', 'Perspective', 'apiKey']];
        }
        if ('module' === $method->getName()) {
            return array_map(static fn (string $module): array => [$module], array_keys(self::SECRETS));
        }

        return [['Perspective'], ['Detoxifi']];
    }

    /**
     * @return list<string>
     */
    private function plaintexts(): array
    {
        $plaintexts = [];
        $secrets = self::SECRETS;
        array_walk_recursive($secrets, static function (string $value) use (&$plaintexts): void {
            $plaintexts[] = $value;
        });

        return $plaintexts;
    }
}
