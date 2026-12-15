<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Admin;

use Quelora\Comments\Extensions\Gamification\ActionType;
use Quelora\Comments\Extensions\Gamification\Api\Documents;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET` and `PUT /gamification/rules` (specs/gamification.md §6.4): the 17 action types of the cloud's enum, in its
 * order, each with its stored rule or a zero placeholder, and the additive `supported` flag (only the supported types
 * earn, §3.5). A PUT upserts one rule by `actionType` from a whitelist of fields; the tick reads the rules at its next
 * run (no cache, G8).
 */
final class RulesController extends AdminController
{
    public const PATH = '/gamification/rules';

    /** Highest reward and cap (§3.5). */
    private const MAX_REWARD = 1_000_000;
    private const MAX_DAILY_LIMIT = 10_000;

    /** `qualityCheck.contentType` values (stored only). */
    private const CONTENT_TYPES = ['COMMENT', 'POST', 'NONE'];

    public function __construct(private AdminTables $tables, private ObjectIdGenerator $ids)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute('GET', self::PATH, AdminCapability::SETTINGS, fn (): WP_REST_Response => $this->list()),
            new AdminRoute(
                'PUT',
                self::PATH,
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->save($request)
            ),
        ];
    }

    /**
     * @throws DatabaseError
     */
    private function list(): WP_REST_Response
    {
        $stored = [];
        foreach ($this->tables->rules() as $row) {
            $stored[(string) $row['actionType']] = $row;
        }

        return $this->json(array_map(
            static fn (string $type): array => isset($stored[$type])
                ? Documents::rule($stored[$type])
                : Documents::missingRule($type),
            ActionType::RULE_TYPES
        ));
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function save(WP_REST_Request $request): WP_REST_Response
    {
        $body = Input::body($request);
        try {
            $type = Fields::oneOf($body['actionType'] ?? null, ActionType::RULE_TYPES, 'Invalid action type');
            $values = self::values($body);
        } catch (Invalid $invalid) {
            return $invalid->response();
        }
        $row = $this->tables->rule($type);
        if (null === $row) {
            $this->tables->insertRule(['_id' => $this->ids->generate(), 'actionType' => $type] + $values);
        } elseif ([] !== $values) {
            $this->tables->updateRule((string) $row['_id'], $values);
        }
        $row = $this->tables->rule($type);
        if (null === $row) {
            throw new DatabaseError('The rule could not be read back.');
        }

        return $this->json(['success' => true, 'rule' => Documents::rule($row)]);
    }

    /**
     * The columns of the whitelisted fields the body has.
     *
     * @param array<string, mixed> $body
     * @return array<string, int|float|bool|string>
     * @throws Invalid
     */
    private static function values(array $body): array
    {
        $values = [];
        foreach (['xpReward' => self::MAX_REWARD, 'coinReward' => self::MAX_REWARD] as $field => $max) {
            if (array_key_exists($field, $body)) {
                $values[$field] = Fields::integer($body[$field], 0, $max, 'Invalid ' . $field);
            }
        }
        if (array_key_exists('dailyLimit', $body)) {
            $limit = $body['dailyLimit'];
            $values['dailyLimit'] = Fields::integer($limit, 0, self::MAX_DAILY_LIMIT, 'Invalid dailyLimit');
        }
        if (array_key_exists('active', $body)) {
            $values['active'] = Fields::boolean($body['active'], 'Invalid active');
        }
        if (array_key_exists('reputation', $body)) {
            $values['reputation'] = Fields::number($body['reputation'], 'Invalid reputation');
        }
        if (array_key_exists('qualityCheck', $body)) {
            $check = Fields::object($body['qualityCheck'], 'Invalid qualityCheck');
            if (array_key_exists('enabled', $check)) {
                $values['qualityCheck_enabled'] = Fields::boolean($check['enabled'], 'Invalid qualityCheck');
            }
            if (array_key_exists('contentType', $check)) {
                $values['qualityCheck_contentType'] = Fields::oneOf(
                    $check['contentType'],
                    self::CONTENT_TYPES,
                    'Invalid qualityCheck'
                );
            }
            if (array_key_exists('minScore', $check)) {
                $values['qualityCheck_minScore'] = Fields::number($check['minScore'], 'Invalid qualityCheck');
            }
        }

        return $values;
    }
}
