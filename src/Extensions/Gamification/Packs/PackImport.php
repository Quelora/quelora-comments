<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Packs;

use Closure;
use Quelora\Comments\Cloud\Export\ExportFailure;
use Quelora\Comments\Cloud\Export\ExportStorage;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Http\UploadedFile;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON and to WP-CLI, never as HTML.

/**
 * Starts and follows a pack import (specs/gamification.md §6.13, §7.3), as the admin routes and WP-CLI drive it. One
 * import at a time; the pack lands in the protected storage of packs (ExportStorage::forPacks(): random folder, deny
 * files, movable outside the web root) by one of four ways:
 *
 * - in slices (begin(), append(), complete()), since shared hosts cap the size of a request: each slice is at most
 *   8 MiB and below the host's own limit, so a pack of any size up to 1 GiB arrives on a host that accepts 64 MB or
 *   less; an interrupted upload continues from what the site has (`received`), and one left for 24 hours is removed;
 * - as one multipart upload within the host's limit (upload(), the cloud's route);
 * - from an `https` address (fromUrl()), downloaded by the job (PackDownload);
 * - from a file on the server (fromFile(), WP-CLI), copied, then imported in the foreground.
 *
 * The `gamification-pack-import` job (PackImportJob) then checks the archive and imports the items. A pack that
 * overwrites shop items waits in `review` until confirm() (or cancel(); left for a day, it is removed). An import
 * whose job stopped for good (its attempts spent) reads as failed, `stopped`.
 */
final class PackImport
{
    /** The largest slice of an upload. */
    public const MAX_CHUNK = 8_388_608;

    /** Room left in a request for its headers. */
    private const REQUEST_MARGIN = 65_536;

    /** How long an upload left alone is kept. */
    public const UPLOAD_KEEP_MS = 86_400_000;

    /** How long a foreground (WP-CLI) import may go without progress before it reads as stopped. */
    private const FOREGROUND_STALE_MS = 900_000;

    /** The pack's file in its folder. */
    public const PACK = 'pack.gpack';

    /** @var Closure(): ExportStorage */
    private Closure $storage;

    /** @var Closure(): bool */
    private Closure $jobOpen;

    /** @var Closure(string): void */
    private Closure $runSoon;

    /** @var Closure(): int */
    private Closure $hostLimit;

    /**
     * @param Closure(): ExportStorage $storage   The storage of packs, built when a file is touched.
     * @param Closure(): bool          $jobOpen   Whether a `gamification-pack-import` job waits or runs.
     * @param Closure(string): void    $runSoon   Asks WP-Cron to run the queue soon (a job's id).
     * @param Closure(): int           $hostLimit The largest request body the host takes (wp_max_upload_size()).
     */
    public function __construct(
        private PackRunStore $store,
        Closure $storage,
        private PackLimits $limits,
        private ?JobQueue $queue,
        Closure $jobOpen,
        Closure $runSoon,
        private ObjectIdGenerator $ids,
        private Clock $clock,
        Closure $hostLimit
    ) {
        $this->storage = $storage;
        $this->jobOpen = $jobOpen;
        $this->runSoon = $runSoon;
        $this->hostLimit = $hostLimit;
    }

    /**
     * The largest slice the site takes: 8 MiB, less on a host whose limit is lower.
     */
    public function maxChunk(): int
    {
        $host = ($this->hostLimit)();
        if ($host <= 0) {
            return self::MAX_CHUNK;
        }

        $room = $host > 2 * self::REQUEST_MARGIN ? $host - self::REQUEST_MARGIN : intdiv($host, 2);

        return max(1, min(self::MAX_CHUNK, $room));
    }

    /**
     * The current import as the routes show it, or null. An upload left alone for a day is removed here; an import
     * whose job is gone is marked stopped.
     *
     * @return array<string, mixed>|null
     * @throws DatabaseError
     */
    public function describe(): ?array
    {
        $run = $this->current();

        return null === $run ? null : $run->describe($this->maxChunk());
    }

    /**
     * The current import, checked as describe() says.
     *
     * @throws DatabaseError
     */
    public function current(): ?PackRun
    {
        $run = $this->store->load();
        if (null === $run) {
            return null;
        }
        $now = $this->clock->milliseconds();
        $waiting = PackRun::UPLOADING === $run->status || PackRun::REVIEW === $run->status;
        if ($waiting && $now - $run->updatedAt > self::UPLOAD_KEEP_MS) {
            $this->discard($run);

            return null;
        }
        if ($run->working()) {
            $stale = PackRun::SOURCE_FILE === $run->source
                ? $now - $run->updatedAt > self::FOREGROUND_STALE_MS
                : !($this->jobOpen)();
            if ($stale) {
                $this->stop($run, PackRefused::STOPPED, PackRefused::messageOf(PackRefused::STOPPED));
            }
        }

        return $run;
    }

    /**
     * Starts an upload of `$size` bytes, forgetting the previous import.
     *
     * @throws PackRefused IMPORT_RUNNING, INVALID_SIZE, PACK_TOO_LARGE, STORAGE.
     * @throws DatabaseError
     */
    public function begin(int $size, string $name): PackRun
    {
        $this->refuseWhileWorking();
        if ($size < 1) {
            throw PackRefused::because(PackRefused::INVALID_SIZE);
        }
        if ($size > $this->limits->packBytes) {
            throw PackRefused::because(PackRefused::PACK_TOO_LARGE);
        }

        return $this->newRun(PackRun::UPLOADING, PackRun::SOURCE_UPLOAD, $name, $size);
    }

    /**
     * Writes a slice at `$offset`; a slice sent again after a lost answer is written over itself.
     *
     * @throws PackRefused NOT_UPLOADING, CHUNK_TOO_LARGE, INVALID_OFFSET, STORAGE.
     */
    public function append(int $offset, string $data): PackRun
    {
        $run = $this->store->load();
        if (null === $run || PackRun::UPLOADING !== $run->status) {
            throw PackRefused::because(PackRefused::NOT_UPLOADING);
        }
        $length = strlen($data);
        if ($length > self::MAX_CHUNK) {
            throw PackRefused::because(PackRefused::CHUNK_TOO_LARGE);
        }
        if ($offset < 0 || $offset > $run->received || $offset + $length > $run->size) {
            throw new PackRefused(PackRefused::INVALID_OFFSET);
        }
        try {
            ($this->storage)()->append($run->directory, self::PACK, $offset, $data);
        } catch (ExportFailure) {
            throw PackRefused::because(PackRefused::STORAGE);
        }
        $run->received = $offset + $length;
        $this->touch($run);

        return $run;
    }

    /**
     * Ends an upload: the import is queued.
     *
     * @throws PackRefused NOT_UPLOADING, UPLOAD_INCOMPLETE.
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function complete(): PackRun
    {
        $run = $this->store->load();
        if (null === $run || PackRun::UPLOADING !== $run->status) {
            throw PackRefused::because(PackRefused::NOT_UPLOADING);
        }
        if ($run->received !== $run->size) {
            throw PackRefused::because(PackRefused::UPLOAD_INCOMPLETE);
        }
        $run->status = PackRun::QUEUED;
        $run->step = PackRun::STEP_SCAN;

        return $this->enqueue($run);
    }

    /**
     * A pack sent whole as the multipart field `pack` (the cloud's route), within the host's upload limit.
     *
     * @param array<string, mixed> $file One entry of `$_FILES`.
     * @param bool                 $uploaded Whether the file must be one PHP received (wp_handle_upload()); the
     *                                       tests send their own.
     * @throws PackRefused NO_FILE, IMPORT_RUNNING, PACK_TOO_LARGE, STORAGE.
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function upload(array $file, bool $uploaded = true): PackRun
    {
        $source = $file['tmp_name'] ?? null;
        if (UPLOAD_ERR_OK !== (int) ($file['error'] ?? UPLOAD_ERR_OK) || !is_string($source) || !is_file($source)) {
            throw PackRefused::because(PackRefused::NO_FILE);
        }
        $this->refuseWhileWorking();
        $size = (int) filesize($source);
        if ($size < 1) {
            throw PackRefused::because(PackRefused::NO_FILE);
        }
        if ($size > $this->limits->packBytes) {
            throw PackRefused::because(PackRefused::PACK_TOO_LARGE);
        }
        $name = is_string($file['name'] ?? null) ? $file['name'] : '';
        $run = $this->newRun(PackRun::UPLOADING, PackRun::SOURCE_UPLOAD, $name, $size);
        $this->place($run, $source, $uploaded ? UploadedFile::UPLOAD : UploadedFile::MOCK, $file);
        $run->received = $size;
        $run->status = PackRun::QUEUED;

        return $this->enqueue($run);
    }

    /**
     * An import from an `https` address; the job downloads it.
     *
     * @throws PackRefused INVALID_URL, IMPORT_RUNNING, STORAGE.
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function fromUrl(string $url): PackRun
    {
        $url = trim($url);
        if (!PackDownload::acceptable($url)) {
            throw PackRefused::because(PackRefused::INVALID_URL);
        }
        $this->refuseWhileWorking();
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $run = $this->newRun(PackRun::QUEUED, PackRun::SOURCE_URL, rawurldecode(basename($path)), 0);
        $run->url = $url;
        $run->host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        $run->step = PackRun::STEP_DOWNLOAD;

        return $this->enqueue($run);
    }

    /**
     * WP-CLI: a pack on the server, copied into the storage; the caller runs the import (PackImportJob::runHere()).
     *
     * @throws PackRefused NO_FILE, IMPORT_RUNNING, PACK_TOO_LARGE, STORAGE.
     * @throws DatabaseError
     */
    public function fromFile(string $path): PackRun
    {
        if (!is_file($path) || !is_readable($path)) {
            throw PackRefused::because(PackRefused::NO_FILE);
        }
        $this->refuseWhileWorking();
        $size = (int) filesize($path);
        if ($size > $this->limits->packBytes) {
            throw PackRefused::because(PackRefused::PACK_TOO_LARGE);
        }
        $run = $this->newRun(PackRun::UPLOADING, PackRun::SOURCE_FILE, basename($path), $size);
        $this->place($run, $path);
        $run->received = $size;
        $run->status = PackRun::RUNNING;
        $this->touch($run);

        return $run;
    }

    /**
     * WP-CLI: an import from an address, downloaded and run in the foreground by the caller.
     *
     * @throws PackRefused INVALID_URL, IMPORT_RUNNING, STORAGE.
     * @throws DatabaseError
     */
    public function fromUrlHere(string $url): PackRun
    {
        $url = trim($url);
        if (!PackDownload::acceptable($url)) {
            throw PackRefused::because(PackRefused::INVALID_URL);
        }
        $this->refuseWhileWorking();
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $run = $this->newRun(PackRun::RUNNING, PackRun::SOURCE_FILE, rawurldecode(basename($path)), 0);
        $run->url = $url;
        $run->host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        $run->step = PackRun::STEP_DOWNLOAD;
        $this->touch($run);

        return $run;
    }

    /**
     * Accepts the shop items a pack in review overwrites: the job goes on with it, or, for WP-CLI ($here), the
     * caller does (PackImportJob::runHere()).
     *
     * @throws PackRefused NO_IMPORT, NOT_IN_REVIEW.
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function confirm(bool $here = false): PackRun
    {
        $run = $this->current();
        if (null === $run) {
            throw PackRefused::because(PackRefused::NO_IMPORT);
        }
        if (PackRun::REVIEW !== $run->status) {
            throw PackRefused::because(PackRefused::NOT_IN_REVIEW);
        }
        $run->confirmed = true;
        if ($here) {
            $run->status = PackRun::RUNNING;
            $this->touch($run);

            return $run;
        }
        $run->status = PackRun::QUEUED;

        return $this->enqueue($run);
    }

    /**
     * Forgets the import (an upload, a pack in review, or a finished import's report) and removes its files.
     *
     * @throws PackRefused NO_IMPORT, IMPORT_RUNNING.
     * @throws DatabaseError
     */
    public function cancel(): void
    {
        $run = $this->current();
        if (null === $run) {
            throw PackRefused::because(PackRefused::NO_IMPORT);
        }
        if ($run->working()) {
            throw PackRefused::because(PackRefused::IMPORT_RUNNING);
        }
        $this->discard($run);
    }

    /**
     * @throws PackRefused IMPORT_RUNNING.
     * @throws DatabaseError
     */
    private function refuseWhileWorking(): void
    {
        $run = $this->current();
        if (null !== $run && $run->working()) {
            throw PackRefused::because(PackRefused::IMPORT_RUNNING);
        }
        if (null !== $run) {
            $this->discard($run);
        }
    }

    /**
     * A new run with its folder, saved.
     *
     * @throws PackRefused STORAGE.
     */
    private function newRun(string $status, string $source, string $name, int $size): PackRun
    {
        try {
            $directory = ($this->storage)()->newDirectory();
        } catch (ExportFailure) {
            throw PackRefused::because(PackRefused::STORAGE);
        }
        $now = $this->clock->milliseconds();
        $run = new PackRun(
            $this->ids->generate(),
            $status,
            $source,
            self::displayName($name),
            $size,
            $directory,
            $now,
            $now
        );
        $this->store->save($run);

        return $run;
    }

    /**
     * Puts a whole pack into its folder: an upload through WordPress's uploader, a file on the server (WP-CLI) as a
     * copy. The pack's content is checked by the import's scan step, not by its type.
     *
     * @param string|null               $action The upload action (UploadedFile::UPLOAD or MOCK); null for a copy.
     * @param array<string, mixed>|null $file   The upload's entry of `$_FILES`.
     * @throws PackRefused STORAGE.
     */
    private function place(PackRun $run, string $source, ?string $action = null, ?array $file = null): void
    {
        try {
            $target = ($this->storage)()->path($run->directory, self::PACK);
        } catch (ExportFailure) {
            throw PackRefused::because(PackRefused::STORAGE);
        }
        if (null !== $action && null !== $file) {
            $placed = UploadedFile::moveTo($file, $target, null, $action);
        } else {
            // phpcs:ignore WordPress.WP.AlternativeFunctions -- a local copy into the plugin's own protected folder.
            $placed = @copy($source, $target);
        }
        if (!$placed) {
            $this->discard($run);
            throw PackRefused::because(PackRefused::STORAGE);
        }
    }

    /**
     * Saves a run queued and queues its job.
     *
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    private function enqueue(PackRun $run): PackRun
    {
        $this->touch($run);
        if (null === $this->queue) {
            $this->stop($run, PackRefused::STOPPED, PackRefused::messageOf(PackRefused::STOPPED));

            return $run;
        }
        $id = $this->queue->enqueue(PackImportJob::TYPE, ['importId' => $run->id]);
        ($this->runSoon)($id);

        return $run;
    }

    /**
     * Marks a run failed and removes its files.
     */
    private function stop(PackRun $run, string $code, string $message): void
    {
        $this->removeFiles($run);
        $run->status = PackRun::FAILED;
        $run->code = $code;
        $run->message = $message;
        $run->url = null;
        $run->finishedAt = $this->clock->milliseconds();
        $this->touch($run);
    }

    private function discard(PackRun $run): void
    {
        $this->removeFiles($run);
        $this->store->clear();
    }

    private function removeFiles(PackRun $run): void
    {
        try {
            ($this->storage)()->remove($run->directory);
        } catch (ExportFailure) {
            // Nothing to remove.
        }
    }

    private function touch(PackRun $run): void
    {
        $run->updatedAt = $this->clock->milliseconds();
        $this->store->save($run);
    }

    /**
     * A file name for people: no folders, no control characters, at most 191 characters.
     */
    private static function displayName(string $name): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/', '', basename(str_replace('\\', '/', $name)));
        $name = mb_check_encoding($name, 'UTF-8') ? $name : '';

        return '' === $name ? 'pack.gpack' : mb_substr($name, 0, 191, 'UTF-8');
    }
}
