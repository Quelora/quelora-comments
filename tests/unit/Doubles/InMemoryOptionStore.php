<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * OptionStore kept in an array, for unit tests; can simulate a value cached before another process changed it.
 */
final class InMemoryOptionStore implements OptionStore
{
    /**
     * Stored values by option name.
     *
     * @var array<string, mixed>
     */
    public array $values = [];

    /**
     * Autoload flag by option name.
     *
     * @var array<string, bool>
     */
    public array $autoload = [];

    /**
     * Values this process cached earlier, returned instead of the stored value until forget() drops them.
     *
     * @var array<string, mixed>
     */
    public array $cached = [];

    /**
     * {@inheritDoc}
     */
    public function get(string $name, mixed $default = null): mixed
    {
        if (array_key_exists($name, $this->cached)) {
            return $this->cached[$name];
        }

        return array_key_exists($name, $this->values) ? $this->values[$name] : $default;
    }

    /**
     * {@inheritDoc}
     */
    public function has(string $name): bool
    {
        return array_key_exists($name, $this->values);
    }

    /**
     * {@inheritDoc}
     */
    public function set(string $name, mixed $value, bool $autoload): void
    {
        unset($this->cached[$name]);
        $this->values[$name] = $value;
        $this->autoload[$name] = $autoload;
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $name): void
    {
        unset($this->values[$name], $this->autoload[$name], $this->cached[$name]);
    }

    /**
     * {@inheritDoc}
     */
    public function forget(string $name): void
    {
        unset($this->cached[$name]);
    }
}
