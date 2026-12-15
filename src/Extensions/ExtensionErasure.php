<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions;

use Quelora\Comments\Domain\Privacy\ErasureStep;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Throwable;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are logged, never output.

/**
 * The extensions' part of a member's erasure (PersonalDataHandler::erase()), one step of the personal data eraser
 * (MemberErasure, decision D85) and of the removal of a deleted account's data (ProfileRelationsEraseJob, decision
 * D107), in bounded batches like the core's steps. Without an extension on, it handles nothing.
 *
 * A failing extension fails the batch (as a DatabaseError naming the extension and the exception's class, no
 * message), so the erasure is reported and run again rather than finished with the extension's data left behind.
 */
final class ExtensionErasure implements ErasureStep
{
    /**
     * @param ExtensionPoints $points The extensions' handlers.
     */
    public function __construct(private ExtensionPoints $points)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function erase(ProfileRecord $profile, int $limit): int
    {
        $handled = 0;
        foreach ($this->points->personalData() as $extension => $handler) {
            $left = $limit - $handled;
            try {
                $done = $handler->erase($profile->id, $left);
            } catch (DatabaseError $failure) {
                throw $failure;
            } catch (Throwable $failure) {
                throw new DatabaseError(
                    sprintf('extension %1$s could not erase: %2$s', $extension, get_class($failure)),
                    0,
                    $failure
                );
            }
            $handled += max(0, $done);
            if ($done >= $left) {
                return $limit;
            }
        }

        return $handled;
    }
}
