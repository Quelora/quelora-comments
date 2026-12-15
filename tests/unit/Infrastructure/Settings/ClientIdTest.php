<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Settings;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * Decision D72: the site's client id has the cloud's format, is created once and stored, and a valid stored id
 * (left by the old cloud-only plugin) is kept.
 */
final class ClientIdTest extends TestCase
{
    private InMemoryOptionStore $options;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
    }

    public function testAMissingIdIsCreatedInTheCloudFormatAndStoredAutoloaded(): void
    {
        $id = (new ClientId($this->options))->current();

        self::assertMatchesRegularExpression('/^QU-[A-Z0-9]{8}-[A-Z0-9]{5}$/D', $id);
        self::assertSame($id, $this->options->values[OptionNames::CLIENT_ID]);
        self::assertTrue($this->options->autoload[OptionNames::CLIENT_ID], 'Every public request reads it.');
    }

    public function testTheIdIsCreatedOnceAndThenRead(): void
    {
        $first = (new ClientId($this->options))->current();

        self::assertSame($first, (new ClientId($this->options))->current());
    }

    public function testAValidStoredIdIsKept(): void
    {
        $this->options->values[OptionNames::CLIENT_ID] = 'QU-CLOUD123-ABCDE';
        $bytes = static function (): string {
            self::fail('A valid stored id needs no random bytes.');
        };

        self::assertSame('QU-CLOUD123-ABCDE', (new ClientId($this->options, $bytes))->current());
    }

    public function testSurroundingSpacesOfAStoredIdAreIgnored(): void
    {
        $this->options->values[OptionNames::CLIENT_ID] = " QU-CLOUD123-ABCDE\n";

        self::assertSame('QU-CLOUD123-ABCDE', (new ClientId($this->options))->current());
    }

    /**
     * @dataProvider invalidIds
     */
    public function testAnInvalidStoredIdIsReplaced(mixed $stored): void
    {
        $this->options->values[OptionNames::CLIENT_ID] = $stored;

        $id = (new ClientId($this->options))->current();

        self::assertTrue(ClientId::isValid($id));
        self::assertSame($id, $this->options->values[OptionNames::CLIENT_ID]);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidIds(): array
    {
        return [
            'empty' => [''],
            'lower case' => ['qu-cloud123-abcde'],
            'too short' => ['QU-CLOUD12-ABCDE'],
            'trailing newline inside' => ["QU-CLOUD123-ABCDE\nX"],
            'not a string' => [['QU-CLOUD123-ABCDE']],
        ];
    }

    public function testBytesThatWouldBiasTheAlphabetAreDiscarded(): void
    {
        // 252..255 are skipped; 0, 35 and 36 map to "0", "Z" and "0"; 251 = 6 × 36 + 35 maps to "Z".
        $stream = [255, 0, 252, 35, 36, 253, 251, 254, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16];
        $bytes = static function (int $length) use (&$stream): string {
            $chunk = array_splice($stream, 0, $length);

            return implode('', array_map('chr', $chunk));
        };

        $id = (new ClientId($this->options, $bytes))->current();

        // The rest of the first draw is dropped: each part draws its own bytes.
        self::assertSame('QU-0Z0Z1234-9ABCD', $id);
    }

    public function testTheHeaderMayNameThisSiteOrLocalMode(): void
    {
        $this->options->values[OptionNames::CLIENT_ID] = 'QU-CLOUD123-ABCDE';
        $clientId = new ClientId($this->options);

        self::assertTrue($clientId->accepts('QU-CLOUD123-ABCDE'));
        self::assertTrue($clientId->accepts(ClientId::LOCAL));
        self::assertFalse($clientId->accepts('qu-cloud123-abcde'), 'Compared exactly, as the original did.');
        self::assertFalse($clientId->accepts('QU-OTHER000-00000'));
    }

    public function testCheckingLocalModeCreatesNothing(): void
    {
        self::assertTrue((new ClientId($this->options))->accepts(ClientId::LOCAL));
        self::assertArrayNotHasKey(OptionNames::CLIENT_ID, $this->options->values);
    }
}
