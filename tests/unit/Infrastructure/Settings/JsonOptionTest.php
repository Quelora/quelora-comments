<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Settings;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Settings\JsonOption;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * Covers reading and writing a JSON option.
 */
final class JsonOptionTest extends TestCase
{
    private InMemoryOptionStore $options;
    private JsonOption $option;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
        $this->option = new JsonOption($this->options, 'quelora_test');
    }

    public function testWritesAutoloadedJsonText(): void
    {
        $this->option->write(['giphy' => ['searchUrl' => 'https://example.org/ñ']]);

        self::assertSame('{"giphy":{"searchUrl":"https://example.org/ñ"}}', $this->options->values['quelora_test']);
        self::assertTrue($this->options->autoload['quelora_test']);
        self::assertSame(['giphy' => ['searchUrl' => 'https://example.org/ñ']], $this->option->read());
    }

    public function testWritesAnEmptyTreeAsAnObject(): void
    {
        $this->option->write([]);

        self::assertSame('{}', $this->options->values['quelora_test']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusable(): iterable
    {
        yield 'missing' => [null];
        yield 'not JSON' => ['{oops'];
        yield 'a JSON list' => ['["a"]'];
        yield 'a JSON string' => ['"a"'];
        yield 'a number' => [5];
    }

    /**
     * @dataProvider unusable
     */
    public function testReadsAnUnusableValueAsEmpty(mixed $stored): void
    {
        if (null !== $stored) {
            $this->options->set('quelora_test', $stored, true);
        }

        self::assertSame([], $this->option->read());
    }

    public function testAcceptsAnUnencodedArray(): void
    {
        $this->options->set('quelora_test', ['a' => 1], true);

        self::assertSame(['a' => 1], $this->option->read());
    }
}
