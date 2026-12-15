<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Http\Access;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Http\Access\AccessSettings;
use Quelora\Comments\Infrastructure\Http\Access\BlockList;
use Quelora\Comments\Infrastructure\Http\Access\InvalidBlockEntry;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadLimits;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * Covers the block list service (decision D140): what add() accepts and stores, the reasons it refuses, removal in
 * any form of the value, matching of IPv4 and IPv6 clients, and the option it lives in, which it shares with the read
 * limits.
 */
final class BlockListTest extends TestCase
{
    private const NOW = 1796428800;

    private InMemoryOptionStore $options;

    private BlockList $list;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
        $this->list = new BlockList(new AccessSettings($this->options), static fn (): int => self::NOW);
    }

    public function testAnEntryIsStoredCanonicalWithItsNoteAndTime(): void
    {
        $entry = $this->list->add('203.0.113.77/24', '  Scraper <b>bot</b>' . "\n" . 'again ');

        self::assertSame(
            ['203.0.113.0/24', 'Scraper bot again', self::NOW],
            [$entry->value, $entry->note, $entry->added]
        );
        self::assertSame(
            ['blockList' => [['value' => '203.0.113.0/24', 'note' => 'Scraper bot again', 'added' => self::NOW]]],
            $this->options->values[OptionNames::ACCESS]
        );
        self::assertTrue($this->options->autoload[OptionNames::ACCESS], 'Every public request reads it.');
    }

    public function testTheNoteIsCut(): void
    {
        $entry = $this->list->add('203.0.113.7', str_repeat('é', BlockList::NOTE_LENGTH + 50));

        self::assertSame(BlockList::NOTE_LENGTH, mb_strlen($entry->note));
    }

    public function testInvalidValuesAreRefusedWithTheirReason(): void
    {
        foreach (['', 'example.com', '10.0.0.0/4', '2001:db8::/8', '203.0.113.300'] as $value) {
            try {
                $this->list->add($value, 'note');
                self::fail($value . ' was accepted.');
            } catch (InvalidBlockEntry $refused) {
                self::assertSame(InvalidBlockEntry::INVALID, $refused->reason, $value);
            }
        }
        self::assertSame([], $this->list->entries());
    }

    public function testADuplicateIsRefusedInAnyForm(): void
    {
        $this->list->add('2001:db8::/32', '');

        $this->expectExceptionObject(InvalidBlockEntry::duplicate());
        $this->list->add('2001:0db8:ffff::/32', 'the same range');
    }

    public function testAFullListRefusesMore(): void
    {
        $entries = [];
        for ($i = 0; $i < BlockList::MAX_ENTRIES; ++$i) {
            $entries[] = ['value' => '10.' . intdiv($i, 256) . '.' . ($i % 256) . '.1', 'note' => '', 'added' => 1];
        }
        $this->options->set(OptionNames::ACCESS, ['blockList' => $entries], true);

        try {
            $this->list->add('203.0.113.7');
            self::fail('A full list grew.');
        } catch (InvalidBlockEntry $refused) {
            self::assertSame(InvalidBlockEntry::FULL, $refused->reason);
        }
        self::assertCount(BlockList::MAX_ENTRIES, $this->list->entries());
    }

    public function testMatching(): void
    {
        $this->list->add('198.51.100.0/24', 'v4 range');
        $this->list->add('203.0.113.7', 'v4 address');
        $this->list->add('2001:db8:abcd::/48', 'v6 range');

        self::assertTrue($this->list->blocks('198.51.100.1'));
        self::assertTrue($this->list->blocks('198.51.100.255'));
        self::assertTrue($this->list->blocks('203.0.113.7'));
        self::assertTrue($this->list->blocks('::ffff:203.0.113.7'));
        self::assertTrue($this->list->blocks('2001:db8:abcd:ffff::9'));
        self::assertFalse($this->list->blocks('198.51.101.1'));
        self::assertFalse($this->list->blocks('203.0.113.8'));
        self::assertFalse($this->list->blocks('2001:db8:abce::1'));
        self::assertFalse($this->list->blocks(''), 'No address is never blocked.');
        // A top reader's /64 (ReadBucket) is blocked when an entry covers all of it.
        self::assertTrue($this->list->blocks('2001:db8:abcd:1::/64'));
        self::assertFalse($this->list->blocks('2001:db8:abc0::/44'), 'Wider than the entry.');
        self::assertFalse($this->list->blocks('2001:db8:abce::/64'));
        self::assertFalse($this->list->blocks('not/a-range'));
    }

    public function testRemovalTakesAnyFormAndMatchingFollowsAtOnce(): void
    {
        $this->list->add('2001:db8:abcd::/48', '');
        self::assertTrue($this->list->blocks('2001:db8:abcd::1'));

        self::assertTrue($this->list->remove('2001:DB8:ABCD:0::/48'));
        self::assertFalse($this->list->blocks('2001:db8:abcd::1'));
        self::assertFalse($this->list->remove('2001:db8:abcd::/48'), 'Nothing left to remove.');
        self::assertFalse($this->list->remove('not an address'));
        self::assertSame([], $this->list->entries());
    }

    public function testInvalidStoredEntriesAreIgnoredAndTheReadLimitsKept(): void
    {
        $this->options->set(OptionNames::ACCESS, [
            'blockList' => [['value' => 'nonsense'], 'text', ['value' => '203.0.113.7', 'note' => 5]],
            'readLimits' => ['perMinute' => 50, 'perHour' => 0],
        ], true);

        $this->list->add('198.51.100.0/24', 'new');

        self::assertSame(['203.0.113.7', '198.51.100.0/24'], array_map(
            static fn ($entry): string => $entry->value,
            $this->list->entries()
        ));
        $limits = (new AccessSettings($this->options))->readLimits();
        self::assertSame([50, 0], [$limits->perMinute, $limits->perHour]);
    }

    public function testReadLimitsDefaultAndValidation(): void
    {
        $settings = new AccessSettings($this->options);

        self::assertEquals(ReadLimits::defaults(), $settings->readLimits());
        self::assertSame([300, 6000], [ReadLimits::PER_MINUTE, ReadLimits::PER_HOUR]);
        self::assertNull(ReadLimits::fromArray(['perMinute' => 5, 'perHour' => 100]), 'Below the minimum.');
        self::assertNull(ReadLimits::fromArray(['perMinute' => '300', 'perHour' => 100]), 'Not an integer.');
        self::assertNull(ReadLimits::fromArray(['perMinute' => 300]), 'Missing.');
        self::assertNull(ReadLimits::fromArray(['perMinute' => 300, 'perHour' => ReadLimits::MAXIMUM + 1]));
        self::assertTrue((new ReadLimits(0, 0))->off());

        $settings->saveReadLimits(new ReadLimits(0, 100));
        self::assertSame(['perMinute' => 0, 'perHour' => 100], $settings->readLimits()->toArray());

        $this->options->set(OptionNames::ACCESS, ['readLimits' => ['perMinute' => -1, 'perHour' => 1]], true);
        self::assertEquals(ReadLimits::defaults(), $settings->readLimits(), 'A broken value falls back.');
    }
}
