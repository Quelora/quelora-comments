<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Reports;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportEntryRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportRepository;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Text\JsString;

/**
 * The body of a comment or member report (`{reason, observation, blockUser, source}`, specs/services.md §9.1,
 * §9.2) with the original's defaults, and the original's validation of a new entry.
 *
 * Invalid input answers the original's 500 with Mongoose's validation message (§5.6 and §6 suggest 400; the
 * fixtures are the contract). It is checked only for a new entry: the original ignored a repeat report before
 * validating it.
 *
 * @immutable
 */
final class ReportForm
{
    /**
     * Longest observation (`Report.reports.reason`, `maxlength: 500`).
     */
    private const MAX_OBSERVATION = 500;

    /**
     * Longest stored source (column size).
     */
    private const MAX_SOURCE = 255;

    /**
     * @param string      $type        Entry `report_type` (`reason || 'other'`), not yet validated.
     * @param string|null $observation Entry `reason` (`observation || null`), not yet validated.
     * @param string|null $source      Entry `source`, trimmed and cut to the column.
     * @param bool        $block       Whether the reporter also blocks the reported member.
     * @param bool        $blockAsked  Whether the body has a `blockUser` key at all.
     * @param mixed       $blockValue  The `blockUser` value as sent.
     */
    private function __construct(
        public string $type,
        public ?string $observation,
        public ?string $source,
        public bool $block,
        public bool $blockAsked,
        public mixed $blockValue
    ) {
    }

    /**
     * Reads the JSON body's fields.
     *
     * @param array<string, mixed> $body
     */
    public static function fromBody(array $body): self
    {
        $source = JsValue::truthy($body['source'] ?? null)
            ? mb_substr(JsString::trim(JsString::of($body['source'])), 0, self::MAX_SOURCE)
            : null;

        return new self(
            JsValue::truthy($body['reason'] ?? null) ? JsString::of($body['reason']) : 'other',
            JsValue::truthy($body['observation'] ?? null) ? JsString::of($body['observation']) : null,
            '' === $source ? null : $source,
            JsValue::truthy($body['blockUser'] ?? null),
            array_key_exists('blockUser', $body),
            $body['blockUser'] ?? null
        );
    }

    /**
     * Mongoose's validation message for the reporter's new entry on the target's report, or null when the entry is
     * valid or the reporter already reported the target.
     *
     * @param string $targetType `comment` or `profile`.
     * @throws DatabaseError
     */
    public function invalidity(
        ReportRepository $reports,
        string $targetId,
        string $targetType,
        string $reporterId
    ): ?string {
        $report = $reports->findByTarget($targetId, $targetType);
        if (null !== $report && $reports->hasEntryFrom($report->id, $reporterId)) {
            return null;
        }
        // The entry would be pushed after the existing ones: its index names it in the message.
        $path = sprintf('reports.%d.', null === $report ? 0 : $reports->countEntries($report->id));
        $errors = [];
        // `spamlinks` (spam links in the profile, decision D145) reports a member, never a comment.
        $types = 'profile' === $targetType ? ReportEntryRecord::TYPES : ReportEntryRecord::COMMENT_TYPES;
        if (!in_array($this->type, $types, true)) {
            $errors[] = sprintf(
                '%sreport_type: `%s` is not a valid enum value for path `report_type`.',
                $path,
                $this->type
            );
        }
        if (null !== $this->observation && JsString::length($this->observation) > self::MAX_OBSERVATION) {
            $errors[] = sprintf(
                '%sreason: Path `reason` (`%s`) is longer than the maximum allowed length (%d).',
                $path,
                $this->observation,
                self::MAX_OBSERVATION
            );
        }

        return [] === $errors ? null : 'Report validation failed: ' . implode(', ', $errors);
    }

    /**
     * The answer's `blocked` field when the body had a `blockUser` key (`blockUser && blockResult`: the falsy value
     * itself when no block was asked). Without the key the answer leaves the field out (see blockAsked).
     *
     * @param bool $blocked Whether this request created a block.
     */
    public function blockedField(bool $blocked): mixed
    {
        return $this->block ? $blocked : $this->blockValue;
    }
}
