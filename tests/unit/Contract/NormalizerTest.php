<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Contract;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Tests\Contract\Harness\Normalizer;
use stdClass;

/**
 * Pins the PHP normalizer to the shared vectors that the recorder's normalize.mjs must also satisfy.
 */
final class NormalizerTest extends TestCase
{
    /**
     * @return iterable<string, array{0: array<string, string>, 1: mixed, 2: mixed}>
     */
    public static function vectors(): iterable
    {
        $file = dirname(__DIR__, 2) . '/contract/normalizer-vectors.json';
        $vectors = json_decode((string) file_get_contents($file), false, 512, JSON_THROW_ON_ERROR);
        foreach ($vectors as $vector) {
            /** @var array<string, string> $context */
            $context = (array) $vector->context;
            yield $vector->name => [$context, $vector->input, $vector->expected];
        }
    }

    /**
     * @dataProvider vectors
     * @param array<string, string> $context
     */
    public function testMatchesTheSharedVectors(array $context, mixed $input, mixed $expected): void
    {
        $actual = (new Normalizer($context))->normalize($input);

        // Compare the JSON text so that key order, {} versus [] and scalar types all count.
        self::assertSame(
            json_encode($expected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    public function testNumbersPlaceholdersPerInstance(): void
    {
        $body = new stdClass();
        $body->id = 'a1b2c3d4e5f6a7b8c9d0e1f2';

        $first = (new Normalizer())->normalize($body);
        $second = (new Normalizer())->normalize($body);

        self::assertInstanceOf(stdClass::class, $first);
        self::assertInstanceOf(stdClass::class, $second);
        self::assertSame('<oid:1>', $first->id);
        self::assertSame('<oid:1>', $second->id);
    }

    public function testLeavesTheInputUntouched(): void
    {
        $body = new stdClass();
        $body->created_at = '2026-01-02T03:04:05Z';

        (new Normalizer())->normalize($body);

        self::assertSame('2026-01-02T03:04:05Z', $body->created_at);
    }
}
