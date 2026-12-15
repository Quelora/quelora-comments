<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Notifications\Email;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Notifications\Email\EmailBranding;
use Quelora\Comments\Domain\Notifications\Email\EmailColors;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * The optional branding of the notification e-mails (specs/services.md §15.8, decision D155): the brand color
 * replaces the template's primary color, the logo switch is off by default, and a site without branding keeps no
 * option and sends the original template.
 */
final class EmailBrandingTest extends TestCase
{
    public function testWithoutTheOptionTheTemplateKeepsItsColorsAndNoLogo(): void
    {
        $branding = new EmailBranding(new InMemoryOptionStore());

        $this->assertNull($branding->brandColor());
        $this->assertFalse($branding->useSiteLogo());
        $this->assertSame(EmailColors::DEFAULTS, $branding->colors());
    }

    public function testTheBrandColorReplacesThePrimaryColorOnly(): void
    {
        $options = new InMemoryOptionStore();
        $branding = new EmailBranding($options);

        $branding->save('#0A7D4F', true);

        $this->assertSame('#0a7d4f', $branding->brandColor());
        $this->assertTrue($branding->useSiteLogo());
        $this->assertSame(['primary' => '#0a7d4f'] + EmailColors::DEFAULTS, $branding->colors());
        $this->assertSame(['brandColor' => '#0a7d4f', 'useSiteLogo' => true], $options->values[OptionNames::EMAIL]);
        $this->assertFalse($options->autoload[OptionNames::EMAIL], 'Only the job and the settings read it.');
    }

    public function testTheLogoAloneKeepsTheColors(): void
    {
        $branding = new EmailBranding(new InMemoryOptionStore());

        $branding->save(null, true);

        $this->assertNull($branding->brandColor());
        $this->assertTrue($branding->useSiteLogo());
        $this->assertSame(EmailColors::DEFAULTS, $branding->colors());
    }

    public function testClearingTheBrandingRemovesTheOption(): void
    {
        $options = new InMemoryOptionStore();
        $branding = new EmailBranding($options);
        $branding->save('#0a7d4f', false);

        $branding->save(null, false);

        $this->assertArrayNotHasKey(OptionNames::EMAIL, $options->values);
        $this->assertSame(EmailColors::DEFAULTS, $branding->colors());
    }

    public function testAStoredValueThatIsNotAColorOrABooleanIsIgnored(): void
    {
        $options = new InMemoryOptionStore();
        $options->values[OptionNames::EMAIL] = ['brandColor' => '#fff;color:red', 'useSiteLogo' => 'yes'];
        $branding = new EmailBranding($options);

        $this->assertNull($branding->brandColor());
        $this->assertFalse($branding->useSiteLogo());
        $this->assertSame(EmailColors::DEFAULTS, $branding->colors());

        $options->values[OptionNames::EMAIL] = 'not an array';
        $this->assertNull($branding->brandColor());
    }

    public function testSaveDropsAColorThatIsNotOne(): void
    {
        $options = new InMemoryOptionStore();

        (new EmailBranding($options))->save('red', true);

        $this->assertSame(['brandColor' => null, 'useSiteLogo' => true], $options->values[OptionNames::EMAIL]);
    }
}
