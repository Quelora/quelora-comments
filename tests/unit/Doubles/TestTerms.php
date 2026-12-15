<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Cloud\Legal\CloudTerms;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * Quelora Cloud's terms (decision D149) for the tests of what they gate: the terms over the test's options, and their
 * acceptance by the tests' administrator, which a test's setUp() gives once so the builders it calls later do not
 * accept them again.
 */
final class TestTerms
{
    /** When the tests' administrator accepted, Unix time. */
    public const AT = 1700000000;

    /** The tests' administrator. */
    public const USER = 1;

    /**
     * The terms over these options, as they are.
     */
    public static function of(OptionStore $options): CloudTerms
    {
        return new CloudTerms($options, static fn (): int => self::AT);
    }

    /**
     * Accepts the terms over these options.
     */
    public static function accept(OptionStore $options): void
    {
        self::of($options)->accept(self::USER);
    }
}
