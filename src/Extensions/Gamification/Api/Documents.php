<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Api;

use Quelora\Comments\Extensions\Gamification\ActionType;
use Quelora\Comments\Extensions\Gamification\Content\ContentTranslations as Texts;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\ApiDate;
use stdClass;

/**
 * The extension's rows as the cloud answers its documents (specs/gamification.md §5.1, §6.1): Mongo field names,
 * sub-documents nested again, `order` for `sort_order`, ISO dates, NULL fields left out where the cloud's documents
 * omit them, local columns never. The public routes answer documents without `cid` and `__v`; the admin routes add
 * the pseudo-cid `local` and `__v: 0`, as the cloud's documents and the plugin's other admin routes carry them
 * (specs/admin-api.md §0.3).
 *
 * Texts an administrator writes (names, titles, descriptions) are answered to members in their language when it has
 * a translation (specs/gamification.md §3.13): the public documents take the reader's language and carry no
 * `translations`; the admin documents carry the base texts and the additive `translations` object.
 */
final class Documents
{
    /**
     * A level (§3.4, §5.2).
     *
     * @param array<string, mixed> $row      A row of `quelora_gamification_levels`.
     * @param string|null          $language The reader's language; null for the base texts.
     * @return array<string, mixed>
     */
    public static function level(array $row, ?string $language = null): array
    {
        $level = [
            '_id' => (string) $row['_id'],
            'name' => (string) $row['name'],
        ];
        if (null !== ($row['description'] ?? null)) {
            $level['description'] = (string) $row['description'];
        }
        $level['minPoints'] = (int) $row['minPoints'];
        if (null !== ($row['avatarFrameUrl'] ?? null)) {
            $level['avatarFrameUrl'] = (string) $row['avatarFrameUrl'];
        }
        $level['order'] = (int) $row['sort_order'];
        $level['perks'] = self::object($row['perks'] ?? null);
        $level['created_at'] = ApiDate::fromSql((string) $row['created_at']);

        return Texts::localize(Texts::LEVEL, $level, self::translations(Texts::LEVEL, $row), $language);
    }

    /**
     * A level of the admin routes (§6.5), with its `translations`.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function adminLevel(array $row): array
    {
        return self::admin(self::level($row) + ['translations' => self::translationsObject(Texts::LEVEL, $row)]);
    }

    /**
     * A stored rule of the admin routes (§6.4), with the additive `supported` flag.
     *
     * @param array<string, mixed> $row A row of `quelora_gamification_rules`.
     * @return array<string, mixed>
     */
    public static function rule(array $row): array
    {
        $type = (string) $row['actionType'];

        return self::admin([
            '_id' => (string) $row['_id'],
            'actionType' => $type,
            'xpReward' => (int) $row['xpReward'],
            'coinReward' => (int) $row['coinReward'],
            'reputation' => self::number($row['reputation']),
            'qualityCheck' => [
                'enabled' => 1 === (int) $row['qualityCheck_enabled'],
                'contentType' => (string) $row['qualityCheck_contentType'],
                'minScore' => self::number($row['qualityCheck_minScore']),
            ],
            'dailyLimit' => (int) $row['dailyLimit'],
            'active' => 1 === (int) $row['active'],
            'supported' => ActionType::isSupported($type),
        ]);
    }

    /**
     * The entry of an action type without a stored rule (§6.4): nothing earned, inactive.
     *
     * @return array<string, mixed>
     */
    public static function missingRule(string $type): array
    {
        return [
            'actionType' => $type,
            'xpReward' => 0,
            'coinReward' => 0,
            'dailyLimit' => 0,
            'active' => false,
            'cid' => AdminCid::LOCAL,
            'supported' => ActionType::isSupported($type),
        ];
    }

    /**
     * A quest of the admin routes (§3.7, §6.6), with its `translations`.
     *
     * @param array<string, mixed> $row A row of `quelora_gamification_quests`.
     * @return array<string, mixed>
     */
    public static function quest(array $row): array
    {
        $quest = ['_id' => (string) $row['_id'], 'title' => (string) $row['title']];
        if (null !== $row['description']) {
            $quest['description'] = (string) $row['description'];
        }
        $quest += [
            'icon' => (string) $row['icon'],
            'frequency' => (string) $row['frequency'],
            'active' => 1 === (int) $row['active'],
        ];
        foreach (['startDate', 'endDate'] as $date) {
            if (null !== $row[$date]) {
                $quest[$date] = ApiDate::fromSql((string) $row[$date]);
            }
        }
        $criteria = [
            'actionType' => (string) $row['criteria_actionType'],
            'targetCount' => (int) $row['criteria_targetCount'],
        ];
        if (null !== $row['criteria_metadataFilter']) {
            $criteria['metadataFilter'] = self::object($row['criteria_metadataFilter']);
        }
        $rewards = ['xp' => (int) $row['rewards_xp'], 'coins' => (int) $row['rewards_coins']];
        if (null !== $row['rewards_badgeId']) {
            $rewards['badgeId'] = (string) $row['rewards_badgeId'];
        }
        $rewards['reputation'] = self::number($row['rewards_reputation']);
        if (null !== $row['rewards_reputationStrategy']) {
            $rewards['reputationStrategy'] = (string) $row['rewards_reputationStrategy'];
        }
        $rewards['qualityCheck'] = [
            'enabled' => 1 === (int) $row['rewards_qualityCheck_enabled'],
            'contentType' => (string) $row['rewards_qualityCheck_contentType'],
            'minScore' => self::number($row['rewards_qualityCheck_minScore']),
        ];

        return self::admin($quest + [
            'criteria' => $criteria,
            'rewards' => $rewards,
            'order' => (int) $row['sort_order'],
            'created_at' => ApiDate::fromSql((string) $row['created_at']),
            'translations' => self::translationsObject(Texts::QUEST, $row),
        ]);
    }

    /**
     * A ledger row of the admin ledger (§6.7), its member populated as `{_id, name, picture}`.
     *
     * @param array<string, mixed> $row    A row of `quelora_gamification_ledgers`.
     * @param array<string, mixed> $member The member's `{_id, name, picture}`.
     * @return array<string, mixed>
     */
    public static function ledgerRow(array $row, array $member): array
    {
        $document = [
            '_id' => (string) $row['_id'],
            'profile_id' => $member,
            'amount' => (int) $row['amount'],
            'xpAmount' => (int) $row['xpAmount'],
            'type' => (string) $row['type'],
            'source' => (string) $row['source'],
        ];
        if (null !== $row['reference_id']) {
            $document['reference_id'] = (string) $row['reference_id'];
        }
        if (null !== $row['description']) {
            $document['description'] = (string) $row['description'];
        }
        $document['created_at'] = ApiDate::fromSql((string) $row['created_at']);

        return self::admin($document);
    }

    /**
     * A shop item (§3.9, §5.6), as the public routes answer it.
     *
     * @param array<string, mixed> $row      A row of `quelora_gamification_shop_items`.
     * @param string|null          $language The reader's language; null for the base texts.
     * @return array<string, mixed>
     */
    public static function shopItem(array $row, ?string $language = null): array
    {
        $item = ['_id' => (string) $row['_id'], 'name' => (string) $row['name']];
        if (null !== ($row['description'] ?? null)) {
            $item['description'] = (string) $row['description'];
        }
        if (null !== ($row['icon'] ?? null)) {
            $item['icon'] = (string) $row['icon'];
        }

        $item += [
            'priceCoins' => (int) $row['priceCoins'],
            'type' => (string) $row['type'],
            'effectType' => (string) $row['effectType'],
            'metadata' => self::object($row['metadata'] ?? null),
            'category' => (string) $row['category'],
            'active' => 1 === (int) $row['active'],
            'order' => (int) $row['sort_order'],
            'created_at' => ApiDate::fromSql((string) $row['created_at']),
        ];

        return Texts::localize(Texts::ITEM, $item, self::translations(Texts::ITEM, $row), $language);
    }

    /**
     * A shop item of the admin routes (§6.11), with its `translations`.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function adminShopItem(array $row): array
    {
        return self::admin(self::shopItem($row) + ['translations' => self::translationsObject(Texts::ITEM, $row)]);
    }

    /**
     * An inventory row (§3.10, §5.7) with its item populated as `item_id` (null when the item is gone).
     *
     * @param array<string, mixed>      $row      A row of `quelora_gamification_inventories`.
     * @param array<string, mixed>|null $item     Its shop item row.
     * @param string|null               $language The reader's language; null for the base texts.
     * @return array<string, mixed>
     */
    public static function inventoryRow(array $row, ?array $item, ?string $language = null): array
    {
        $document = [
            '_id' => (string) $row['_id'],
            'profile_id' => (string) $row['profile_id'],
            'item_id' => null === $item ? null : self::shopItem($item, $language),
            'quantity' => (int) $row['quantity'],
            'isActive' => 1 === (int) $row['isActive'],
            'metadata' => self::object($row['metadata'] ?? null),
        ];
        if (null !== ($row['expiresAt'] ?? null)) {
            $document['expiresAt'] = ApiDate::fromSql((string) $row['expiresAt']);
        }
        $document['created_at'] = ApiDate::fromSql((string) $row['created_at']);

        return $document;
    }

    /**
     * A document of the admin routes: `cid` after `_id`, `__v` last.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public static function admin(array $document): array
    {
        $id = array_key_exists('_id', $document) ? ['_id' => $document['_id']] : [];

        return $id + ['cid' => AdminCid::LOCAL] + $document + ['__v' => 0];
    }

    /**
     * The stored translations of a row (its `translations` column).
     *
     * @param array<string, mixed> $row
     * @return array<string, array<string, string>>
     */
    public static function translations(string $kind, array $row): array
    {
        return Texts::read($kind, $row['translations'] ?? null);
    }

    /**
     * The stored translations of a row as the admin documents answer them (`{}` when there is none).
     *
     * @param array<string, mixed> $row
     */
    private static function translationsObject(string $kind, array $row): stdClass
    {
        return Texts::object(self::translations($kind, $row));
    }

    /**
     * A stored JSON object, as an object (`{}` for anything else).
     */
    public static function object(mixed $json): stdClass
    {
        $value = is_string($json) ? json_decode($json) : null;

        return $value instanceof stdClass ? $value : new stdClass();
    }

    /**
     * A stored `double` as JSON numbers come out of the cloud: whole values as integers.
     */
    private static function number(mixed $value): int|float
    {
        $number = (float) $value;

        return floor($number) === $number && abs($number) < 1e15 ? (int) $number : $number;
    }
}
