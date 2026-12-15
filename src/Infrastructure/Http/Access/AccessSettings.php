<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Access;

use Quelora\Comments\Infrastructure\Http\RateLimit\ReadLimits;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * The option of the public API's access controls (decision D140), `quelora_comments_access`: the block list and the
 * read limits, set on Settings → Access protection. Autoloaded once saved, since every public request reads it; a
 * site that never saved it reads it with the other primed options (OptionPrimer).
 *
 * `{"blockList": [{"value": "203.0.113.0/24", "note": "…", "added": 1765400000}], "readLimits": {"perMinute": 300,
 * "perHour": 6000}}`; a missing part means no entries and the default limits.
 */
final class AccessSettings
{
    /**
     * @param OptionStore $options The site's options.
     */
    public function __construct(private OptionStore $options)
    {
    }

    /**
     * The block list as stored; entries that are no longer valid are left out.
     *
     * @return list<BlockEntry>
     */
    public function blockEntries(): array
    {
        $stored = $this->stored()['blockList'] ?? [];
        $entries = [];
        foreach (is_array($stored) ? $stored : [] as $item) {
            $entry = BlockEntry::fromArray($item);
            if (null !== $entry) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * Replaces the block list.
     *
     * @param list<BlockEntry> $entries
     */
    public function saveBlockEntries(array $entries): void
    {
        $this->save('blockList', array_map(static fn (BlockEntry $entry): array => $entry->toArray(), $entries));
    }

    /**
     * The read limits; the defaults when none were saved or the stored ones are not valid.
     */
    public function readLimits(): ReadLimits
    {
        $stored = $this->stored()['readLimits'] ?? null;

        return is_array($stored) ? ReadLimits::fromArray($stored) ?? ReadLimits::defaults() : ReadLimits::defaults();
    }

    /**
     * Replaces the read limits.
     */
    public function saveReadLimits(ReadLimits $limits): void
    {
        $this->save('readLimits', $limits->toArray());
    }

    /**
     * @return array<mixed>
     */
    private function stored(): array
    {
        $stored = $this->options->get(OptionNames::ACCESS, []);

        return is_array($stored) ? $stored : [];
    }

    private function save(string $part, mixed $value): void
    {
        $stored = $this->stored();
        $stored[$part] = $value;
        $this->options->set(OptionNames::ACCESS, $stored, true);
    }
}
