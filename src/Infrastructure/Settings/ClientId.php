<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings;

use Closure;

/**
 * The site's client id (tenant id), which the widget sends as `X-Client-Id`, and the values the public API accepts
 * there (specs/public-api.md §2.3): the site's own id and always the pseudo-cid `local` (decision D45).
 *
 * Decision D72: the id has the cloud's format, `QU-` + 8 + `-` + 5 uppercase base-36 characters, so a site keeps one
 * identity across local and cloud mode. It is generated at activation, or on first use when activation did not run
 * for this site (a network activation), and stored in `quelora_client_id`. A valid id already stored there, left by
 * the old cloud-only plugin, is kept.
 */
final class ClientId
{
    /**
     * The pseudo-cid of local mode.
     */
    public const LOCAL = 'local';

    /**
     * The format the widget requires before it boots (`quelora.js`, upper-cased there before use).
     */
    private const FORMAT = '/^QU-[A-Z0-9]{8}-[A-Z0-9]{5}$/D';

    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /**
     * Bytes at or above this value are discarded, so every character of the alphabet is equally likely (252 = 7 × 36).
     */
    private const UNBIASED_BELOW = 252;

    /** @var Closure(int): string */
    private Closure $randomBytes;

    /**
     * The id read or created by this request.
     */
    private ?string $current = null;

    /**
     * @param OptionStore                     $options     The site's options.
     * @param (Closure(int): string)|null     $randomBytes Source of random bytes; random_bytes() by default.
     */
    public function __construct(private OptionStore $options, ?Closure $randomBytes = null)
    {
        $this->randomBytes = $randomBytes ?? static fn (int $length): string => random_bytes(max(1, $length));
    }

    /**
     * Whether a value has the client id format.
     */
    public static function isValid(string $value): bool
    {
        return 1 === preg_match(self::FORMAT, $value);
    }

    /**
     * The site's client id: the stored one when it is valid, otherwise a new one, stored before it is returned.
     * Only the first call of a site writes; later calls read one autoloaded option.
     */
    public function current(): string
    {
        if (null !== $this->current) {
            return $this->current;
        }
        $stored = $this->stored();
        if (null === $stored) {
            $this->options->set(OptionNames::CLIENT_ID, $this->generate(), true);
            // Read back: when two first requests race, both answer with the id that was stored last.
            $this->options->forget(OptionNames::CLIENT_ID);
            $stored = $this->stored() ?? '';
        }

        return $this->current = $stored;
    }

    /**
     * Replaces the site's id with the one its Quelora Cloud client has (decision D99): only when a site without
     * community data connects to a cloud client created before it (Connector), or imports a package exported from
     * that client (CloudImport, stage 5.8). Nothing else changes the id.
     *
     * @throws \InvalidArgumentException When the value does not have the client id format.
     */
    public function adopt(string $cid): void
    {
        if (!self::isValid($cid)) {
            throw new \InvalidArgumentException('Malformed client id.');
        }
        $this->options->set(OptionNames::CLIENT_ID, $cid, true);
        $this->current = $cid;
    }

    /**
     * Whether a header value names this site. The comparison is exact, as the original's database lookup was (the
     * widget sends the id upper-cased, as stored).
     */
    public function accepts(string $value): bool
    {
        return self::LOCAL === $value || $value === $this->current();
    }

    /**
     * The stored id when it is valid (surrounding spaces ignored), or null.
     */
    private function stored(): ?string
    {
        $value = $this->options->get(OptionNames::CLIENT_ID);
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return self::isValid($value) ? $value : null;
    }

    /**
     * A new id in the cloud format.
     */
    private function generate(): string
    {
        return 'QU-' . $this->characters(8) . '-' . $this->characters(5);
    }

    /**
     * Random characters of the alphabet, by rejection sampling of random bytes.
     */
    private function characters(int $count): string
    {
        $out = '';
        while (strlen($out) < $count) {
            foreach (str_split(($this->randomBytes)($count * 2)) as $byte) {
                $value = ord($byte);
                if ($value < self::UNBIASED_BELOW && strlen($out) < $count) {
                    $out .= self::ALPHABET[$value % 36];
                }
            }
        }

        return $out;
    }
}
