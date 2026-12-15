<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Package;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages for JSON and logs, not HTML.

use Closure;
use Quelora\Comments\Cloud\Import\ImportJson as J;
use Quelora\Comments\Cloud\Import\SkippedDocument;
use Quelora\Comments\Extensions\Gamification\ActionType;
use Quelora\Comments\Extensions\Gamification\Assets\AssetFolder;
use Quelora\Comments\Extensions\Gamification\Content\ContentTranslations;
use Quelora\Comments\Extensions\Gamification\Shop\ItemEffect;

/**
 * The rows of the gamification documents of a package from Quelora Cloud (specs/gamification.md §3, §10.3): one
 * method per collection, each throwing SkippedDocument (the field and why) for a document the tables cannot hold.
 * Whole numbers of the cloud's JavaScript numbers are rounded half away from zero (§3.1); dates of a profile's streak
 * are read as the cloud's engine writes them (`YYYYMMDD`) or as the site does (`YYYY-MM-DD`); image paths are
 * rewritten by the given function (AssetPaths). Columns that are the site's own (`event_id`, `subject_key`,
 * `reverses_id`) are not written, so a reversal never cancels an imported row.
 *
 * @phpstan-type Row array<string, string|int|float|null>
 */
final class ImportRows
{
    /** The largest value of a signed `bigint(20)`. */
    private const INT64 = 9_223_372_036_854_775_807;

    /** @var Closure(string): string */
    private Closure $path;

    /**
     * @param string                  $now  `datetime(3)` UTC, for a date the document lacks.
     * @param Closure(string): string $path An image path of the package → the site's.
     * @param string                  $month The site's current month (`YYYY-MM`): the monthly points' period.
     */
    public function __construct(private string $now, Closure $path, private string $month)
    {
        $this->path = $path;
    }

    /**
     * `gamificationlevels` (§3.4).
     *
     * @param array<string, mixed> $d
     * @return Row
     * @throws SkippedDocument
     */
    public function level(array $d): array
    {
        $frame = J::textOrNull($d['avatarFrameUrl'] ?? null, 'avatarFrameUrl', 255);

        return [
            '_id' => J::oid($d['_id'] ?? null, '_id'),
            'name' => J::text($d['name'] ?? null, 'name', 64),
            'description' => J::textOrNull($d['description'] ?? null, 'description', 500),
            'minPoints' => self::int64($d['minPoints'] ?? null, 'minPoints', null),
            'avatarFrameUrl' => self::localImage(null === $frame || '' === $frame ? null : ($this->path)($frame)),
            'sort_order' => self::int32($d['order'] ?? null, 'order', 0),
            'perks' => self::json($d['perks'] ?? null),
            'created_at' => J::dateOr($d['created_at'] ?? null, 'created_at', $this->now),
            'translations' => self::translations(ContentTranslations::LEVEL, $d),
        ];
    }

    /**
     * `gamificationrules` (§3.5).
     *
     * @param array<string, mixed> $d
     * @return Row
     * @throws SkippedDocument
     */
    public static function rule(array $d): array
    {
        $check = is_array($d['qualityCheck'] ?? null) ? $d['qualityCheck'] : [];

        return [
            '_id' => J::oid($d['_id'] ?? null, '_id'),
            'actionType' => J::enum($d['actionType'] ?? null, 'actionType', ActionType::RULE_TYPES),
            'xpReward' => self::int32($d['xpReward'] ?? null, 'xpReward', 0),
            'coinReward' => self::int32($d['coinReward'] ?? null, 'coinReward', 0),
            'reputation' => J::double($d['reputation'] ?? null, 'reputation'),
            'qualityCheck_enabled' => (int) J::bool($check['enabled'] ?? null, 'qualityCheck.enabled', false),
            'qualityCheck_contentType' => J::enum(
                $check['contentType'] ?? null,
                'qualityCheck.contentType',
                ['COMMENT', 'POST', 'NONE'],
                'NONE'
            ),
            'qualityCheck_minScore' => J::double($check['minScore'] ?? null, 'qualityCheck.minScore', 0.1),
            'dailyLimit' => self::int32($d['dailyLimit'] ?? null, 'dailyLimit', 0),
            'active' => (int) J::bool($d['active'] ?? null, 'active', true),
        ];
    }

    /**
     * `gamificationquests` (§3.7).
     *
     * @param array<string, mixed> $d
     * @return Row
     * @throws SkippedDocument
     */
    public function quest(array $d): array
    {
        $criteria = is_array($d['criteria'] ?? null) ? $d['criteria'] : [];
        $rewards = is_array($d['rewards'] ?? null) ? $d['rewards'] : [];
        $check = is_array($rewards['qualityCheck'] ?? null) ? $rewards['qualityCheck'] : [];
        $icon = $d['icon'] ?? null;
        $strategy = $rewards['reputationStrategy'] ?? null;
        $filter = $criteria['metadataFilter'] ?? null;

        return [
            '_id' => J::oid($d['_id'] ?? null, '_id'),
            'title' => J::text($d['title'] ?? null, 'title', 100),
            'description' => J::textOrNull($d['description'] ?? null, 'description', 500),
            // A Material Symbols name the widget renders as text; another value shows the default.
            'icon' => is_string($icon) && 1 === preg_match('/^[a-z0-9_]{1,40}$/D', $icon) ? $icon : 'star',
            'frequency' => J::enum(
                $d['frequency'] ?? null,
                'frequency',
                ['DAILY', 'WEEKLY', 'ONETIME', 'INFINITE'],
                'DAILY'
            ),
            'active' => (int) J::bool($d['active'] ?? null, 'active', true),
            'startDate' => J::dateOrNull($d['startDate'] ?? null, 'startDate'),
            'endDate' => J::dateOrNull($d['endDate'] ?? null, 'endDate'),
            'criteria_actionType' => self::code($criteria['actionType'] ?? null, 'criteria.actionType', 20),
            'criteria_targetCount' => max(1, self::int32($criteria['targetCount'] ?? null, 'criteria.targetCount', 1)),
            'criteria_metadataFilter' => null === $filter ? null : self::json($filter),
            'rewards_xp' => self::int64($rewards['xp'] ?? null, 'rewards.xp', 0),
            'rewards_coins' => self::int64($rewards['coins'] ?? null, 'rewards.coins', 0),
            'rewards_badgeId' => J::oidOrNull($rewards['badgeId'] ?? null, 'rewards.badgeId'),
            'rewards_reputation' => J::double($rewards['reputation'] ?? null, 'rewards.reputation'),
            'rewards_reputationStrategy' => null === $strategy ? null : J::enum(
                $strategy,
                'rewards.reputationStrategy',
                ['ALWAYS', 'DIMINISHING', 'ONCE_PER_PERIOD', 'ONE_TIME_ONLY']
            ),
            'rewards_qualityCheck_enabled' => (int) J::bool(
                $check['enabled'] ?? null,
                'rewards.qualityCheck.enabled',
                false
            ),
            'rewards_qualityCheck_contentType' => J::enum(
                $check['contentType'] ?? null,
                'rewards.qualityCheck.contentType',
                ['COMMENT', 'POST', 'NONE'],
                'NONE'
            ),
            'rewards_qualityCheck_minScore' => J::double(
                $check['minScore'] ?? null,
                'rewards.qualityCheck.minScore',
                0.1
            ),
            'sort_order' => self::int32($d['order'] ?? null, 'order', 0),
            'created_at' => J::dateOr($d['created_at'] ?? null, 'created_at', $this->now),
            'translations' => self::translations(ContentTranslations::QUEST, $d),
        ];
    }

    /**
     * `gamificationshopitems` (§3.9): an item of an effect the site does not run (`POST_BOOST`, `GHOST_MODE`) is
     * stored inactive.
     *
     * @param array<string, mixed> $d
     * @return Row
     * @throws SkippedDocument
     */
    public function shopItem(array $d): array
    {
        $effect = J::enum($d['effectType'] ?? null, 'effectType', ItemEffect::ALL);
        $active = J::bool($d['active'] ?? null, 'active', true) && in_array($effect, ItemEffect::SUPPORTED, true);

        return [
            '_id' => J::oid($d['_id'] ?? null, '_id'),
            'name' => J::text($d['name'] ?? null, 'name', 191),
            'description' => J::textOrNull($d['description'] ?? null, 'description', 1000),
            'icon' => J::textOrNull($d['icon'] ?? null, 'icon', 16),
            'priceCoins' => max(0, self::int64($d['priceCoins'] ?? null, 'priceCoins', null)),
            'type' => J::enum($d['type'] ?? null, 'type', ItemEffect::TYPES),
            'effectType' => $effect,
            'metadata' => $this->metadata($d['metadata'] ?? null),
            'category' => J::enum($d['category'] ?? null, 'category', ItemEffect::CATEGORIES, 'UTILITY'),
            'active' => (int) $active,
            'sort_order' => self::int32($d['order'] ?? null, 'order', 0),
            'created_at' => J::dateOr($d['created_at'] ?? null, 'created_at', $this->now),
            'translations' => self::translations(ContentTranslations::ITEM, $d),
        ];
    }

    /**
     * `gamificationprofiles` (§3.3, §10.3): the level, the frame and the monthly points are recomputed once the ledger
     * is in (PackageImport); the period is the current month.
     *
     * @param array<string, mixed> $d
     * @return Row
     * @throws SkippedDocument
     */
    public function profile(array $d): array
    {
        $frame = is_array($d['equippedFrame'] ?? null) ? $d['equippedFrame'] : [];
        $streaks = is_array($d['streaks'] ?? null) ? $d['streaks'] : [];
        $milestones = $d['milestones'] ?? null;

        return [
            '_id' => J::oid($d['_id'] ?? null, '_id'),
            'profile_id' => J::oid($d['profile_id'] ?? null, 'profile_id'),
            'walletBalance' => self::int64($d['walletBalance'] ?? null, 'walletBalance', 0),
            'lifetimePoints' => self::int64($d['lifetimePoints'] ?? null, 'lifetimePoints', 0),
            'monthlyPoints' => max(0, self::int64($d['monthlyPoints'] ?? null, 'monthlyPoints', 0)),
            'monthly_period' => $this->month,
            'currentLevel' => J::oidOrNull($d['currentLevel'] ?? null, 'currentLevel'),
            'equippedFrame_assetUrl' => null,
            'equippedFrame_shape' => 'SQUARED' === ($frame['shape'] ?? null) ? 'SQUARED' : 'CIRCULAR',
            'streaks_current' => self::int32($streaks['current'] ?? null, 'streaks.current', 0),
            'streaks_longest' => self::int32($streaks['longest'] ?? null, 'streaks.longest', 0),
            'streaks_lastActionDate' => self::day($streaks['lastActionDate'] ?? null, 'streaks.lastActionDate'),
            'streaks_lastClaimDate' => self::day($streaks['lastClaimDate'] ?? null, 'streaks.lastClaimDate'),
            'streaks_freezeInventory' => self::int32($streaks['freezeInventory'] ?? null, 'streaks.freezeInventory', 0),
            'milestones' => null === $milestones ? null : self::json($milestones),
            'updated_at' => J::dateOr($d['updated_at'] ?? null, 'updated_at', $this->now),
        ];
    }

    /**
     * `gamificationinventories` (§3.10).
     *
     * @param array<string, mixed> $d
     * @return Row
     * @throws SkippedDocument
     */
    public function inventory(array $d): array
    {
        return [
            '_id' => J::oid($d['_id'] ?? null, '_id'),
            'profile_id' => J::oid($d['profile_id'] ?? null, 'profile_id'),
            'item_id' => J::oid($d['item_id'] ?? null, 'item_id'),
            'quantity' => self::int32($d['quantity'] ?? null, 'quantity', 1),
            'isActive' => (int) J::bool($d['isActive'] ?? null, 'isActive', false),
            'metadata' => $this->metadata($d['metadata'] ?? null),
            'expiresAt' => J::dateOrNull($d['expiresAt'] ?? null, 'expiresAt'),
            'created_at' => J::dateOr($d['created_at'] ?? null, 'created_at', $this->now),
        ];
    }

    /**
     * `gamificationquestprogresses` (§3.8).
     *
     * @param array<string, mixed> $d
     * @return Row
     * @throws SkippedDocument
     */
    public function progress(array $d): array
    {
        return [
            '_id' => J::oid($d['_id'] ?? null, '_id'),
            'profile_id' => J::oid($d['profile_id'] ?? null, 'profile_id'),
            'quest_id' => J::oid($d['quest_id'] ?? null, 'quest_id'),
            'periodId' => self::code($d['periodId'] ?? null, 'periodId', 16, '/^[A-Za-z0-9-]{1,16}$/D'),
            'currentCount' => max(0, self::int32($d['currentCount'] ?? null, 'currentCount', 0)),
            'targetCount' => max(1, self::int32($d['targetCount'] ?? null, 'targetCount', null)),
            'status' => J::enum($d['status'] ?? null, 'status', ['IN_PROGRESS', 'COMPLETED'], 'IN_PROGRESS'),
            'isClaimed' => (int) J::bool($d['isClaimed'] ?? null, 'isClaimed', false),
            'claimedAt' => J::dateOrNull($d['claimedAt'] ?? null, 'claimedAt'),
            'updated_at' => J::dateOr($d['updated_at'] ?? null, 'updated_at', $this->now),
        ];
    }

    /**
     * `gamificationledgers` (§3.6): every ledger type and source of the cloud is kept as it is.
     *
     * @param array<string, mixed> $d
     * @return Row
     * @throws SkippedDocument
     */
    public function ledger(array $d): array
    {
        $description = $d['description'] ?? null;

        return [
            '_id' => J::oid($d['_id'] ?? null, '_id'),
            'profile_id' => J::oid($d['profile_id'] ?? null, 'profile_id'),
            'amount' => self::int64($d['amount'] ?? null, 'amount', null),
            'xpAmount' => self::int64($d['xpAmount'] ?? null, 'xpAmount', 0),
            'type' => self::code($d['type'] ?? null, 'type', 18),
            'source' => self::code($d['source'] ?? null, 'source', 32, '/^[A-Za-z0-9_]{1,32}$/D'),
            'reference_id' => J::oidOrNull($d['reference_id'] ?? null, 'reference_id'),
            // The history's short text: cut, never refused.
            'description' => is_string($description) ? mb_substr($description, 0, 191, 'UTF-8') : null,
            'created_at' => J::dateOr($d['created_at'] ?? null, 'created_at', $this->now),
        ];
    }

    /**
     * A `metadata` object as its JSON column, with its image paths rewritten; `{}` for anything else.
     */
    private function metadata(mixed $value): string
    {
        $plain = J::plain($value);
        if (!is_array($plain) || [] === $plain || array_keys($plain) === range(0, count($plain) - 1)) {
            return '{}';
        }
        $path = $this->path;
        $plain = AssetPaths::walk(
            $plain,
            static fn (string $text): string => null === AssetPaths::fileOf($text) ? $text : $path($text)
        );

        // Only images of the site's own folder: a package's remote address is dropped (security review S-26).
        return self::json(is_array($plain) ? AssetFolder::localImagesOnly($plain) : $plain);
    }

    /**
     * An image path when it names the site's asset folder; null for anything else, a remote address included.
     */
    private static function localImage(?string $path): ?string
    {
        return AssetFolder::isPath($path) ? $path : null;
    }

    /**
     * The `translations` column of a document (specs/gamification.md §3.13): NULL when the document has none, so the
     * upsert keeps what the site has (a package of the cloud never carries them); `{}` when it says there is none;
     * otherwise its acceptable entries (languages of the widget, the kind's fields, texts within their length).
     *
     * @param array<string, mixed> $d
     */
    private static function translations(string $kind, array $d): ?string
    {
        if (!array_key_exists('translations', $d) || null === $d['translations']) {
            return null;
        }

        return ContentTranslations::encode(ContentTranslations::read($kind, $d['translations'])) ?? '{}';
    }

    /**
     * A value of a `Mixed` field as its JSON column: objects stay objects, `{}` when empty or not an object.
     */
    private static function json(mixed $value): string
    {
        $plain = J::plain($value);
        if (!is_array($plain) || [] === $plain) {
            return '{}';
        }

        return (string) wp_json_encode($plain, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * A whole number of a `bigint(20)` column, rounded half away from zero; the default when missing (null: required).
     *
     * @throws SkippedDocument
     */
    private static function int64(mixed $value, string $field, ?int $default): int
    {
        if (null === $value) {
            if (null === $default) {
                throw new SkippedDocument($field, 'missing');
            }

            return $default;
        }
        $number = J::number($value, $field);
        if (is_int($number)) {
            return $number;
        }
        if (abs($number) >= (float) self::INT64) {
            throw new SkippedDocument($field, 'out of range');
        }

        return (int) round($number, 0, PHP_ROUND_HALF_UP);
    }

    /**
     * A whole number of an `int(11)` column, rounded half away from zero.
     *
     * @throws SkippedDocument
     */
    private static function int32(mixed $value, string $field, ?int $default): int
    {
        $number = self::int64($value, $field, $default);
        if ($number > 2_147_483_647 || $number < -2_147_483_648) {
            throw new SkippedDocument($field, 'out of range');
        }

        return $number;
    }

    /**
     * An ascii code (a type, a source, a period).
     *
     * @throws SkippedDocument
     */
    private static function code(mixed $value, string $field, int $max, string $pattern = '/^[A-Z0-9_]+$/D'): string
    {
        $text = J::text($value, $field, $max);
        if (1 !== preg_match($pattern, $text)) {
            throw new SkippedDocument($field, 'not a code');
        }

        return $text;
    }

    /**
     * A day of a streak: `YYYYMMDD` (the cloud's engine) or `YYYY-MM-DD`, stored `YYYY-MM-DD`; null when missing.
     *
     * @throws SkippedDocument
     */
    private static function day(mixed $value, string $field): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (is_string($value) && 1 === preg_match('/^(\d{4})-?(\d{2})-?(\d{2})$/D', $value, $match)) {
            return $match[1] . '-' . $match[2] . '-' . $match[3];
        }
        throw new SkippedDocument($field, 'not a day');
    }
}
