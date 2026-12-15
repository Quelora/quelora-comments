<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

use Closure;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Settings\ConfigTree;
use Quelora\Comments\Infrastructure\Settings\JsValue;

/**
 * Typed reads of one module of the site configuration, shared by the section classes.
 *
 * Values come from the stored module merged over its defaults. The stored tree was validated when it was saved,
 * but an option can also be written around the validators (an import, another plugin), so every read falls back
 * to the default when the stored value has the wrong type.
 */
abstract class ModuleSection
{
    /**
     * @param array<mixed>             $module  The module merged over its defaults (ciphers included, never read).
     * @param Closure(string ...): Secret $secrets Reads a secret of the module by its path inside the module.
     */
    public function __construct(private array $module, private Closure $secrets)
    {
    }

    /**
     * Whether the module is switched on; modules without `enabled` (giphy) are never "enabled".
     */
    public function enabled(): bool
    {
        return true === ($this->module['enabled'] ?? null);
    }

    /**
     * A string value, or $default when it is missing or not a string.
     *
     * @param list<string> $path
     */
    protected function string(array $path, string $default = ''): string
    {
        $value = ConfigTree::get($this->module, $path);

        return is_string($value) ? $value : $default;
    }

    /**
     * Whether a value is `true`; anything else, missing included, is false.
     *
     * @param list<string> $path
     */
    protected function boolean(array $path): bool
    {
        return true === ConfigTree::get($this->module, $path);
    }

    /**
     * A raw value, or null when it is missing.
     *
     * @param list<string> $path
     */
    protected function value(array $path): mixed
    {
        return ConfigTree::get($this->module, $path);
    }

    /**
     * A boolean value, or $default when it is missing or not a boolean.
     *
     * @param list<string> $path
     */
    protected function flag(array $path, bool $default): bool
    {
        $value = ConfigTree::get($this->module, $path);

        return is_bool($value) ? $value : $default;
    }

    /**
     * A JSON object value, or `[]` when it is missing, falsy (the dashboard default `""`) or not an object.
     *
     * @param list<string> $path
     *
     * @return array<mixed>
     */
    protected function object(array $path): array
    {
        $value = ConfigTree::get($this->module, $path);

        return JsValue::isObject($value) ? (array) $value : [];
    }

    /**
     * A number value, or null when it is missing or not a number.
     *
     * @param list<string> $path
     */
    protected function number(array $path): int|float|null
    {
        $value = ConfigTree::get($this->module, $path);

        return is_int($value) || is_float($value) ? $value : null;
    }

    /**
     * A secret of the module.
     *
     * @throws UndecryptableSecret When the stored cipher cannot be decrypted.
     */
    protected function secret(string ...$path): Secret
    {
        return ($this->secrets)(...$path);
    }
}
