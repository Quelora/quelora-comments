<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Http;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Http\KeysetPage;

/**
 * Covers keyset pages: one row more than the page decides `hasMore` (specs/public-api.md §2.10, §4.1).
 */
final class KeysetPageTest extends TestCase
{
    public function testTheExtraRowOnlySignalsANextPage(): void
    {
        self::assertSame(16, KeysetPage::fetchSize());
        $rows = range(1, 16);

        $page = KeysetPage::fromRows($rows);

        self::assertSame(range(1, 15), $page->items);
        self::assertTrue($page->hasMore);
        self::assertSame(15, $page->last());
    }

    public function testAShortPageIsTheLastOne(): void
    {
        $page = KeysetPage::fromRows(['a', 'b'], 2);

        self::assertSame(['a', 'b'], $page->items);
        self::assertFalse($page->hasMore);
        self::assertSame('b', $page->last());
    }

    public function testAnEmptyPageHasNoCursor(): void
    {
        $page = KeysetPage::fromRows(self::none());

        self::assertSame([], $page->items);
        self::assertFalse($page->hasMore);
        self::assertNull($page->last());
    }

    /**
     * An empty result whose item type is not known in advance, as a query returns it.
     *
     * @return list<string>
     */
    private static function none(): array
    {
        return [];
    }

    public function testIncludeLastPagesNeverOfferMore(): void
    {
        $page = KeysetPage::withoutMore(range(1, 15));

        self::assertFalse($page->hasMore);
        self::assertSame(15, $page->last());
    }
}
