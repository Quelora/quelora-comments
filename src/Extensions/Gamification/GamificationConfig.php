<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification;

use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * The site's gamification settings, option `quelora_gamification_config` (specs/gamification.md §3.2): the document
 * id, the currency's names and symbol, the stored-only `resetStrategy`, the save time and the local GIF effect
 * switch. `enabled` is not in it: it is the extension switch of the core registry. Autoloaded since the shop (task
 * 7.4): `/config` and the GIF check, registered on every request while the extension is on, read the GIF switch,
 * which then costs no query. An option stored before is switched to autoload at its next save.
 */
final class GamificationConfig
{
    public const OPTION = 'quelora_gamification_config';

    /** @var array<string, mixed>|null */
    private ?array $stored = null;

    public function __construct(private OptionStore $options)
    {
    }

    /**
     * The stored settings; empty before the first enable.
     *
     * @return array<string, mixed>
     */
    public function read(): array
    {
        if (null === $this->stored) {
            $value = $this->options->get(self::OPTION);
            $this->stored = is_array($value) ? $value : [];
        }

        return $this->stored;
    }

    /**
     * Whether the settings were ever written (the first enable writes them).
     */
    public function exists(): bool
    {
        return [] !== $this->read();
    }

    /**
     * Writes the defaults of the first enable, unless settings exist.
     *
     * @param string                                               $id       The document `_id`.
     * @param array<string, mixed>                                 $currency The currency, in the site language, with
     *                                                                       its `translations`.
     * @param string                                               $now      `datetime(3)` UTC.
     */
    public function writeDefaults(string $id, array $currency, string $now): void
    {
        if ($this->exists()) {
            return;
        }
        $this->stored = [
            '_id' => $id,
            'currency' => $currency,
            'resetStrategy' => 'NEVER',
            'updated_at' => $now,
            'effects' => ['gifRequiresItem' => false],
        ];
        $this->options->set(self::OPTION, $this->stored, true);
    }

    /**
     * Stores the settings as given (the admin route, §6.2), replacing what was stored; autoloaded.
     *
     * @param array<string, mixed> $settings `_id`, `currency`, `resetStrategy`, `updated_at`, `effects`.
     */
    public function save(array $settings): void
    {
        $this->stored = $settings;
        $this->options->set(self::OPTION, $settings, true);
    }

    /**
     * Whether only members with an active GIF unlock may use GIFs (§9.4).
     */
    public function gifRequiresItem(): bool
    {
        $effects = $this->read()['effects'] ?? null;

        return is_array($effects) && true === ($effects['gifRequiresItem'] ?? false);
    }

    /**
     * Reads the option again on the next read(): the first enable, in this request, may have written it meanwhile.
     */
    public function forget(): void
    {
        $this->stored = null;
    }
}
