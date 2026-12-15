<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Posts;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * Covers which post types take comments (decision D40).
 */
final class EnabledPostTypesTest extends TestCase
{
    private InMemoryOptionStore $options;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
    }

    public function testPostsAndPagesByDefault(): void
    {
        self::assertSame(['post', 'page'], $this->types()->all());
        self::assertTrue($this->types()->isEnabled('page'));
        self::assertFalse($this->types()->isEnabled('product'));
    }

    public function testTheAdministratorsListReplacesTheDefault(): void
    {
        $this->options->set(OptionNames::POST_TYPES, ['post', 'product', 'post'], false);

        self::assertSame(['post', 'product'], $this->types()->all());
        self::assertFalse($this->types()->isEnabled('page'), 'Pages can be turned off.');
    }

    public function testTypesThatAreNotPublicOrNotRegisteredAreIgnored(): void
    {
        $this->options->set(OptionNames::POST_TYPES, ['post', 'secret', 'gone', 7], false);

        self::assertSame(['post'], $this->types()->all());
        self::assertFalse($this->types()->isEnabled('secret'));
    }

    public function testAnEmptyListDisablesEveryType(): void
    {
        $this->options->set(OptionNames::POST_TYPES, [], false);

        self::assertSame([], $this->types()->all());
    }

    private function types(): EnabledPostTypes
    {
        return new EnabledPostTypes(
            $this->options,
            static fn (string $type): bool => in_array($type, ['post', 'page', 'product'], true)
        );
    }
}
