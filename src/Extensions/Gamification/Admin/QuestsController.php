<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Admin;

use Quelora\Comments\Extensions\Gamification\ActionType;
use Quelora\Comments\Extensions\Gamification\Api\Documents;
use Quelora\Comments\Extensions\Gamification\Content\ContentTranslations;
use Quelora\Comments\Extensions\Gamification\Quests\Quest;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Quests (specs/gamification.md §6.6): `GET /gamification/quests` (active ones first, then by order), `POST` to create
 * one, `PUT /gamification/quests/{id}` to change the fields given (a given `criteria` or `rewards` replaces the stored
 * one, as the dashboard sends them whole), `DELETE /gamification/quests/{id}`, which also deletes the progress rows
 * nobody claimed (claimed ones stay as history).
 *
 * Claims and the tick read the quest as stored at that moment, so a changed `criteria.targetCount` applies to the
 * next claim and the next count at once (G12); dates bound counting and claiming (§4.7).
 */
final class QuestsController extends AdminController
{
    public const PATH = '/gamification/quests';

    /** The texts of §6.6. */
    public const NOT_FOUND = 'Quest not found';

    private const FREQUENCIES = [Quest::DAILY, Quest::WEEKLY, Quest::ONETIME, Quest::INFINITE];

    private const REPUTATION_STRATEGIES = ['ALWAYS', 'DIMINISHING', 'ONCE_PER_PERIOD', 'ONE_TIME_ONLY'];

    private const CONTENT_TYPES = ['COMMENT', 'POST', 'NONE'];

    /** A Material Symbols ligature name (§3.7). */
    private const ICON = '/^[a-z0-9_]{1,40}$/D';

    private const MAX_TARGET = 10_000;
    private const MAX_REWARD = 1_000_000;
    private const ORDER_RANGE = 1_000_000;

    public function __construct(private AdminTables $tables, private ObjectIdGenerator $ids, private Clock $clock)
    {
    }

    /**
     * The action types a quest can count (§3.7): the supported rule types but the streak bonus, and bookmarks.
     *
     * @return list<string>
     */
    public static function actionTypes(): array
    {
        $types = [];
        foreach (ActionType::SUPPORTED as $type) {
            // The streak bonus is a claim, not an event: no quest counts it.
            if (ActionType::STREAK_BONUS !== $type) {
                $types[] = $type;
            }
        }
        $types[] = ActionType::POST_BOOKMARKED;

        return $types;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        $item = self::PATH . '/(?P<id>[^/]+)';

        return [
            new AdminRoute(
                'GET',
                self::PATH,
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->json(array_map(
                    static fn (array $row): array => Documents::quest($row),
                    $this->tables->quests()
                ))
            ),
            new AdminRoute(
                'POST',
                self::PATH,
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->create($request)
            ),
            new AdminRoute(
                'PUT',
                $item,
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->update($request)
            ),
            new AdminRoute(
                'DELETE',
                $item,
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
    private function create(WP_REST_Request $request): WP_REST_Response
    {
        try {
            $values = self::values(Input::body($request), null);
        } catch (Invalid $invalid) {
            return $invalid->response();
        }
        $id = $this->ids->generate();
        $this->tables->insertQuest([
            '_id' => $id,
            'created_at' => SqlDateTime::fromMilliseconds($this->clock->milliseconds()),
        ] + $values);

        return $this->json(['success' => true, 'quest' => Documents::quest($this->read($id))], 201);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function update(WP_REST_Request $request): WP_REST_Response
    {
        try {
            $id = Input::objectId(Input::path($request, 'id'));
            $stored = null === $id ? null : $this->tables->quest($id);
            if (null === $id || null === $stored) {
                throw Invalid::notFound(self::NOT_FOUND);
            }
            $values = self::values(Input::body($request), $stored);
        } catch (Invalid $invalid) {
            return $invalid->response();
        }
        if ([] !== $values) {
            $this->tables->updateQuest($id, $values);
        }

        return $this->json(['success' => true, 'quest' => Documents::quest($this->read($id))]);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function delete(WP_REST_Request $request): WP_REST_Response
    {
        $id = Input::objectId(Input::path($request, 'id'));
        if (null !== $id) {
            $this->tables->deleteQuest($id);
        }

        return $this->json(['success' => true, 'message' => 'Quest deleted']);
    }

    /**
     * A quest read back after a write.
     *
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    private function read(string $id): array
    {
        return $this->tables->quest($id) ?? throw new DatabaseError('The quest could not be read back.');
    }

    /**
     * The columns of the whitelisted fields the body has. On create (`$stored` null) `title` and
     * `criteria.actionType` are required and the rest takes the defaults of §3.7.
     *
     * @param array<string, mixed>      $body
     * @param array<string, mixed>|null $stored The quest being changed; null on create.
     * @return array<string, int|float|bool|string|null>
     * @throws Invalid
     */
    private static function values(array $body, ?array $stored): array
    {
        $create = null === $stored;
        $values = [];
        if ($create || array_key_exists('title', $body)) {
            $values['title'] = Fields::text($body['title'] ?? null, 1, 100, 'Invalid title');
        }
        if (array_key_exists('description', $body)) {
            $values['description'] = Fields::optionalText($body['description'], 500, 'Invalid description');
        }
        if (array_key_exists('icon', $body)) {
            $icon = $body['icon'];
            if (null === $icon || '' === $icon) {
                $icon = 'star';
            }
            if (!is_string($icon) || 1 !== preg_match(self::ICON, $icon)) {
                throw new Invalid('Invalid icon');
            }
            $values['icon'] = $icon;
        }
        if (array_key_exists('frequency', $body)) {
            $values['frequency'] = Fields::oneOf($body['frequency'], self::FREQUENCIES, 'Invalid frequency');
        }
        if (array_key_exists('active', $body)) {
            $values['active'] = Fields::boolean($body['active'], 'Invalid active');
        }
        foreach (['startDate', 'endDate'] as $date) {
            if (array_key_exists($date, $body)) {
                $values[$date] = Fields::date($body[$date], 'Invalid ' . $date);
            }
        }
        $start = array_key_exists('startDate', $values) ? $values['startDate'] : ($stored['startDate'] ?? null);
        $end = array_key_exists('endDate', $values) ? $values['endDate'] : ($stored['endDate'] ?? null);
        if (
            null !== $start && null !== $end
            && SqlDateTime::toMilliseconds((string) $start) >= SqlDateTime::toMilliseconds((string) $end)
        ) {
            throw new Invalid('startDate must be before endDate');
        }
        if ($create || array_key_exists('criteria', $body)) {
            $values += self::criteria($body['criteria'] ?? null);
        }
        if (array_key_exists('rewards', $body)) {
            $values += self::rewards($body['rewards']);
        }
        if (array_key_exists('order', $body)) {
            $values['sort_order'] = Fields::integer(
                $body['order'],
                -self::ORDER_RANGE,
                self::ORDER_RANGE,
                'Invalid order'
            );
        }
        if (array_key_exists('translations', $body)) {
            // The whole object: it replaces the stored one (§3.13).
            $values['translations'] = Fields::translationsColumn(ContentTranslations::QUEST, $body['translations']);
        }

        return $values;
    }

    /**
     * The `criteria` sub-document, whole: what the body leaves out takes its default.
     *
     * @return array<string, int|string|null>
     * @throws Invalid
     */
    private static function criteria(mixed $value): array
    {
        $criteria = Fields::object($value ?? [], 'Invalid criteria');

        return [
            'criteria_actionType' => Fields::oneOf(
                $criteria['actionType'] ?? null,
                self::actionTypes(),
                'Invalid criteria.actionType'
            ),
            'criteria_targetCount' => array_key_exists('targetCount', $criteria)
                ? Fields::integer($criteria['targetCount'], 1, self::MAX_TARGET, 'Invalid criteria.targetCount')
                : 1,
            'criteria_metadataFilter' => array_key_exists('metadataFilter', $criteria)
                && null !== $criteria['metadataFilter']
                ? Fields::json($criteria['metadataFilter'], 'Invalid criteria.metadataFilter')
                : null,
        ];
    }

    /**
     * The `rewards` sub-document, whole: what the body leaves out takes its default. `badgeId` names a model that
     * does not exist and is never taken from a body.
     *
     * @return array<string, int|float|bool|string|null>
     * @throws Invalid
     */
    private static function rewards(mixed $value): array
    {
        $rewards = Fields::object($value ?? [], 'Invalid rewards');
        $values = [];
        foreach (['xp' => 'rewards_xp', 'coins' => 'rewards_coins'] as $field => $column) {
            $values[$column] = array_key_exists($field, $rewards)
                ? Fields::integer($rewards[$field], 0, self::MAX_REWARD, 'Invalid rewards.' . $field)
                : 0;
        }
        $values['rewards_reputation'] = array_key_exists('reputation', $rewards)
            ? Fields::number($rewards['reputation'], 'Invalid rewards.reputation')
            : 0.0;
        $strategy = $rewards['reputationStrategy'] ?? null;
        $values['rewards_reputationStrategy'] = null === $strategy || '' === $strategy
            ? null
            : Fields::oneOf($strategy, self::REPUTATION_STRATEGIES, 'Invalid rewards.reputationStrategy');
        $check = array_key_exists('qualityCheck', $rewards)
            ? Fields::object($rewards['qualityCheck'] ?? [], 'Invalid rewards.qualityCheck')
            : [];
        $values['rewards_qualityCheck_enabled'] = array_key_exists('enabled', $check)
            ? Fields::boolean($check['enabled'], 'Invalid rewards.qualityCheck')
            : false;
        $values['rewards_qualityCheck_contentType'] = array_key_exists('contentType', $check)
            ? Fields::oneOf($check['contentType'], self::CONTENT_TYPES, 'Invalid rewards.qualityCheck')
            : 'NONE';
        $values['rewards_qualityCheck_minScore'] = array_key_exists('minScore', $check)
            ? Fields::number($check['minScore'], 'Invalid rewards.qualityCheck')
            : 0.1;

        return $values;
    }
}
