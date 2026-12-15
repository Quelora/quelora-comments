<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Http;

use JsonException;
use Quelora\Comments\Infrastructure\Crypto\EncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\KeySource;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;

/**
 * The cloud's transport wrapper (specs/cloud-mode.md §3.1 item 5, specs/admin-api.md §5.3): sub-objects of a client
 * (`config`, `postConfig`, `vapid`, …) sent as `"<ivHex>:<cipherHex>"`, AES-256-CBC with the key `sha256(cid)`
 * (`ref/quelora-common/utils/cipher.js` `encryptJSON()` with `generateKeyFromString(cid)`, used by
 * `ref/quelora-dashboard-api/models/User.js:62-69`). The key is public knowledge (it is the `cid`): the wrapper hides
 * nothing from anyone who knows the `cid`, and the plugin only removes it.
 */
final class TransportCipher
{
    /**
     * The wrapped object, decoded.
     *
     * @param string $wrapped The `"<ivHex>:<cipherHex>"` text.
     * @param string $cid     The client's `cid`.
     * @return array<mixed>
     * @throws UndecryptableSecret When the text is not a wrapper for this `cid` or does not hold a JSON object.
     */
    public static function unwrap(string $wrapped, string $cid): array
    {
        $plain = self::cipher($cid)->decrypt($wrapped)->reveal();
        try {
            $value = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw UndecryptableSecret::create();
        }
        if (!is_array($value)) {
            throw UndecryptableSecret::create();
        }

        return $value;
    }

    /**
     * Wraps an object as the cloud does (the mock cloud of the tests, and symmetric use later).
     *
     * @param array<mixed> $value The object.
     * @param string       $cid   The client's `cid`.
     */
    public static function wrap(array $value, string $cid): string
    {
        $json = json_encode((object) $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return self::cipher($cid)->encrypt(false === $json ? '{}' : $json);
    }

    /**
     * The cipher keyed with `sha256(cid)`.
     */
    private static function cipher(string $cid): SecretCipher
    {
        return new SecretCipher(new class ($cid) implements KeySource {
            public function __construct(private string $cid)
            {
            }

            public function key(): EncryptionKey
            {
                return EncryptionKey::fromHex(hash('sha256', $this->cid));
            }
        });
    }
}
