<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Legal;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Legal\CloudLegal;
use Quelora\Comments\Cloud\Legal\CloudTerms;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * The acceptance of Quelora Cloud's Terms of Service and Privacy Policy (decision D149): what is stored, when it is
 * current, and that a newer version asks again.
 */
final class CloudTermsTest extends TestCase
{
    private const NOW = 1800000000;

    private InMemoryOptionStore $options;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
    }

    public function testNothingIsAcceptedOnAFreshSite(): void
    {
        $terms = $this->terms();

        self::assertFalse($terms->current());
        self::assertNull($terms->accepted());
        $this->expectException(CloudTermsRequired::class);
        $terms->require();
    }

    public function testAcceptingStoresTheVersionsTheTimeAndTheAdministrator(): void
    {
        $record = $this->terms()->accept(7);

        $expected = [
            'termsVersion' => CloudLegal::TERMS_VERSION,
            'privacyVersion' => CloudLegal::PRIVACY_VERSION,
            'acceptedAt' => self::NOW,
            'userId' => 7,
        ];
        self::assertSame($expected, $record);
        self::assertSame($expected, $this->options->values[OptionNames::CLOUD_TERMS]);
        self::assertFalse($this->options->autoload[OptionNames::CLOUD_TERMS], 'Not read on every request.');
        self::assertTrue($this->terms()->current());
        $this->terms()->require();
    }

    public function testANewerTermsOrPrivacyVersionAsksAgain(): void
    {
        $this->terms()->accept(7);

        $newerVersions = [['2027-01-01', CloudLegal::PRIVACY_VERSION], [CloudLegal::TERMS_VERSION, '2027-01-01']];
        foreach ($newerVersions as $versions) {
            $newer = new CloudTerms($this->options, static fn (): int => self::NOW + 60, ...$versions);
            self::assertFalse($newer->current(), implode(' ', $versions));
            self::assertSame(7, $newer->accepted()['userId'] ?? null, 'The earlier acceptance is still shown.');
            try {
                $newer->require();
                self::fail('A newer version needs a new acceptance.');
            } catch (CloudTermsRequired $required) {
                self::assertSame(CloudTermsRequired::CODE, $required->getMessage());
            }

            $newer->accept(9);
            self::assertTrue($newer->current());
            self::assertSame(
                ['termsVersion' => $versions[0], 'privacyVersion' => $versions[1], 'acceptedAt' => self::NOW + 60,
                    'userId' => 9],
                $newer->accepted()
            );
            $this->terms()->accept(7);
        }
    }

    public function testAnUnreadableRecordIsNoAcceptance(): void
    {
        foreach (['yes', ['termsVersion' => CloudLegal::TERMS_VERSION], ['userId' => '1']] as $stored) {
            $this->options->values[OptionNames::CLOUD_TERMS] = $stored;
            self::assertFalse($this->terms()->current());
            self::assertNull($this->terms()->accepted());
        }
    }

    public function testOnlyAUserAccepts(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->terms()->accept(0);
    }

    public function testTheDescriptionNamesTheDocumentsAndTheAcceptance(): void
    {
        self::assertSame(
            [
                'termsUrl' => CloudLegal::TERMS_URL,
                'privacyUrl' => CloudLegal::PRIVACY_URL,
                'termsVersion' => CloudLegal::TERMS_VERSION,
                'privacyVersion' => CloudLegal::PRIVACY_VERSION,
                'current' => false,
                'accepted' => null,
            ],
            $this->terms()->describe()
        );
        $terms = $this->terms();
        $terms->accept(3);
        $described = $terms->describe();
        self::assertTrue($described['current']);
        self::assertSame(3, $described['accepted']['userId'] ?? null);
    }

    public function testTheDocumentsAreHttpsAddressesAndTheVersionsDates(): void
    {
        foreach ([CloudLegal::TERMS_URL, CloudLegal::PRIVACY_URL] as $url) {
            self::assertStringStartsWith('https://', $url);
        }
        foreach ([CloudLegal::TERMS_VERSION, CloudLegal::PRIVACY_VERSION] as $version) {
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $version);
        }
    }

    private function terms(): CloudTerms
    {
        return new CloudTerms($this->options, static fn (): int => self::NOW);
    }
}
