<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Comments;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Comments\HotScore;

/**
 * Covers the stored hot score of a new comment (specs/services.md §11.1, with the baseline of decision D90).
 */
final class HotScoreTest extends TestCase
{
    public function testWithoutTrustOnlyTheBaselineCounts(): void
    {
        // D90: (1 + log10(0 + 1)) / 2^1.8. The original's formula gave 0.
        self::assertEqualsWithDelta(1 / pow(2, 1.8), HotScore::initial(0.0), 1e-12);
        self::assertEqualsWithDelta(0.287175, HotScore::initial(0.0), 5e-7);
    }

    public function testNegativeTrustCountsAsZero(): void
    {
        self::assertSame(HotScore::initial(0.0), HotScore::initial(-3.0));
    }

    public function testTrustIsAddedToTheBaselineAndDampedByTheAgeOfANewComment(): void
    {
        // (1 + log10(9 + 1)) / 2^1.8: a trust of 9 contributes 1, divided by the gravity of a zero-hour-old comment.
        self::assertEqualsWithDelta(2 / pow(2, 1.8), HotScore::initial(9.0), 1e-12);
    }
}
