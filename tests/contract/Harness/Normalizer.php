<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Contract\Harness;

use stdClass;

/**
 * Masks volatile values of a response body so it can be compared with a golden fixture.
 *
 * PHP port of tests/contract/record/normalize.mjs (specs/original-stack.md §5.3); both must produce identical
 * output, which tests/contract/normalizer-vectors.json pins. Placeholders are numbered per body in order of first
 * appearance, visiting object keys in sorted order, so related ids keep one placeholder and a different key order
 * does not change the numbering. JSON values are handled as decoded by json_decode() without the associative flag,
 * so `{}` (stdClass) and `[]` (array) stay distinct.
 */
final class Normalizer
{
    /**
     * Keys whose values change on every run.
     */
    private const VOLATILE_KEYS = ['timestamp', 'uptime', 'iat', 'exp', 'expires_in', 'expiresIn', 'retryAfter'];

    private const ISO_DATE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})\z/';
    private const JWT = '/^eyJ[\w-]+\.[\w-]+\.[\w-]+\z/';
    private const AES_CBC = '/^[0-9a-f]{32}:[0-9a-f]+\z/i';
    private const DATE_ONLY = '/^\d{4}-\d{2}-\d{2}\z/';
    private const BCRYPT = '/^\$2[aby]\$\d{2}\$[.\/A-Za-z0-9]{53}\z/';
    private const EPOCH_MS = '/(?<![0-9])1\d{12}(?![0-9])/';
    private const HEX_64 = '/\b[0-9a-f]{64}\b/i';
    private const OBJECT_ID = '/\b[0-9a-f]{24}\b/i';

    /**
     * Run-specific literals and their placeholders, longest literal first.
     *
     * A list of pairs rather than a map keyed by literal: PHP turns numeric-string keys (the RUN timestamp) into
     * integers, which str_replace() rejects.
     *
     * @var list<array{0: string, 1: string}>
     */
    private array $literals = [];

    /**
     * Placeholders assigned so far, by kind and lowercase value.
     *
     * @var array<string, array<string, string>>
     */
    private array $tags = ['oid' => [], 'hex' => []];

    /**
     * @param array<string, string> $context Run variables; FIXTURE_EMAIL, FIXTURE_EMAIL_2, RUN and CID are masked
     *                                       where they appear.
     */
    public function __construct(array $context = [])
    {
        $placeholders = [
            'FIXTURE_EMAIL' => '<fixture-email>',
            'FIXTURE_EMAIL_2' => '<fixture-email-2>',
            'RUN' => '<run>',
            'CID' => '<cid>',
        ];
        foreach ($placeholders as $name => $placeholder) {
            if (isset($context[$name]) && '' !== $context[$name]) {
                $this->literals[] = [$context[$name], $placeholder];
            }
        }
        // A literal can contain another (the fixture e-mail contains the RUN id): replace the longer one first.
        usort(
            $this->literals,
            static fn (array $a, array $b): int => strlen($b[0]) <=> strlen($a[0])
        );
    }

    /**
     * Returns a normalized copy of a decoded JSON value. Use a new instance per body.
     */
    public function normalize(mixed $value): mixed
    {
        return $this->walk($value, null);
    }

    private function walk(mixed $value, ?string $key): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->walk($item, $key), $value);
        }
        if ($value instanceof stdClass) {
            return $this->walkObject($value);
        }
        if ((is_int($value) || is_float($value)) && $this->isVolatile($key)) {
            return '<number>';
        }
        if (is_string($value)) {
            return $this->normalizeString($value, $key);
        }

        return $value;
    }

    private function walkObject(stdClass $object): stdClass
    {
        $properties = get_object_vars($object);
        $names = array_map('strval', array_keys($properties));
        $sorted = $names;
        sort($sorted, SORT_STRING);

        $normalized = [];
        foreach ($sorted as $name) {
            $normalized[$name] = $this->walk($properties[$name], $name);
        }

        // Keep the original key order in the output.
        $result = new stdClass();
        foreach ($names as $name) {
            $result->{$name} = $normalized[$name];
        }

        return $result;
    }

    private function normalizeString(string $value, ?string $key): string
    {
        if ($this->isVolatile($key)) {
            return '<volatile>';
        }
        if (1 === preg_match(self::JWT, $value)) {
            return '<jwt>';
        }
        if (1 === preg_match(self::ISO_DATE, $value)) {
            return '<datetime>';
        }
        if (1 === preg_match(self::AES_CBC, $value)) {
            return '<aes-cbc>';
        }
        if (1 === preg_match(self::DATE_ONLY, $value)) {
            return '<date>';
        }
        if (1 === preg_match(self::BCRYPT, $value)) {
            return '<bcrypt>';
        }
        foreach ($this->literals as [$literal, $placeholder]) {
            $value = str_replace($literal, $placeholder, $value);
        }
        $value = (string) preg_replace_callback(
            self::HEX_64,
            fn (array $match): string => $this->tag('hex', $match[0]),
            $value
        );
        $value = (string) preg_replace_callback(
            self::OBJECT_ID,
            fn (array $match): string => $this->tag('oid', $match[0]),
            $value
        );

        // Millisecond timestamps embedded in generated names (upload file names, job ids). Ids are tagged first:
        // an ObjectId's hex can hold thirteen decimal digits in a row, and would otherwise lose its identity.
        return (string) preg_replace(self::EPOCH_MS, '<epoch-ms>', $value);
    }

    private function tag(string $kind, string $value): string
    {
        $value = strtolower($value);
        if (!isset($this->tags[$kind][$value])) {
            $this->tags[$kind][$value] = sprintf('<%s:%d>', $kind, count($this->tags[$kind]) + 1);
        }

        return $this->tags[$kind][$value];
    }

    private function isVolatile(?string $key): bool
    {
        return null !== $key && in_array($key, self::VOLATILE_KEYS, true);
    }
}
