<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Settings\Post;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigRules;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * Covers the `quelora_post_config` option: defaults, merge on save (Defect D1) and validation.
 */
final class SitePostConfigStoreTest extends TestCase
{
    private InMemoryOptionStore $options;
    private SitePostConfigStore $store;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
        $this->store = new SitePostConfigStore($this->options);
    }

    public function testAnUnsavedSiteGetsTheDashboardDefaults(): void
    {
        $current = $this->store->current();

        self::assertFalse($current['moderation']['enable_content_moderation']);
        self::assertFalse($current['comments']['allowGif']);
        self::assertSame(SitePostConfigStore::DEFAULTS, $current);
    }

    public function testTheDefaultsPassTheSaveRules(): void
    {
        SitePostConfigRules::check(SitePostConfigStore::DEFAULTS);

        $this->addToAssertionCount(1);
    }

    public function testSavesAutoloadedJsonAndReturnsTheResult(): void
    {
        $current = $this->store->save(['limits' => ['comment_text' => 500]]);

        self::assertSame(500, $current['limits']['comment_text']);
        self::assertSame(200, $current['limits']['reply_text']);
        self::assertSame('{"limits":{"comment_text":500}}', $this->options->values[OptionNames::POST_CONFIG]);
        self::assertTrue($this->options->autoload[OptionNames::POST_CONFIG]);
    }

    public function testASaveOfSomeSectionsKeepsTheOthers(): void
    {
        $this->store->save(['comments' => ['allowGif' => true], 'visibility' => 'private']);
        $this->store->save(['interaction' => ['allow_likes' => false], 'limits' => ['comment_text' => 300]]);

        $current = $this->store->current();
        self::assertTrue($current['comments']['allowGif']);
        self::assertSame('private', $current['visibility']);
        self::assertFalse($current['interaction']['allow_likes']);
        self::assertSame(300, $current['limits']['comment_text']);
    }

    public function testAnInvalidTreeSavesNothing(): void
    {
        $this->store->save(['limits' => ['comment_text' => 300]]);
        $before = $this->options->values[OptionNames::POST_CONFIG];

        try {
            $this->store->save(['limits' => ['comment_text' => 400], 'visibility' => 'secret']);
            self::fail('The invalid tree was accepted.');
        } catch (InvalidSettings $e) {
            self::assertSame('Invalid value for visibility: secret', $e->getMessage());
        }

        self::assertSame($before, $this->options->values[OptionNames::POST_CONFIG]);
    }
}
