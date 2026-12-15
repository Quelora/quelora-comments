<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Proves the unit suite runs without WordPress and with the minimum PHP version.
 */
final class ToolingSmokeTest extends TestCase
{
    /**
     * Unit tests must never depend on WordPress being loaded.
     */
    public function testWordPressIsNotLoaded(): void
    {
        self::assertFalse(defined('ABSPATH'));
        self::assertFalse(function_exists('add_action'));
    }

    /**
     * The suite runs on the minimum supported PHP version or newer.
     */
    public function testRunsOnSupportedPhp(): void
    {
        self::assertTrue(version_compare(PHP_VERSION, '8.0.0', '>='));
    }
}
