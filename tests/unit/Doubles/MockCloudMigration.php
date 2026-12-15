<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Infrastructure\Http\Remote\RemoteResponse;

/**
 * The migration routes of the mock cloud's dashboard API (specs/cloud-mode.md §7 "Migration upload" and "Migration
 * download", `/client/:cid/migration/*`), as MockCloud serves them once the site key is accepted: the cloud's side of
 * the self-service move, both ways.
 *
 * The shapes are the reference's (quelora-dashboard-api `docs/openapi/client-migration-v1.yaml`):
 *
 * - Imports: opened by size and SHA-256 (a `done` import of the same package answers it again with `duplicate`, a
 *   `receiving` one is resumed, another one not final is a 409 `import_running` with it), written in
 *   `application/octet-stream` slices at an offset no further than what was received (a resent slice overwrites
 *   itself, a gap is a 409 `offset_mismatch` with `received`), completed (409 `incomplete`, 422 `checksum`, which
 *   refuses the import), then imported over `$polls` reads, ending as `$outcome` says. A suspended tenant gets 403
 *   `tenant_suspended`; a read-only one 403 `tenant_read_only` on open, slice and complete.
 * - Exports: the tenant export, made over `$exportPolls` reads, its package (`$package`) served in `Range` slices with
 *   the SHA-256 as `ETag` (an `If-Range` that is not it gets the whole package). Open to a suspended or read-only
 *   tenant.
 *
 * The knobs make the cloud misbehave as a real network does: lost answers after a written slice, an import the cloud
 * forgot, a package served corrupt or replaced, a server that ignores `Range`, an expired package. The state
 * round-trips through toArray()/fromArray() so the e2e site keeps it between requests.
 */
final class MockCloudMigration
{
    /** The largest slice the cloud takes. */
    public const MAX_CHUNK = 8_388_608;

    /** @var array<string, array<string, mixed>> Imports by id, with the bytes received (`bytes`). */
    public array $imports = [];

    /** @var array<string, array<string, mixed>> Exports by id. */
    public array $exports = [];

    /** How the next imports end: done, failed or refused. */
    public string $outcome = 'done';

    /** @var array{code: string, message: string} The problem of a failed or refused import. */
    public array $problem = ['code' => 'invalid_manifest', 'message' => 'The manifest cannot be read.'];

    /** @var array<string, mixed>|null The report of a done import; a small one when null. */
    public ?array $report = null;

    /** Reads of a queued import that answer `importing` before it ends. */
    public int $polls = 1;

    /** Answers to written slices to lose (a 504 after the write), from the next one on. */
    public int $lostAnswers = 0;

    /** The largest package an import takes (TENANT_IMPORT_MAX_BYTES). */
    public int $maxSize = 4_294_967_296;

    /** The bytes of the tenant export's package. */
    public string $package = '';

    /** Reads of an export that answer `running` before it is done. */
    public int $exportPolls = 1;

    /** How the next exports end: done, failed or expired. */
    public string $exportOutcome = 'done';

    /** Whether the export's package expired (404 `package_not_available`). */
    public bool $expired = false;

    /** Whether the package is served with one byte changed. */
    public bool $corrupt = false;

    /** Whether the package route ignores `Range` and serves the whole file with a 200. */
    public bool $ignoreRange = false;

    /** Whether the tenant exists (otherwise 404 `tenant_not_found`). */
    public bool $tenant = true;

    /** Whether the cloud has the routes (otherwise the 404 of a cloud before them). */
    public bool $routes = true;

    private int $nextId = 1;

    public function __construct(public string $cid, public int $now = 1800000000)
    {
    }

    /**
     * The answer to a migration route, or null for a path that is not one.
     *
     * @param array<mixed>          $query
     * @param array<string, string> $headers Lower-case names.
     */
    public function answer(
        string $method,
        string $path,
        array $query,
        array $headers,
        ?string $body,
        bool $suspended,
        bool $readOnly
    ): ?RemoteResponse {
        $route = '#^/client/([^/]+)/migration/(imports|exports)(?:/([^/]+))?(?:/(chunk|complete|package))?$#';
        if (1 !== preg_match($route, $path, $match)) {
            return null;
        }
        if (!$this->routes) {
            return new RemoteResponse(404, '<!DOCTYPE html><pre>Cannot ' . $method . ' ' . $path . '</pre>');
        }
        if ($match[1] !== $this->cid) {
            return self::json(403, ['success' => false, 'code' => 'site_key_scope', 'message' => 'Wrong client']);
        }
        if (!$this->tenant) {
            return self::json(404, ['success' => false, 'code' => 'tenant_not_found', 'message' => 'No such tenant']);
        }
        $id = $match[3] ?? '';
        $action = $match[4] ?? '';
        if ('exports' === $match[2]) {
            return $this->exportRoute($method, $id, $action, $headers);
        }
        if ($suspended) {
            return self::json(403, ['success' => false, 'code' => 'tenant_suspended', 'message' => 'Suspended']);
        }
        if ($readOnly && !in_array($method, ['GET', 'DELETE'], true)) {
            return self::json(403, ['success' => false, 'code' => 'tenant_read_only', 'message' => 'Read-only']);
        }

        return $this->importRoute($method, $id, $action, $query, $headers, $body);
    }

    /**
     * The import of an id as the cloud answers it.
     *
     * @return array<string, mixed>
     */
    public function import(string $id): array
    {
        $record = $this->imports[$id];
        unset($record['bytes'], $record['pollsLeft']);

        return $record;
    }

    /**
     * Forgets the end of what an import received, as a cloud that lost its last writes.
     */
    public function forget(string $id, int $received): void
    {
        $this->imports[$id]['bytes'] = substr((string) $this->imports[$id]['bytes'], 0, $received);
        $this->imports[$id]['received'] = $received;
    }

    /**
     * The state, for the e2e site's option.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $imports = [];
        foreach ($this->imports as $id => $record) {
            $record['bytes'] = base64_encode((string) $record['bytes']);
            $imports[$id] = $record;
        }

        return [
            'imports' => $imports,
            'exports' => $this->exports,
            'outcome' => $this->outcome,
            'problem' => $this->problem,
            'report' => $this->report,
            'polls' => $this->polls,
            'lostAnswers' => $this->lostAnswers,
            'package' => base64_encode($this->package),
            'exportPolls' => $this->exportPolls,
            'exportOutcome' => $this->exportOutcome,
            'corrupt' => $this->corrupt,
            'nextId' => $this->nextId,
        ];
    }

    /**
     * Takes back the state of toArray().
     *
     * @param array<string, mixed> $state
     */
    public function fromArray(array $state): self
    {
        foreach ((array) ($state['imports'] ?? []) as $id => $record) {
            $record = (array) $record;
            $record['bytes'] = (string) base64_decode((string) ($record['bytes'] ?? ''), true);
            $this->imports[(string) $id] = $record;
        }
        $this->exports = (array) ($state['exports'] ?? []);
        $this->outcome = (string) ($state['outcome'] ?? $this->outcome);
        $this->problem = is_array($state['problem'] ?? null) ? $state['problem'] : $this->problem;
        $this->report = is_array($state['report'] ?? null) ? $state['report'] : null;
        $this->polls = (int) ($state['polls'] ?? $this->polls);
        $this->lostAnswers = (int) ($state['lostAnswers'] ?? 0);
        $this->package = (string) base64_decode((string) ($state['package'] ?? ''), true);
        $this->exportPolls = (int) ($state['exportPolls'] ?? $this->exportPolls);
        $this->exportOutcome = (string) ($state['exportOutcome'] ?? $this->exportOutcome);
        $this->corrupt = true === ($state['corrupt'] ?? false);
        $this->nextId = (int) ($state['nextId'] ?? 1);

        return $this;
    }

    /**
     * @param array<mixed>          $query
     * @param array<string, string> $headers
     */
    private function importRoute(
        string $method,
        string $id,
        string $action,
        array $query,
        array $headers,
        ?string $body
    ): RemoteResponse {
        if ('' === $id) {
            if ('POST' === $method) {
                return $this->open(null === $body ? null : json_decode($body, true));
            }
            if ('GET' === $method && '1' === ($query['latest'] ?? null)) {
                $latest = array_key_last($this->imports);

                $import = null === $latest ? null : $this->import($latest);

                return self::json(200, ['success' => true, 'import' => $import]);
            }

            return self::notFound();
        }
        if (!isset($this->imports[$id])) {
            return self::json(404, ['success' => false, 'code' => 'import_not_found', 'message' => 'No such import']);
        }
        if ('chunk' === $action && 'PUT' === $method) {
            if ('application/octet-stream' !== ($headers['content-type'] ?? null)) {
                return self::json(415, ['success' => false, 'code' => 'unsupported_media_type', 'message' => 'Bytes']);
            }

            return $this->chunk($id, $query, (string) $body);
        }
        if ('complete' === $action && 'POST' === $method) {
            return $this->complete($id);
        }
        if ('' === $action && 'GET' === $method) {
            $this->progress($id);

            return self::json(200, ['success' => true, 'import' => $this->import($id)]);
        }
        if ('' === $action && 'DELETE' === $method) {
            if ('importing' === $this->imports[$id]['status']) {
                return self::json(409, self::running($this->import($id)));
            }
            if ('receiving' === $this->imports[$id]['status'] || 'queued' === $this->imports[$id]['status']) {
                $this->imports[$id]['status'] = 'cancelled';
                $this->imports[$id]['bytes'] = '';
            }

            return self::json(200, ['success' => true, 'import' => $this->import($id)]);
        }

        return self::notFound();
    }

    private function open(mixed $request): RemoteResponse
    {
        $size = is_array($request) ? ($request['size'] ?? null) : null;
        $sha256 = is_array($request) ? ($request['sha256'] ?? null) : null;
        if (!is_int($size) || $size < 1 || !is_string($sha256) || 1 !== preg_match('/^[0-9a-f]{64}$/', $sha256)) {
            return self::json(400, ['success' => false, 'code' => 'invalid_request', 'message' => 'size and sha256']);
        }
        if ($size > $this->maxSize) {
            return self::json(413, [
                'success' => false,
                'code' => 'too_large',
                'message' => 'Too large',
                'maxBytes' => $this->maxSize,
            ]);
        }
        foreach ($this->imports as $id => $record) {
            if ($sha256 === $record['sha256'] && 'done' === $record['status']) {
                return self::json(200, ['success' => true, 'import' => ['duplicate' => true] + $this->import($id)]);
            }
            if ($sha256 === $record['sha256'] && 'receiving' === $record['status']) {
                return self::json(200, ['success' => true, 'import' => $this->import($id)]);
            }
        }
        foreach ($this->imports as $id => $record) {
            if (in_array($record['status'], ['receiving', 'queued', 'importing'], true)) {
                return self::json(409, self::running($this->import($id)));
            }
        }
        $id = sprintf('%024x', 0xa000 + $this->nextId++);
        $this->imports[$id] = [
            'id' => $id,
            'source' => 'wordpress',
            'status' => 'receiving',
            'size' => $size,
            'received' => 0,
            'sha256' => $sha256,
            'createdAt' => $this->iso(),
            'updatedAt' => $this->iso(),
            'startedAt' => null,
            'finishedAt' => null,
            'packageCreatedAt' => null,
            'progress' => null,
            'report' => null,
            'problem' => null,
            'bytes' => '',
            'pollsLeft' => 0,
        ];

        return self::json(201, ['success' => true, 'import' => $this->import($id)]);
    }

    /**
     * @param array<mixed> $query
     */
    private function chunk(string $id, array $query, string $bytes): RemoteResponse
    {
        $record = $this->imports[$id];
        if ('receiving' !== $record['status']) {
            return self::json(409, ['success' => false, 'code' => 'not_receiving', 'import' => $this->import($id)]);
        }
        $offset = $query['offset'] ?? null;
        if (!is_string($offset) || !ctype_digit($offset)) {
            return self::json(400, ['success' => false, 'code' => 'invalid_request', 'message' => 'offset']);
        }
        $offset = (int) $offset;
        if ($offset > $record['received']) {
            return self::json(409, [
                'success' => false,
                'code' => 'offset_mismatch',
                'received' => $record['received'],
                'message' => 'Offset beyond what was received',
            ]);
        }
        if ('' === $bytes) {
            return self::json(400, ['success' => false, 'code' => 'empty_chunk', 'message' => 'Empty']);
        }
        if (strlen($bytes) > self::MAX_CHUNK) {
            return self::json(413, ['success' => false, 'code' => 'chunk_too_large', 'message' => 'Too large']);
        }
        if ($offset + strlen($bytes) > $record['size']) {
            return self::json(413, ['success' => false, 'code' => 'too_large', 'message' => 'Past the size']);
        }
        $record['bytes'] = substr((string) $record['bytes'], 0, $offset) . $bytes;
        $record['received'] = strlen($record['bytes']);
        $record['updatedAt'] = $this->iso();
        $this->imports[$id] = $record;
        if ($this->lostAnswers > 0) {
            --$this->lostAnswers;

            return new RemoteResponse(504, '<html>Gateway Timeout</html>');
        }

        return self::json(200, ['success' => true, 'import' => $this->import($id)]);
    }

    private function complete(string $id): RemoteResponse
    {
        $record = $this->imports[$id];
        if ('receiving' !== $record['status']) {
            return self::json(202, ['success' => true, 'import' => $this->import($id)]);
        }
        if ($record['received'] < $record['size']) {
            return self::json(409, ['success' => false, 'code' => 'incomplete', 'import' => $this->import($id)]);
        }
        if (!hash_equals((string) $record['sha256'], hash('sha256', (string) $record['bytes']))) {
            $record['status'] = 'refused';
            $record['problem'] = ['code' => 'checksum', 'message' => 'The package does not match'];
            $record['bytes'] = '';
            $this->imports[$id] = $record;

            return self::json(422, [
                'success' => false,
                'code' => 'checksum',
                'message' => 'The package does not match',
                'import' => $this->import($id),
            ]);
        }
        $record['status'] = 'queued';
        $record['pollsLeft'] = $this->polls;
        $record['updatedAt'] = $this->iso();
        $this->imports[$id] = $record;

        return self::json(202, ['success' => true, 'import' => $this->import($id)]);
    }

    /**
     * One read of a queued or importing import: it imports over `$polls` reads, then ends as `$outcome` says.
     */
    private function progress(string $id): void
    {
        $record = $this->imports[$id];
        if (!in_array($record['status'], ['queued', 'importing'], true)) {
            return;
        }
        if ($record['pollsLeft'] > 0) {
            --$record['pollsLeft'];
            $record['status'] = 'importing';
            $record['startedAt'] ??= $this->iso();
            $record['progress'] = ['step' => 'collections', 'collection' => 'comments', 'done' => 1, 'total' => 3];
            $this->imports[$id] = $record;

            return;
        }
        $record['status'] = $this->outcome;
        $record['startedAt'] ??= $this->iso();
        $record['finishedAt'] = $this->iso();
        $record['progress'] = null;
        $record['bytes'] = '';
        if ('done' === $this->outcome) {
            $record['report'] = $this->report ?? [
                'collections' => [
                    'comments' => ['inserted' => 3, 'updated' => 0, 'unchanged' => 0, 'removed' => 0, 'skipped' => 0],
                    'profiles' => ['inserted' => 2, 'updated' => 0, 'unchanged' => 0, 'removed' => 0, 'skipped' => 1],
                ],
                'skipped' => [
                    [
                        'collection' => 'profiles',
                        '_id' => 'aaaaaaaaaaaaaaaaaaaaaaaa',
                        'reason' => 'duplicate_key',
                        'line' => 2,
                    ],
                ],
                'notImported' => ['gamificationledgers'],
                'warnings' => [],
                'settings' => ['applied' => ['moderation'], 'keptCloud' => ['login']],
            ];
        } else {
            $record['problem'] = $this->problem;
        }
        $this->imports[$id] = $record;
    }

    /**
     * @param array<string, string> $headers
     */
    private function exportRoute(string $method, string $id, string $action, array $headers): RemoteResponse
    {
        if ('' === $id && 'POST' === $method) {
            foreach ($this->exports as $running) {
                if ('running' === $running['status']) {
                    return self::json(200, ['success' => true, 'export' => $this->export((string) $running['id'])]);
                }
            }
            $id = sprintf('%024x', 0xe000 + $this->nextId++);
            $this->exports[$id] = [
                'id' => $id,
                'status' => 'running',
                'createdAt' => $this->iso(),
                'pollsLeft' => $this->exportPolls,
            ];

            return self::json(202, ['success' => true, 'export' => $this->export($id)]);
        }
        if (!isset($this->exports[$id])) {
            return self::json(404, ['success' => false, 'code' => 'export_not_found', 'message' => 'No such export']);
        }
        if ('' === $action && 'GET' === $method) {
            if ('running' === $this->exports[$id]['status']) {
                if ($this->exports[$id]['pollsLeft'] > 0) {
                    --$this->exports[$id]['pollsLeft'];
                } else {
                    $this->exports[$id]['status'] = $this->exportOutcome;
                }
            }

            return self::json(200, ['success' => true, 'export' => $this->export($id)]);
        }
        if ('package' === $action && 'GET' === $method) {
            return $this->package($id, $headers);
        }

        return self::notFound();
    }

    /**
     * An export as the cloud answers it: the contract's shape, or tenantExportService's own.
     *
     * @return array<string, mixed>
     */
    private function export(string $id): array
    {
        $record = $this->exports[$id];
        $done = 'done' === $record['status'];
        $size = $done ? strlen($this->package) : null;
        $sha256 = $done ? hash('sha256', $this->package) : null;
        $failed = 'failed' === $record['status'];

        return [
            'id' => $id,
            'status' => $record['status'],
            'size' => $size,
            'sha256' => $sha256,
            'createdAt' => $record['createdAt'],
            'packageCreatedAt' => $done ? $this->iso() : null,
            'problem' => $failed ? ['code' => 'interrupted', 'message' => 'The export stopped.'] : null,
        ];
    }

    /**
     * The export's package, whole or the slice `Range` names, with the SHA-256 as `ETag`.
     *
     * @param array<string, string> $headers
     */
    private function package(string $id, array $headers): RemoteResponse
    {
        if ('done' !== $this->exports[$id]['status'] || $this->expired) {
            return self::json(404, ['success' => false, 'code' => 'package_not_available', 'message' => 'Gone']);
        }
        $bytes = $this->package;
        if ($this->corrupt && '' !== $bytes) {
            $bytes[0] = chr(ord($bytes[0]) ^ 0xff);
        }
        $total = strlen($bytes);
        $tag = '"' . hash('sha256', $this->package) . '"';
        $etag = ['etag' => $tag, 'content-type' => 'application/zip', 'accept-ranges' => 'bytes'];
        $range = $headers['range'] ?? null;
        $ifRange = $headers['if-range'] ?? null;
        if (
            $this->ignoreRange || null === $range || (null !== $ifRange && $ifRange !== $tag)
            || 1 !== preg_match('/^bytes=(\d+)-(\d+)$/', $range, $match)
        ) {
            return new RemoteResponse(200, $bytes, $etag);
        }
        $from = (int) $match[1];
        $to = min((int) $match[2], $total - 1);
        if ($from >= $total || $to < $from) {
            return new RemoteResponse(
                416,
                (string) json_encode(['success' => false, 'code' => 'range_not_satisfiable', 'message' => 'Range']),
                ['content-range' => 'bytes */' . $total]
            );
        }

        return new RemoteResponse(
            206,
            substr($bytes, $from, $to - $from + 1),
            $etag + ['content-range' => 'bytes ' . $from . '-' . $to . '/' . $total]
        );
    }

    /**
     * The refusal `import_running`, with the import that is not finished.
     *
     * @param array<string, mixed> $import
     * @return array<string, mixed>
     */
    private static function running(array $import): array
    {
        return ['success' => false, 'code' => 'import_running', 'message' => 'Another import', 'import' => $import];
    }

    private function iso(): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z', $this->now);
    }

    private static function notFound(): RemoteResponse
    {
        return self::json(404, ['success' => false, 'code' => 'not_found', 'message' => 'Not found']);
    }

    /**
     * @param array<mixed> $body
     */
    private static function json(int $status, array $body): RemoteResponse
    {
        return new RemoteResponse($status, (string) json_encode($body));
    }
}
