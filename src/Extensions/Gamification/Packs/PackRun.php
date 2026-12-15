<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Packs;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON and to WP-CLI, never as HTML.

/**
 * The current pack import (specs/gamification.md §6.13, §7.3), kept in the option `quelora_gamification_pack_import`
 * (not autoloaded) so its progress and report survive a reload and reach WP-CLI: where the pack came from, the step
 * the `gamification-pack-import` job is at, the counts and the per-item errors and warnings.
 *
 * A pack that would overwrite shop items (same name) stops after its checks, in `review`, with the list of those
 * items, until the administrator accepts it (`confirmed`) or forgets it: a pack made by someone else cannot reprice,
 * re-picture or switch on the site's items unseen (security review S-34).
 *
 * @phpstan-type Overwrite array{
 *     name: string,
 *     current: array{priceCoins: int, active: bool},
 *     incoming: array{priceCoins: int|null, active: bool, image: bool}
 * }
 */
final class PackRun
{
    public const UPLOADING = 'uploading';
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    /** Checked, and waiting for the administrator to accept the items it overwrites (`overwrites`). */
    public const REVIEW = 'review';
    public const DONE = 'done';
    public const FAILED = 'failed';

    public const SOURCE_UPLOAD = 'upload';
    public const SOURCE_URL = 'url';
    public const SOURCE_FILE = 'file';

    public const STEP_DOWNLOAD = 'download';
    public const STEP_SCAN = 'scan';
    public const STEP_EXTRACT = 'extract';
    public const STEP_ITEMS = 'items';
    public const STEP_FINISH = 'finish';

    /** Item errors and warnings kept in the report; the counts go on. */
    public const MAX_NOTES = 1000;

    /** Overwritten items listed in a review; the count goes on. */
    public const MAX_OVERWRITES = 500;

    public string $step = self::STEP_SCAN;

    public int $received = 0;

    /** The next archive file of the extraction (a walk resumed after the runner's budget). */
    public int $next = 0;

    /** @var array{done: int, total: int} */
    public array $progress = ['done' => 0, 'total' => 0];

    /** @var array{total: int, inserted: int, updated: int, failed: int} */
    public array $summary = ['total' => 0, 'inserted' => 0, 'updated' => 0, 'failed' => 0];

    /** @var array{stored: int, reused: int, removed: int} */
    public array $images = ['stored' => 0, 'reused' => 0, 'removed' => 0];

    /** @var list<array{name: string, error: string, code: string}> */
    public array $errors = [];

    /** @var list<array{name: string, warning: string, code: string}> */
    public array $warnings = [];

    public ?string $code = null;

    public ?string $message = null;

    /** @var array<string, string>|null */
    public ?array $pack = null;

    /** The address of a URL import, kept until the download; only its host is shown. */
    public ?string $url = null;

    public ?string $host = null;

    public ?int $finishedAt = null;

    /**
     * The shop items the pack overwrites (same name), as they are and as the pack makes them; `image` is whether the
     * pack brings the item's image.
     *
     * @var list<Overwrite>
     */
    public array $overwrites = [];

    /** How many shop items the pack overwrites. */
    public int $overwriteCount = 0;

    /** Whether the administrator accepted the overwrites. */
    public bool $confirmed = false;

    /**
     * @param string $id        The import's id (an ObjectId).
     * @param string $status    One of the statuses.
     * @param string $source    Where the pack comes from.
     * @param string $file      Its file name, for people.
     * @param int    $size      Its size in bytes (0 until a download ends).
     * @param string $directory Its folder in the protected storage (32 hex characters).
     * @param int    $createdAt Epoch milliseconds.
     * @param int    $updatedAt Epoch milliseconds of the last change.
     */
    public function __construct(
        public string $id,
        public string $status,
        public string $source,
        public string $file,
        public int $size,
        public string $directory,
        public int $createdAt,
        public int $updatedAt
    ) {
    }

    /**
     * Whether the job (or WP-CLI) still works on it.
     */
    public function working(): bool
    {
        return self::QUEUED === $this->status || self::RUNNING === $this->status;
    }

    /**
     * Whether it ended, either way.
     */
    public function finished(): bool
    {
        return self::DONE === $this->status || self::FAILED === $this->status;
    }

    /**
     * Records an item that failed (`summary.failed`, and the error while there is room).
     */
    public function fail(string $name, string $code, string $error): void
    {
        ++$this->summary['failed'];
        if (count($this->errors) < self::MAX_NOTES) {
            $this->errors[] = ['name' => $name, 'error' => $error, 'code' => $code];
        }
    }

    /**
     * Records an item the pack overwrites, listed while there is room.
     *
     * @param array{priceCoins: int, active: bool}                    $current
     * @param array{priceCoins: int|null, active: bool, image: bool} $incoming
     */
    public function overwrite(string $name, array $current, array $incoming): void
    {
        ++$this->overwriteCount;
        if (count($this->overwrites) < self::MAX_OVERWRITES) {
            $this->overwrites[] = ['name' => $name, 'current' => $current, 'incoming' => $incoming];
        }
    }

    /**
     * Records a warning while there is room.
     */
    public function warn(string $name, string $code, string $warning): void
    {
        if (count($this->warnings) < self::MAX_NOTES) {
            $this->warnings[] = ['name' => $name, 'warning' => $warning, 'code' => $code];
        }
    }

    /**
     * The stored form.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * A stored run; null for anything else.
     */
    public static function fromArray(mixed $data): ?self
    {
        if (!is_array($data)) {
            return null;
        }
        foreach (['id', 'status', 'source', 'file', 'directory'] as $key) {
            if (!is_string($data[$key] ?? null)) {
                return null;
            }
        }
        $run = new self(
            (string) $data['id'],
            (string) $data['status'],
            (string) $data['source'],
            (string) $data['file'],
            (int) ($data['size'] ?? 0),
            (string) $data['directory'],
            (int) ($data['createdAt'] ?? 0),
            (int) ($data['updatedAt'] ?? 0)
        );
        $run->step = is_string($data['step'] ?? null) ? $data['step'] : self::STEP_SCAN;
        $run->received = (int) ($data['received'] ?? 0);
        $run->next = (int) ($data['next'] ?? 0);
        foreach (['progress', 'summary', 'images'] as $key) {
            if (is_array($data[$key] ?? null)) {
                foreach (array_keys($run->{$key}) as $count) {
                    $run->{$key}[$count] = (int) ($data[$key][$count] ?? 0);
                }
            }
        }
        foreach (self::notes($data['errors'] ?? null, 'error') as $note) {
            $run->errors[] = ['name' => $note['name'], 'error' => $note['text'], 'code' => $note['code']];
        }
        foreach (self::notes($data['warnings'] ?? null, 'warning') as $note) {
            $run->warnings[] = ['name' => $note['name'], 'warning' => $note['text'], 'code' => $note['code']];
        }
        $run->code = is_string($data['code'] ?? null) ? $data['code'] : null;
        $run->message = is_string($data['message'] ?? null) ? $data['message'] : null;
        $run->pack = is_array($data['pack'] ?? null) ? array_map('strval', $data['pack']) : null;
        $run->url = is_string($data['url'] ?? null) ? $data['url'] : null;
        $run->host = is_string($data['host'] ?? null) ? $data['host'] : null;
        $run->finishedAt = isset($data['finishedAt']) ? (int) $data['finishedAt'] : null;
        foreach (is_array($data['overwrites'] ?? null) ? $data['overwrites'] : [] as $entry) {
            if (is_array($entry) && is_array($entry['current'] ?? null) && is_array($entry['incoming'] ?? null)) {
                $incoming = $entry['incoming'];
                $run->overwrites[] = [
                    'name' => (string) ($entry['name'] ?? ''),
                    'current' => [
                        'priceCoins' => (int) ($entry['current']['priceCoins'] ?? 0),
                        'active' => (bool) ($entry['current']['active'] ?? false),
                    ],
                    'incoming' => [
                        'priceCoins' => isset($incoming['priceCoins']) ? (int) $incoming['priceCoins'] : null,
                        'active' => (bool) ($incoming['active'] ?? false),
                        'image' => (bool) ($incoming['image'] ?? false),
                    ],
                ];
            }
        }
        $run->overwriteCount = max(count($run->overwrites), (int) ($data['overwriteCount'] ?? 0));
        $run->confirmed = true === ($data['confirmed'] ?? false);

        return $run;
    }

    /**
     * What the admin API and WP-CLI show: no folder, no address (a signed address may carry a secret), only its host.
     *
     * @param int $maxChunk The largest slice of an upload the site takes.
     * @return array<string, mixed>
     */
    public function describe(int $maxChunk): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'step' => $this->step,
            'source' => $this->source,
            'file' => $this->file,
            'host' => $this->host,
            'size' => $this->size,
            'received' => $this->received,
            'maxChunk' => $maxChunk,
            'progress' => $this->progress,
            'summary' => $this->summary,
            'images' => $this->images,
            'errors' => $this->errors,
            'warnings' => $this->warnings,
            'code' => $this->code,
            'message' => $this->message,
            'pack' => $this->pack,
            'overwrites' => $this->overwrites,
            'overwriteCount' => $this->overwriteCount,
            'createdAt' => $this->createdAt,
            'finishedAt' => $this->finishedAt,
        ];
    }

    /**
     * Stored notes, checked: each one's name, code and text (stored under $key).
     *
     * @return list<array{name: string, code: string, text: string}>
     */
    private static function notes(mixed $list, string $key): array
    {
        $notes = [];
        foreach (is_array($list) ? $list : [] as $note) {
            if (is_array($note)) {
                $notes[] = [
                    'name' => (string) ($note['name'] ?? ''),
                    'code' => (string) ($note['code'] ?? ''),
                    'text' => (string) ($note[$key] ?? ''),
                ];
            }
        }

        return $notes;
    }
}
