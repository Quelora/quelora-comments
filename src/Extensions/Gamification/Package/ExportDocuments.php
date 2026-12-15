<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Package;

use JsonException;
use Quelora\Comments\Cloud\Export\Documents\Row;
use Quelora\Comments\Cloud\Export\ExtendedJson as Json;
use Quelora\Comments\Extensions\Gamification\Content\ContentTranslations;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use stdClass;

/**
 * The gamification documents of a migration package, as the cloud's models store them (specs/gamification.md §3,
 * §10.2, §10.3): one method per collection, from a row of its table. Columns that are the site's own (`event_id`,
 * `subject_key`, `reverses_id`, `monthly_period`) are not exported; image paths take the cloud's form
 * (`/assets/gamification/<cid>/<file>`); a NULL column of a field without a default is left out, as data-model.md
 * §1.4 does for the core's collections.
 */
final class ExportDocuments
{
    /** The collections read from a table, in the package's order, with their tables (the settings come first). */
    public const TABLES = [
        'gamificationprofiles' => GamificationTables::PROFILES,
        'gamificationlevels' => GamificationTables::LEVELS,
        'gamificationrules' => GamificationTables::RULES,
        'gamificationledgers' => GamificationTables::LEDGERS,
        'gamificationquests' => GamificationTables::QUESTS,
        'gamificationquestprogresses' => GamificationTables::QUEST_PROGRESSES,
        'gamificationshopitems' => GamificationTables::SHOP_ITEMS,
        'gamificationinventories' => GamificationTables::INVENTORIES,
    ];

    /**
     * @param string $cid   The site's client id, for the cloud's image paths.
     * @param string $month The site's current month (`YYYY-MM`): monthly points of another month are 0.
     */
    public function __construct(private string $cid, private string $month)
    {
    }

    /**
     * The document of a row of one of the TABLES collections.
     *
     * @param array<string, string|null> $row
     * @return array<string, mixed>
     * @throws JsonException
     */
    public function document(string $collection, array $row): array
    {
        return match ($collection) {
            'gamificationprofiles' => $this->profile($row),
            'gamificationlevels' => $this->level($row),
            'gamificationrules' => self::rule($row),
            'gamificationledgers' => self::ledger($row),
            'gamificationquests' => self::quest($row),
            'gamificationquestprogresses' => self::progress($row),
            'gamificationshopitems' => $this->shopItem($row),
            default => $this->inventory($row),
        };
    }

    /**
     * `gamificationconfigs`: the site's settings, without the local `effects`, and the extension's switch.
     *
     * @param array<string, mixed> $config The option (GamificationConfig::read()).
     * @return array<string, mixed>
     */
    public static function config(array $config, bool $enabled): array
    {
        $currency = is_array($config['currency'] ?? null) ? $config['currency'] : [];

        return [
            '_id' => Json::oid((string) ($config['_id'] ?? '')),
            'enabled' => $enabled,
            'currency' => self::withTranslations(ContentTranslations::CURRENCY, [
                'name' => (string) ($currency['name'] ?? ''),
                'singularName' => (string) ($currency['singularName'] ?? ''),
                'symbol' => (string) ($currency['symbol'] ?? ''),
            ], $currency['translations'] ?? null),
            'resetStrategy' => (string) ($config['resetStrategy'] ?? 'NEVER'),
            'updated_at' => Json::date((string) ($config['updated_at'] ?? '1970-01-01 00:00:00.000')),
        ];
    }

    /**
     * `gamificationprofiles`: the last action's day as the cloud's engine writes it (`YYYYMMDD`), the monthly points
     * of the current month only, no `dailyStats` (the cloud's engine recreates it).
     *
     * @param array<string, string|null> $row
     * @return array<string, mixed>
     * @throws JsonException
     */
    public function profile(array $row): array
    {
        $monthly = Row::text($row, 'monthly_period') === $this->month ? Row::text($row, 'monthlyPoints') : 0;
        $document = [
            '_id' => Json::oid(Row::text($row, '_id')),
            'profile_id' => Json::oid(Row::text($row, 'profile_id')),
            'walletBalance' => Json::number(Row::text($row, 'walletBalance')),
            'lifetimePoints' => Json::number(Row::text($row, 'lifetimePoints')),
            'monthlyPoints' => Json::number($monthly),
        ];
        Row::unlessNull($document, 'currentLevel', Json::oidOrNull(Row::nullable($row, 'currentLevel')));
        $lastAction = Row::nullable($row, 'streaks_lastActionDate');
        $streaks = [
            'current' => Json::number(Row::text($row, 'streaks_current')),
            'longest' => Json::number(Row::text($row, 'streaks_longest')),
        ];
        Row::unlessNull($streaks, 'lastActionDate', null === $lastAction ? null : str_replace('-', '', $lastAction));

        return $document + [
            'equippedFrame' => [
                'assetUrl' => AssetPaths::toCloud(Row::nullable($row, 'equippedFrame_assetUrl'), $this->cid),
                'shape' => Row::text($row, 'equippedFrame_shape'),
            ],
            'streaks' => $streaks + [
                'lastClaimDate' => Row::nullable($row, 'streaks_lastClaimDate'),
                'freezeInventory' => Json::number(Row::text($row, 'streaks_freezeInventory')),
            ],
            'milestones' => Json::column(Row::nullable($row, 'milestones')) ?? new stdClass(),
            'updated_at' => Json::date(Row::text($row, 'updated_at')),
        ];
    }

    /**
     * `gamificationlevels`.
     *
     * @param array<string, string|null> $row
     * @return array<string, mixed>
     * @throws JsonException
     */
    public function level(array $row): array
    {
        $document = [
            '_id' => Json::oid(Row::text($row, '_id')),
            'name' => Row::text($row, 'name'),
        ];
        Row::unlessNull($document, 'description', Row::nullable($row, 'description'));
        $document['minPoints'] = Json::number(Row::text($row, 'minPoints'));
        Row::unlessNull(
            $document,
            'avatarFrameUrl',
            AssetPaths::toCloud(Row::nullable($row, 'avatarFrameUrl'), $this->cid)
        );

        return self::withTranslations(ContentTranslations::LEVEL, $document + [
            'order' => Json::number(Row::text($row, 'sort_order')),
            'perks' => Json::column(Row::text($row, 'perks')),
            'created_at' => Json::date(Row::text($row, 'created_at')),
        ], $row['translations'] ?? null);
    }

    /**
     * `gamificationrules`.
     *
     * @param array<string, string|null> $row
     * @return array<string, mixed>
     */
    public static function rule(array $row): array
    {
        return [
            '_id' => Json::oid(Row::text($row, '_id')),
            'actionType' => Row::text($row, 'actionType'),
            'xpReward' => Json::number(Row::text($row, 'xpReward')),
            'coinReward' => Json::number(Row::text($row, 'coinReward')),
            'reputation' => Json::number(Row::text($row, 'reputation')),
            'qualityCheck' => [
                'enabled' => Json::bool(Row::text($row, 'qualityCheck_enabled')),
                'contentType' => Row::text($row, 'qualityCheck_contentType'),
                'minScore' => Json::number(Row::text($row, 'qualityCheck_minScore')),
            ],
            'dailyLimit' => Json::number(Row::text($row, 'dailyLimit')),
            'active' => Json::bool(Row::text($row, 'active')),
        ];
    }

    /**
     * `gamificationledgers`.
     *
     * @param array<string, string|null> $row
     * @return array<string, mixed>
     */
    public static function ledger(array $row): array
    {
        $document = [
            '_id' => Json::oid(Row::text($row, '_id')),
            'profile_id' => Json::oid(Row::text($row, 'profile_id')),
            'amount' => Json::number(Row::text($row, 'amount')),
            'xpAmount' => Json::number(Row::text($row, 'xpAmount')),
            'type' => Row::text($row, 'type'),
            'source' => Row::text($row, 'source'),
        ];
        Row::unlessNull($document, 'reference_id', Json::oidOrNull(Row::nullable($row, 'reference_id')));
        Row::unlessNull($document, 'description', Row::nullable($row, 'description'));
        $document['created_at'] = Json::date(Row::text($row, 'created_at'));

        return $document;
    }

    /**
     * `gamificationquests`.
     *
     * @param array<string, string|null> $row
     * @return array<string, mixed>
     * @throws JsonException
     */
    public static function quest(array $row): array
    {
        $document = [
            '_id' => Json::oid(Row::text($row, '_id')),
            'title' => Row::text($row, 'title'),
        ];
        Row::unlessNull($document, 'description', Row::nullable($row, 'description'));
        $document += [
            'icon' => Row::text($row, 'icon'),
            'frequency' => Row::text($row, 'frequency'),
            'active' => Json::bool(Row::text($row, 'active')),
        ];
        Row::unlessNull($document, 'startDate', Json::dateOrNull(Row::nullable($row, 'startDate')));
        Row::unlessNull($document, 'endDate', Json::dateOrNull(Row::nullable($row, 'endDate')));
        $criteria = [
            'actionType' => Row::text($row, 'criteria_actionType'),
            'targetCount' => Json::number(Row::text($row, 'criteria_targetCount')),
        ];
        Row::unlessNull($criteria, 'metadataFilter', Json::column(Row::nullable($row, 'criteria_metadataFilter')));
        $rewards = [
            'xp' => Json::number(Row::text($row, 'rewards_xp')),
            'coins' => Json::number(Row::text($row, 'rewards_coins')),
        ];
        Row::unlessNull($rewards, 'badgeId', Json::oidOrNull(Row::nullable($row, 'rewards_badgeId')));
        $rewards['reputation'] = Json::number(Row::text($row, 'rewards_reputation'));
        Row::unlessNull($rewards, 'reputationStrategy', Row::nullable($row, 'rewards_reputationStrategy'));
        $rewards['qualityCheck'] = [
            'enabled' => Json::bool(Row::text($row, 'rewards_qualityCheck_enabled')),
            'contentType' => Row::text($row, 'rewards_qualityCheck_contentType'),
            'minScore' => Json::number(Row::text($row, 'rewards_qualityCheck_minScore')),
        ];

        return self::withTranslations(ContentTranslations::QUEST, $document + [
            'criteria' => $criteria,
            'rewards' => $rewards,
            'order' => Json::number(Row::text($row, 'sort_order')),
            'created_at' => Json::date(Row::text($row, 'created_at')),
        ], $row['translations'] ?? null);
    }

    /**
     * `gamificationquestprogresses`.
     *
     * @param array<string, string|null> $row
     * @return array<string, mixed>
     */
    public static function progress(array $row): array
    {
        $document = [
            '_id' => Json::oid(Row::text($row, '_id')),
            'profile_id' => Json::oid(Row::text($row, 'profile_id')),
            'quest_id' => Json::oid(Row::text($row, 'quest_id')),
            'periodId' => Row::text($row, 'periodId'),
            'currentCount' => Json::number(Row::text($row, 'currentCount')),
            'targetCount' => Json::number(Row::text($row, 'targetCount')),
            'status' => Row::text($row, 'status'),
            'isClaimed' => Json::bool(Row::text($row, 'isClaimed')),
        ];
        Row::unlessNull($document, 'claimedAt', Json::dateOrNull(Row::nullable($row, 'claimedAt')));
        $document['updated_at'] = Json::date(Row::text($row, 'updated_at'));

        return $document;
    }

    /**
     * `gamificationshopitems`.
     *
     * @param array<string, string|null> $row
     * @return array<string, mixed>
     * @throws JsonException
     */
    public function shopItem(array $row): array
    {
        $document = [
            '_id' => Json::oid(Row::text($row, '_id')),
            'name' => Row::text($row, 'name'),
        ];
        Row::unlessNull($document, 'description', Row::nullable($row, 'description'));
        Row::unlessNull($document, 'icon', Row::nullable($row, 'icon'));

        return self::withTranslations(ContentTranslations::ITEM, $document + [
            'priceCoins' => Json::number(Row::text($row, 'priceCoins')),
            'type' => Row::text($row, 'type'),
            'effectType' => Row::text($row, 'effectType'),
            'metadata' => $this->metadata(Row::text($row, 'metadata')),
            'category' => Row::text($row, 'category'),
            'active' => Json::bool(Row::text($row, 'active')),
            'order' => Json::number(Row::text($row, 'sort_order')),
            'created_at' => Json::date(Row::text($row, 'created_at')),
        ], $row['translations'] ?? null);
    }

    /**
     * `gamificationinventories`.
     *
     * @param array<string, string|null> $row
     * @return array<string, mixed>
     * @throws JsonException
     */
    public function inventory(array $row): array
    {
        $document = [
            '_id' => Json::oid(Row::text($row, '_id')),
            'profile_id' => Json::oid(Row::text($row, 'profile_id')),
            'item_id' => Json::oid(Row::text($row, 'item_id')),
            'quantity' => Json::number(Row::text($row, 'quantity')),
            'isActive' => Json::bool(Row::text($row, 'isActive')),
            'metadata' => $this->metadata(Row::text($row, 'metadata')),
        ];
        Row::unlessNull($document, 'expiresAt', Json::dateOrNull(Row::nullable($row, 'expiresAt')));
        $document['created_at'] = Json::date(Row::text($row, 'created_at'));

        return $document;
    }

    /**
     * A `metadata` column with its image paths in the cloud's form; `{}` when it holds no object.
     *
     * @throws JsonException
     */
    private function metadata(string $json): mixed
    {
        $value = Json::column($json);
        if (!$value instanceof stdClass) {
            return new stdClass();
        }
        $cid = $this->cid;

        return AssetPaths::walk($value, static fn (string $text): string => (string) AssetPaths::toCloud($text, $cid));
    }

    /**
     * A document with its `translations` last (specs/gamification.md §3.13, §10.2), when it has any: an additive
     * field the cloud does not read, so a document without translations is the cloud's shape exactly.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    private static function withTranslations(string $kind, array $document, mixed $stored): array
    {
        $translations = ContentTranslations::read($kind, $stored);
        if ([] !== $translations) {
            $document['translations'] = ContentTranslations::object($translations);
        }

        return $document;
    }
}
