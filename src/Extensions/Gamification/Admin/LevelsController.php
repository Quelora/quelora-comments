<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Admin;

use Closure;
use Quelora\Comments\Extensions\Gamification\Api\Documents;
use Quelora\Comments\Extensions\Gamification\Content\ContentTranslations;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Levels (specs/gamification.md §6.5): `GET /gamification/levels` by threshold, `POST /gamification/levels` to create
 * one or, with `_id`, change the fields given, `DELETE /gamification/levels/{id}`. Thresholds are unique. Every change
 * queues the `gamification-relevel` job, which moves the members whose level changed (G35). A frame image no level,
 * item or worn frame names any more after a change or a delete is deleted (§7.5).
 */
final class LevelsController extends AdminController
{
    public const PATH = '/gamification/levels';

    /** Highest threshold accepted: far above any XP total a site reaches. */
    private const MAX_POINTS = 1_000_000_000_000;

    private const ORDER_RANGE = 1_000_000;

    /** @var Closure(): void */
    private Closure $relevel;

    /** @var Closure(string): bool */
    private Closure $frameExists;

    /** @var Closure(list<string>): void */
    private Closure $collect;

    /**
     * @param Closure(): void             $relevel     Queues the `gamification-relevel` job.
     * @param Closure(string): bool       $frameExists Whether a frame path names an image of the asset folder.
     * @param Closure(list<string>): void $collect     Deletes the images among these that nothing names any more.
     */
    public function __construct(
        private AdminTables $tables,
        private ObjectIdGenerator $ids,
        private Clock $clock,
        Closure $relevel,
        Closure $frameExists,
        Closure $collect
    ) {
        $this->relevel = $relevel;
        $this->frameExists = $frameExists;
        $this->collect = $collect;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                self::PATH,
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->json(
                    array_map(
                        static fn (array $row): array => Documents::adminLevel($row),
                        $this->tables->levels()
                    )
                )
            ),
            new AdminRoute(
                'POST',
                self::PATH,
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->save($request)
            ),
            new AdminRoute(
                'DELETE',
                self::PATH . '/(?P<id>[^/]+)',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->delete($request)
            ),
        ];
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function save(WP_REST_Request $request): WP_REST_Response
    {
        $body = Input::body($request);
        try {
            $existing = null;
            if (array_key_exists('_id', $body) && null !== $body['_id'] && '' !== $body['_id']) {
                $id = Input::objectId($body['_id']);
                $existing = null === $id ? null : $this->tables->level($id);
                if (null === $existing) {
                    throw Invalid::notFound('Level not found');
                }
            }
            $values = $this->values($body, null === $existing);
            $id = null === $existing ? $this->ids->generate() : (string) $existing['_id'];
            if (isset($values['minPoints'])) {
                $this->checkUnique($id, (int) $values['minPoints']);
            }
            if (null === $existing) {
                $values += ['sort_order' => $this->nextOrder(), 'perks' => '{}'];
                $this->tables->insertLevel([
                    '_id' => $id,
                    'created_at' => SqlDateTime::fromMilliseconds($this->clock->milliseconds()),
                ] + $values);
            } elseif ([] !== $values) {
                $this->tables->updateLevel($id, $values);
            }
        } catch (Invalid $invalid) {
            return $invalid->response();
        } catch (DuplicateRow) {
            // A concurrent save took the threshold between the check and the write.
            return (new Invalid('Another level has the same minPoints'))->response();
        }
        $row = $this->tables->level($id);
        if (null === $row) {
            throw new DatabaseError('The level could not be read back.');
        }
        ($this->relevel)();
        $before = $existing['avatarFrameUrl'] ?? null;
        if (is_string($before) && '' !== $before && $before !== $row['avatarFrameUrl']) {
            ($this->collect)([$before]);
        }

        return $this->json(['success' => true, 'level' => Documents::adminLevel($row)]);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function delete(WP_REST_Request $request): WP_REST_Response
    {
        $id = Input::objectId(Input::path($request, 'id'));
        $frame = null === $id ? null : ($this->tables->level($id)['avatarFrameUrl'] ?? null);
        // An unknown id answers success, as the cloud (§6.5).
        if (null !== $id && $this->tables->deleteLevel($id)) {
            ($this->relevel)();
            if (is_string($frame) && '' !== $frame) {
                ($this->collect)([$frame]);
            }
        }

        return $this->json(['success' => true]);
    }

    /**
     * The columns of the whitelisted fields the body has: `name`, `description`, `minPoints`, `avatarFrameUrl`,
     * `order`, `perks`, `translations` (the whole object: it replaces the stored one).
     *
     * @param array<string, mixed> $body
     * @param bool                 $create Whether the level is new: `name` and `minPoints` are then required.
     * @return array<string, int|string|null>
     * @throws Invalid
     */
    private function values(array $body, bool $create): array
    {
        $values = [];
        if ($create || array_key_exists('name', $body)) {
            $values['name'] = Fields::text($body['name'] ?? null, 1, 64, 'Invalid level name');
        }
        if (array_key_exists('description', $body)) {
            $values['description'] = Fields::optionalText($body['description'], 500, 'Invalid description');
        }
        if ($create || array_key_exists('minPoints', $body)) {
            $minPoints = $body['minPoints'] ?? null;
            $values['minPoints'] = Fields::integer($minPoints, 0, self::MAX_POINTS, 'Invalid minPoints');
        }
        if (array_key_exists('avatarFrameUrl', $body)) {
            $frame = $body['avatarFrameUrl'];
            if (null === $frame || '' === $frame) {
                $values['avatarFrameUrl'] = null;
            } elseif (is_string($frame) && ($this->frameExists)($frame)) {
                $values['avatarFrameUrl'] = $frame;
            } else {
                throw new Invalid('Invalid frame image');
            }
        }
        if (array_key_exists('order', $body)) {
            $values['sort_order'] = Fields::integer(
                $body['order'],
                -self::ORDER_RANGE,
                self::ORDER_RANGE,
                'Invalid order'
            );
        }
        if (array_key_exists('perks', $body)) {
            $values['perks'] = Fields::json($body['perks'], 'Invalid perks');
        }
        if (array_key_exists('translations', $body)) {
            $values['translations'] = Fields::translationsColumn(ContentTranslations::LEVEL, $body['translations']);
        }

        return $values;
    }

    /**
     * Refuses a threshold another level has (the unique key would, with a less helpful answer).
     *
     * @throws Invalid
     * @throws DatabaseError
     */
    private function checkUnique(string $id, int $minPoints): void
    {
        foreach ($this->tables->levels() as $level) {
            if ((int) $level['minPoints'] === $minPoints && (string) $level['_id'] !== $id) {
                throw new Invalid('Another level has the same minPoints');
            }
        }
    }

    /**
     * The order of a new level: after the last one (§6.5).
     *
     * @throws DatabaseError
     */
    private function nextOrder(): int
    {
        $max = -1;
        foreach ($this->tables->levels() as $level) {
            $max = max($max, (int) $level['sort_order']);
        }

        return $max + 1;
    }
}
