<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Package;

use Quelora\Comments\Cloud\Export\ExportFiles;
use Quelora\Comments\Extensions\Gamification\Assets\AssetFolder;
use Quelora\Comments\Extensions\Gamification\Shop\ShopItems;

/**
 * The images of a migration package, `gamification/assets/<file>` (specs/gamification.md §10.2): every image of the
 * asset folder that a shop item's metadata, a level or a worn frame names, the references the folder's collection
 * keeps (§7.5); when a read of the references reaches its limit, every image of the folder. Stored images never change
 * under their name (a new image takes a new name), so a file hashed when listed is the file archived.
 */
final class AssetFiles implements ExportFiles
{
    public const COLLECTION = 'gamificationassets';

    /** @var list<string>|null The names, read once per export step. */
    private ?array $names = null;

    public function __construct(private AssetFolder $assets, private ShopItems $items)
    {
    }

    public function collection(): string
    {
        return self::COLLECTION;
    }

    public function directory(): string
    {
        return AssetPaths::DIRECTORY;
    }

    public function count(): int
    {
        return count($this->all());
    }

    public function names(string $after, int $limit): array
    {
        $names = array_values(array_filter($this->all(), static fn (string $name): bool => strcmp($name, $after) > 0));

        return array_slice($names, 0, max(1, $limit));
    }

    public function path(string $name): ?string
    {
        return $this->assets->location(AssetFolder::FOLDER . '/' . $name);
    }

    /**
     * The names of the images to ship, in byte order.
     *
     * @return list<string>
     */
    private function all(): array
    {
        if (null !== $this->names) {
            return $this->names;
        }
        $referenced = $this->items->referencedImages();
        $names = [];
        foreach (array_keys($this->assets->files()) as $path) {
            if (null === $referenced || isset($referenced[$path])) {
                $names[] = substr($path, strlen(AssetFolder::FOLDER) + 1);
            }
        }
        sort($names, SORT_STRING);

        return $this->names = $names;
    }
}
