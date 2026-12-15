<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site\Rules;

use Quelora\Comments\Infrastructure\Settings\InvalidSettings;

/**
 * The rules of one stored module of the site configuration: one of the `validate<Module>` methods of the original
 * `Client.js`, with its messages and its JavaScript truthiness.
 */
interface ModuleRules
{
    /**
     * @param array<mixed> $module The submitted module (an object, already checked).
     *
     * @throws InvalidSettings At the first broken rule, with the original message.
     */
    public function check(array $module): void;
}
