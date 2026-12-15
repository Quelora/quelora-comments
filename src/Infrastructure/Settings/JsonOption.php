<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings;

use InvalidArgumentException;

/**
 * An option holding a JSON object as text (specs/data-model.md §11): not PHP-serialized, so that its content can be
 * copied to and from the cloud's `client.json` verbatim. Autoloaded, because every comment request reads it.
 */
final class JsonOption
{
    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __construct(private OptionStore $options, private string $name)
    {
    }

    /**
     * The stored object; `[]` when the option is missing, is not JSON, or holds something other than an object.
     *
     * A PHP array is accepted as well, in case another plugin or an older version stored the tree unencoded.
     *
     * @return array<mixed>
     */
    public function read(): array
    {
        $value = $this->options->get($this->name);
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return JsValue::isObject($value) ? $value : [];
    }

    /**
     * Stores the object as JSON text.
     *
     * Encoded with json_encode() and the flags of wp_json_encode() (§1.2) so that this class stays testable without
     * WordPress; invalid UTF-8, which wp_json_encode() would repair, is replaced with U+FFFD instead.
     *
     * @param array<mixed> $tree
     */
    public function write(array $tree): void
    {
        $json = [] === $tree ? '{}' : json_encode($tree, self::FLAGS);
        if (false === $json) {
            throw new InvalidArgumentException('The settings cannot be encoded as JSON.');
        }
        $this->options->set($this->name, $json, true);
    }
}
