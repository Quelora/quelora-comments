<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Packs;

// phpcs:disable WordPress.WP.AlternativeFunctions -- streaming extracted files into the import's own folder.

use Closure;
use Quelora\Comments\Cloud\Export\ExportFailure;
use Quelora\Comments\Cloud\Export\ExportStorage;
use Quelora\Comments\Extensions\Gamification\Admin\ShopItemFields;
use Quelora\Comments\Extensions\Gamification\Assets\AssetFolder;
use Quelora\Comments\Extensions\Gamification\Shop\ItemEffect;
use Quelora\Comments\Extensions\Gamification\Shop\ShopItems;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON and to WP-CLI, never as HTML.

/**
 * The `gamification-pack-import` job (specs/gamification.md §7.3): the import's steps, each resumable, run until the
 * runner's budget is spent, then the job queues its own continuation (payload `importId`, the current import's id;
 * any other id is a forgotten import and does nothing):
 *
 * 1. `download` (an address): PackDownload writes the pack into the import's folder.
 * 2. `scan`: the whole archive is walked once and every header checked (TarReader), the manifest read and checked
 *    (PackManifest); nothing is written but the manifest and the list of files a frame needs. A refusal fails the
 *    import with its reason and removes its files, so a refused pack writes nothing. When items of the pack have the
 *    name of shop items, the import stops here in `review` with the list (PackRun::$overwrites) until the
 *    administrator accepts it (PackImport::confirm()); nothing is written before.
 * 3. `extract`: a second walk copies those files into the folder (resumed at the next file after a stop).
 * 4. `items`: the items, in the manifest's order, one at a time (PackItems), the progress saved after each.
 * 5. `finish`: the images no item, level or worn frame names are collected (those an updated item let go at once,
 *    others once a day old, so an image an administrator just uploaded for an item being edited stays), the `pack`
 *    block is recorded (option `quelora_gamification_packs`), the folder and the pack removed.
 *
 * A database or disk failure leaves the import where it was and the queue retries the job; once its attempts are
 * spent the import reads as stopped (PackImport::current()). WP-CLI runs the same steps in the foreground (runHere()).
 */
final class PackImportJob implements JobHandler
{
    public const TYPE = 'gamification-pack-import';

    /** The option that lists the packs imported (their `pack` block, §7.1). */
    public const PACKS_OPTION = 'quelora_gamification_packs';

    /** Attempts of a job before the import stops. */
    public const MAX_ATTEMPTS = 3;

    /** Unreferenced images younger than this stay (an upload not saved yet), in seconds. */
    public const KEEP_UNUSED_SECONDS = 86_400;

    private const MANIFEST = 'manifest.json';

    private const PLAN = 'plan.json';

    private const FREED = 'freed.txt';

    /** @var Closure(): ExportStorage */
    private Closure $storage;

    /** @var Closure(): bool */
    private Closure $cloud;

    /**
     * @param Closure(): ExportStorage $storage The storage of packs.
     * @param Closure(): bool          $cloud   Whether the site is in cloud mode, where the extension is inert.
     */
    public function __construct(
        private PackRunStore $store,
        Closure $storage,
        private PackLimits $limits,
        private ?JobQueue $queue,
        private ShopItems $items,
        private ShopItemFields $fields,
        private AssetFolder $assets,
        private PackDownload $download,
        private OptionStore $options,
        private ObjectIdGenerator $ids,
        private Clock $clock,
        Closure $cloud
    ) {
        $this->storage = $storage;
        $this->cloud = $cloud;
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        if (($this->cloud)()) {
            return;
        }
        $run = $this->store->load();
        if (null === $run || $run->id !== ($payload['importId'] ?? null) || !$run->working()) {
            return;
        }
        $this->advance($run, $deadline);
        if ($run->working() && null !== $this->queue) {
            $this->queue->enqueue(self::TYPE, ['importId' => $run->id]);
        }
    }

    /**
     * WP-CLI: runs the current import's steps here until it ends.
     *
     * @param (Closure(PackRun): void)|null $progress Receives the run after each step and batch.
     * @throws DatabaseError
     */
    public function runHere(PackRun $run, ?Closure $progress = null): PackRun
    {
        while ($run->working()) {
            $this->advance($run, Deadline::in($this->clock, 5_000));
            if (null !== $progress) {
                $progress($run);
            }
        }

        return $run;
    }

    /**
     * Runs the steps until the budget is spent or the import ends.
     *
     * @throws DatabaseError
     */
    public function advance(PackRun $run, Deadline $deadline): void
    {
        $run->status = PackRun::RUNNING;
        $this->save($run);
        try {
            while ($run->working()) {
                switch ($run->step) {
                    case PackRun::STEP_DOWNLOAD:
                        $this->downloadStep($run);
                        $run->step = PackRun::STEP_SCAN;
                        break;
                    case PackRun::STEP_SCAN:
                        $this->scan($run);
                        $run->step = PackRun::STEP_EXTRACT;
                        if ($run->overwriteCount > 0 && !$run->confirmed) {
                            $run->status = PackRun::REVIEW;
                        }
                        break;
                    case PackRun::STEP_EXTRACT:
                        if ($this->extract($run, $deadline)) {
                            $run->step = PackRun::STEP_ITEMS;
                        }
                        break;
                    case PackRun::STEP_ITEMS:
                        if ($this->importItems($run, $deadline)) {
                            $run->step = PackRun::STEP_FINISH;
                        }
                        break;
                    default:
                        $this->finish($run);
                }
                $this->save($run);
                if ($deadline->passed()) {
                    return;
                }
            }
        } catch (PackRefused $refused) {
            $this->fail($run, $refused);
        }
    }

    /**
     * @throws PackRefused
     */
    private function downloadStep(PackRun $run): void
    {
        $this->download->fetch((string) $run->url, $this->path($run, PackImport::PACK), $this->limits->packBytes);
        $run->url = null;
        $run->size = (int) filesize($this->path($run, PackImport::PACK));
        $run->received = $run->size;
    }

    /**
     * Checks the whole archive and the manifest; keeps the manifest and the plan of the files to extract, and lists
     * the shop items the pack overwrites.
     *
     * @throws PackRefused
     * @throws DatabaseError
     */
    private function scan(PackRun $run): void
    {
        $manifest = null;
        $limit = $this->limits->manifestBytes;
        $walk = $this->reader($run)->walk(
            static function (string $name, int $size, Closure $next) use (&$manifest, $limit): bool {
                if ('manifest.json' !== $name) {
                    return true;
                }
                if ($size > $limit) {
                    throw PackRefused::because(PackRefused::MANIFEST_TOO_LARGE);
                }
                $manifest = '';
                while (null !== ($chunk = $next())) {
                    $manifest .= $chunk;
                }

                return true;
            }
        );
        if (null === $manifest) {
            throw PackRefused::because(PackRefused::NO_MANIFEST);
        }
        $parsed = PackManifest::parse($manifest, $this->limits);
        $wanted = [];
        foreach ($parsed->items as $item) {
            foreach (PackItems::wanted($item, $walk['files'], $this->limits) as $name) {
                $wanted[$name] ??= count($wanted);
            }
        }
        $this->write($run, self::MANIFEST, $manifest);
        $this->write($run, self::PLAN, (string) wp_json_encode(['files' => $walk['files'], 'wanted' => $wanted]));
        foreach ($parsed->warnings as $code) {
            $run->warn('', $code, 'The pack block of the manifest is not valid and was left out');
        }
        $run->pack = $parsed->pack;
        $run->next = 0;
        $run->progress = ['done' => 0, 'total' => count($parsed->items)];
        $run->summary['total'] = count($parsed->items);
        $this->preview($run, $parsed->items);
    }

    /**
     * Lists the shop items the pack's items would overwrite: the first item of each name that the shop has, its price
     * and activation now and after the import, and whether the pack brings its image (a frame's).
     *
     * @param list<mixed> $items The manifest's items.
     * @throws DatabaseError
     */
    private function preview(PackRun $run, array $items): void
    {
        $run->overwrites = [];
        $run->overwriteCount = 0;
        $seen = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';
            if ('' === $name || isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $stored = $this->items->findByName($name);
            if (null === $stored) {
                continue;
            }
            $effect = is_string($item['effectType'] ?? null) ? $item['effectType'] : (string) $stored['effectType'];
            $price = $item['priceCoins'] ?? null;
            $active = is_bool($item['active'] ?? null) ? $item['active'] : (bool) $stored['active'];
            $run->overwrite(
                $name,
                ['priceCoins' => (int) $stored['priceCoins'], 'active' => (bool) $stored['active']],
                [
                    'priceCoins' => is_int($price) ? $price : null,
                    'active' => $active && ItemEffect::isSupported($effect),
                    'image' => ItemEffect::PROFILE_FRAME === $effect,
                ]
            );
        }
    }

    /**
     * Copies the files the frames need out of the archive; false when the budget stopped it.
     *
     * @throws PackRefused
     */
    private function extract(PackRun $run, Deadline $deadline): bool
    {
        $wanted = $this->plan($run)['wanted'];
        if ([] === $wanted) {
            return true;
        }
        $targets = [];
        foreach ($wanted as $name => $index) {
            $targets[$name] = $this->path($run, 'e' . $index . '.bin');
        }
        $walk = $this->reader($run)->walk(
            static function (string $name, int $size, Closure $next) use ($targets, $deadline): bool {
                if (!isset($targets[$name])) {
                    return true;
                }
                $out = @fopen($targets[$name], 'wb');
                if (false === $out) {
                    throw PackRefused::because(PackRefused::STORAGE);
                }
                try {
                    while (null !== ($chunk = $next())) {
                        if (false === fwrite($out, $chunk)) {
                            throw PackRefused::because(PackRefused::STORAGE);
                        }
                    }
                } finally {
                    fclose($out);
                }

                return !$deadline->passed();
            },
            $run->next
        );
        $run->next = $walk['next'];

        return $walk['complete'];
    }

    /**
     * Imports items until the budget is spent; true once all are done.
     *
     * @throws PackRefused
     * @throws DatabaseError
     */
    private function importItems(PackRun $run, Deadline $deadline): bool
    {
        $manifest = PackManifest::parse((string) $this->read($run, self::MANIFEST), $this->limits);
        $plan = $this->plan($run);
        $wanted = $plan['wanted'];
        $paths = [];
        foreach ($wanted as $name => $index) {
            $paths[$name] = $this->path($run, 'e' . $index . '.bin');
        }
        $importer = new PackItems(
            $this->items,
            $this->fields,
            $this->assets,
            $this->ids,
            $this->clock,
            $this->limits,
            $plan['files'],
            static fn (string $name): ?string => isset($paths[$name]) && is_file($paths[$name]) ? $paths[$name] : null
        );
        $seen = [];
        $total = count($manifest->items);
        for ($i = 0; $i < $run->progress['done'] && $i < $total; ++$i) {
            $item = $manifest->items[$i];
            if (is_array($item) && is_string($item['name'] ?? null) && '' !== trim($item['name'])) {
                $seen[trim($item['name'])] = true;
            }
        }
        while ($run->progress['done'] < $total) {
            $freed = [];
            try {
                $importer->import($manifest->items[$run->progress['done']], $run, $seen, $freed);
            } catch (\RuntimeException $failure) {
                if ($failure instanceof DatabaseError || $failure instanceof PackRefused) {
                    throw $failure;
                }
                throw PackRefused::because(PackRefused::STORAGE);
            }
            if ([] !== $freed) {
                $this->appendFreed($run, $freed);
            }
            ++$run->progress['done'];
            $this->save($run);
            if ($deadline->passed()) {
                return $run->progress['done'] >= $total;
            }
        }

        return true;
    }

    /**
     * Collects the unreferenced images, records the pack, removes the files: the import is done.
     *
     * @throws DatabaseError
     */
    private function finish(PackRun $run): void
    {
        $referenced = $this->items->referencedImages();
        if (null !== $referenced) {
            $freed = array_flip(array_filter(explode("\n", (string) $this->read($run, self::FREED))));
            $cutoff = intdiv($this->clock->milliseconds(), 1000) - self::KEEP_UNUSED_SECONDS;
            $collect = [];
            foreach ($this->assets->files() as $path => $written) {
                if (!isset($referenced[$path]) && (isset($freed[$path]) || $written < $cutoff)) {
                    $collect[] = $path;
                }
            }
            $this->assets->delete($collect);
            $run->images['removed'] += count($collect);
        }
        if (null !== $run->pack) {
            $packs = $this->options->get(self::PACKS_OPTION, []);
            $packs = is_array($packs) ? $packs : [];
            $key = $run->pack['id'] ?? $run->pack['name'] ?? $run->file;
            $packs[$key] = $run->pack + [
                'importedAt' => $this->clock->milliseconds(),
                'items' => $run->summary['inserted'] + $run->summary['updated'],
            ];
            $this->options->set(self::PACKS_OPTION, $packs, false);
        }
        $this->removeFiles($run);
        $run->status = PackRun::DONE;
        $run->finishedAt = $this->clock->milliseconds();
    }

    /**
     * Fails the import with a reason and removes its files.
     */
    private function fail(PackRun $run, PackRefused $refused): void
    {
        $this->removeFiles($run);
        $run->status = PackRun::FAILED;
        $run->code = $refused->reason;
        $run->message = $refused->getMessage();
        $run->url = null;
        $run->finishedAt = $this->clock->milliseconds();
        $this->save($run);
    }

    private function save(PackRun $run): void
    {
        $run->updatedAt = $this->clock->milliseconds();
        $this->store->save($run);
    }

    private function reader(PackRun $run): TarReader
    {
        return new TarReader($this->path($run, PackImport::PACK), $this->limits);
    }

    /**
     * The plan the scan wrote.
     *
     * @return array{files: array<string, int>, wanted: array<string, int>}
     * @throws PackRefused When it is missing (the folder was removed).
     */
    private function plan(PackRun $run): array
    {
        $plan = json_decode((string) $this->read($run, self::PLAN), true);
        if (!is_array($plan) || !is_array($plan['files'] ?? null) || !is_array($plan['wanted'] ?? null)) {
            throw PackRefused::because(PackRefused::STOPPED);
        }
        $files = [];
        foreach ($plan['files'] as $name => $size) {
            $files[(string) $name] = (int) $size;
        }
        $wanted = [];
        foreach ($plan['wanted'] as $name => $index) {
            $wanted[(string) $name] = (int) $index;
        }

        return ['files' => $files, 'wanted' => $wanted];
    }

    /**
     * @param list<string> $paths
     * @throws PackRefused
     */
    private function appendFreed(PackRun $run, array $paths): void
    {
        try {
            $storage = ($this->storage)();
            $offset = $storage->size($run->directory, self::FREED) ?? 0;
            $storage->append($run->directory, self::FREED, $offset, implode("\n", $paths) . "\n");
        } catch (ExportFailure) {
            throw PackRefused::because(PackRefused::STORAGE);
        }
    }

    /**
     * @throws PackRefused
     */
    private function path(PackRun $run, string $file): string
    {
        try {
            return ($this->storage)()->path($run->directory, $file);
        } catch (ExportFailure) {
            throw PackRefused::because(PackRefused::STORAGE);
        }
    }

    /**
     * @throws PackRefused
     */
    private function write(PackRun $run, string $file, string $data): void
    {
        try {
            ($this->storage)()->write($run->directory, $file, $data);
        } catch (ExportFailure) {
            throw PackRefused::because(PackRefused::STORAGE);
        }
    }

    /**
     * @throws PackRefused
     */
    private function read(PackRun $run, string $file): ?string
    {
        try {
            return ($this->storage)()->read($run->directory, $file);
        } catch (ExportFailure) {
            throw PackRefused::because(PackRefused::STORAGE);
        }
    }

    private function removeFiles(PackRun $run): void
    {
        try {
            ($this->storage)()->remove($run->directory);
        } catch (ExportFailure) {
            // Nothing to remove.
        }
    }
}
