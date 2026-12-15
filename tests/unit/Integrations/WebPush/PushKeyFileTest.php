<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\WebPush;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Integrations\WebPush\InvalidPushKeyFile;
use Quelora\Comments\Integrations\WebPush\P256;
use Quelora\Comments\Integrations\WebPush\PushKeyFile;

/**
 * The push key file (decision D153): what an export writes, and every reason an import refuses one. The keys are made
 * at run time; no key is a fixture.
 */
final class PushKeyFileTest extends TestCase
{
    public function testAFileReadsBackAsThePairItWasWrittenFrom(): void
    {
        [$private, $public] = P256::generate();

        $file = PushKeyFile::contents($private, $public, 1_800_000_000);

        $this->assertSame(
            ['format', 'version', 'publicKey', 'privateKey', 'createdAt'],
            array_keys($file)
        );
        $this->assertSame('quelora-push-keys', $file['format']);
        $this->assertSame(1, $file['version']);
        $this->assertSame(Base64Url::encode($public), $file['publicKey']);
        $this->assertSame(1_800_000_000, $file['createdAt']);
        $this->assertSame([$private, $public, 1_800_000_000], PushKeyFile::read($this->decoded($file)));
    }

    public function testAnUnknownCreationDateReadsAsNull(): void
    {
        $file = $this->file();

        foreach ([null, 0, -5, '1800000000', 1.5] as $created) {
            $file['createdAt'] = $created;
            $this->assertNull(PushKeyFile::read($file)[2], var_export($created, true));
        }
        unset($file['createdAt']);
        $this->assertNull(PushKeyFile::read($file)[2]);
    }

    public function testAnotherFormatOrVersionIsRefused(): void
    {
        $file = $this->file();

        $this->assertRefused('invalid_format', []);
        $this->assertRefused('invalid_format', ['format' => 'quelora-keys'] + $file);
        $this->assertRefused('invalid_format', ['format' => null] + $file);
        $this->assertRefused('unsupported_version', ['version' => 2] + $file);
        $this->assertRefused('unsupported_version', ['version' => '1'] + $file);
        $without = $file;
        unset($without['version']);
        $this->assertRefused('unsupported_version', $without);
    }

    public function testKeysThatAreNotBase64UrlAreRefused(): void
    {
        $file = $this->file();
        $standard = strtr($file['privateKey'], '-_', '+/') . '=';

        foreach (['publicKey', 'privateKey'] as $field) {
            foreach (['', '!!', $file[$field] . '=', ' ' . $file[$field], 42, null, [$file[$field]]] as $bad) {
                $this->assertRefused('invalid_encoding', [$field => $bad] + $file, $field);
            }
        }
        $this->assertRefused('invalid_encoding', ['privateKey' => $standard] + $file);
        $missing = $file;
        unset($missing['privateKey']);
        $this->assertRefused('invalid_encoding', $missing);
    }

    public function testKeysOfTheWrongLengthOrOutsideTheCurveAreRefused(): void
    {
        $file = $this->file();
        $private = (string) Base64Url::decode($file['privateKey']);
        $public = (string) Base64Url::decode($file['publicKey']);
        $order = (string) hex2bin('ffffffff00000000ffffffffffffffffbce6faada7179e84f3b9cac2fc632551');

        foreach ([substr($private, 1), $private . "\x01", str_repeat("\x00", 32), $order] as $bad) {
            $this->assertRefused('invalid_private_key', ['privateKey' => Base64Url::encode($bad)] + $file);
        }
        $offCurve = substr($public, 0, 64) . chr(ord($public[64]) ^ 1);
        foreach ([substr($public, 0, 64), $public . "\x01", "\x02" . substr($public, 1, 32), $offCurve] as $bad) {
            $this->assertRefused('invalid_public_key', ['publicKey' => Base64Url::encode($bad)] + $file);
        }
    }

    public function testTwoValidKeysThatAreNotOnePairAreRefused(): void
    {
        $file = $this->file();
        $other = $this->file();

        $this->assertRefused('key_mismatch', ['publicKey' => $other['publicKey']] + $file);
        $this->assertRefused('key_mismatch', ['privateKey' => $other['privateKey']] + $file);
    }

    public function testNoRefusalCarriesAKey(): void
    {
        $file = $this->file();
        $other = $this->file();

        try {
            PushKeyFile::read(['publicKey' => $other['publicKey']] + $file);
            $this->fail('A mismatched pair was accepted.');
        } catch (InvalidPushKeyFile $refused) {
            $this->assertStringNotContainsString($file['privateKey'], $refused->getMessage());
            $this->assertStringNotContainsString($other['publicKey'], $refused->getMessage());
        }
    }

    /**
     * A valid file of a new pair, as the admin API reads its JSON body.
     *
     * @return array<string, mixed>
     */
    private function file(): array
    {
        [$private, $public] = P256::generate();

        return $this->decoded(PushKeyFile::contents($private, $public, 1_800_000_000));
    }

    /**
     * The fields after a JSON round trip.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function decoded(array $fields): array
    {
        return (array) json_decode((string) json_encode($fields), true);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function assertRefused(string $reason, array $fields, string $message = ''): void
    {
        try {
            PushKeyFile::read($fields);
        } catch (InvalidPushKeyFile $refused) {
            $this->assertSame($reason, $refused->reason(), $message);
            return;
        }
        $this->fail("Accepted, expected {$reason}. {$message}");
    }
}
