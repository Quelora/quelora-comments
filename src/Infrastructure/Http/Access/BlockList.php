<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Access;

use Closure;

/**
 * The addresses and CIDR ranges refused on the public API (decision D140): a request from one of them answers 403
 * before any other check (RequestPipeline). The admin API and wp-admin are not affected, so an administrator cannot
 * lock themselves out of the screen that edits the list.
 *
 * This is the service other code calls to block or unblock an address, for example a "block" action on a list of the
 * top readers (ReadCounts::topReaders()):
 *
 *     $entry = $blockList->add('203.0.113.7', 'Scraping, 12,000 reads in an hour');
 *     $blockList->remove('203.0.113.7');
 *
 * add() validates and normalises the value (IpRange) and throws InvalidBlockEntry with a reason the admin API returns
 * as its error code. Entries live in the `quelora_comments_access` option (AccessSettings).
 */
final class BlockList
{
    /** The most entries the list holds: the option is autoloaded and read on every public request. */
    public const MAX_ENTRIES = 1000;

    /** The longest note, in characters. */
    public const NOTE_LENGTH = 200;

    /** @var Closure(): int */
    private Closure $now;

    /**
     * The parsed ranges of the stored entries, read once per instance (one request).
     *
     * @var list<IpRange>|null
     */
    private ?array $ranges = null;

    /**
     * @param AccessSettings $settings Where the entries are stored.
     * @param Closure(): int $now      The current time, epoch seconds.
     */
    public function __construct(private AccessSettings $settings, Closure $now)
    {
        $this->now = $now;
    }

    /**
     * The entries, oldest first.
     *
     * @return list<BlockEntry>
     */
    public function entries(): array
    {
        return $this->settings->blockEntries();
    }

    /**
     * Adds an address or CIDR range (IPv4 or IPv6) with a note; returns the stored entry, whose value is the
     * canonical form (`203.0.113.7/24` is stored as `203.0.113.0/24`).
     *
     * @param string $ipOrCidr An address or a range in CIDR notation.
     * @param string $note     Why; tags and control characters are removed, at most NOTE_LENGTH characters kept.
     * @throws InvalidBlockEntry When the value is not valid, is listed already, or the list is full.
     */
    public function add(string $ipOrCidr, string $note = ''): BlockEntry
    {
        $range = IpRange::parse($ipOrCidr);
        if (null === $range) {
            throw InvalidBlockEntry::invalid();
        }
        $entries = $this->entries();
        foreach ($entries as $entry) {
            if ($entry->value === $range->canonical()) {
                throw InvalidBlockEntry::duplicate();
            }
        }
        if (count($entries) >= self::MAX_ENTRIES) {
            throw InvalidBlockEntry::full();
        }
        $entry = new BlockEntry($range->canonical(), self::cleanNote($note), ($this->now)());
        $entries[] = $entry;
        $this->settings->saveBlockEntries($entries);
        $this->ranges = null;

        return $entry;
    }

    /**
     * Removes the entry of an address or range, given in any form IpRange accepts; returns whether one was listed.
     */
    public function remove(string $ipOrCidr): bool
    {
        $range = IpRange::parse($ipOrCidr);
        if (null === $range) {
            return false;
        }
        $entries = $this->entries();
        $kept = array_values(array_filter(
            $entries,
            static fn (BlockEntry $entry): bool => $entry->value !== $range->canonical()
        ));
        if (count($kept) === count($entries)) {
            return false;
        }
        $this->settings->saveBlockEntries($kept);
        $this->ranges = null;

        return true;
    }

    /**
     * Whether a client address is blocked, or, for a CIDR range (a top reader's IPv6 /64, ReadBucket), whether an
     * entry blocks the whole range. An empty or invalid value never is.
     */
    public function blocks(string $address): bool
    {
        $this->ranges ??= array_values(array_filter(array_map(
            static fn (BlockEntry $entry): ?IpRange => IpRange::parse($entry->value),
            $this->entries()
        )));
        if ([] === $this->ranges) {
            return false;
        }
        if (str_contains($address, '/')) {
            $range = IpRange::parse($address);
            foreach (null === $range ? [] : $this->ranges as $entry) {
                if ($entry->covers($range)) {
                    return true;
                }
            }

            return false;
        }
        $packed = IpRange::packedAddress($address);
        if (null === $packed) {
            return false;
        }
        foreach ($this->ranges as $range) {
            if ($range->containsPacked($packed)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The note as stored: plain text on one line, at most NOTE_LENGTH characters.
     */
    private static function cleanNote(string $note): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', wp_strip_all_tags($note));

        return trim(mb_substr(trim($text), 0, self::NOTE_LENGTH));
    }
}
