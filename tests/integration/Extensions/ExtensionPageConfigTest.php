<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions;

use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Tests\Integration\Frontend\FrontendTestCase;

/**
 * The page's `window.QUELORA_CONFIG` with extensions (specs/gamification.md §11.1 item 5): the page filter changes
 * it (`assetBaseUrl`), and the `/config` filter reaches the inline copy of the body with its moved `configVersion`.
 * Without an extension the page is what it was.
 */
final class ExtensionPageConfigTest extends FrontendTestCase
{
    public function test_without_extensions_the_page_configuration_is_unchanged(): void
    {
        $before = $this->config->widget();
        $this->extensions = new ExtensionPoints(static function (): void {
        });
        $this->build();

        $this->assertSame(wp_json_encode($before), wp_json_encode($this->config->widget()));
    }

    public function test_the_page_filter_changes_the_configuration_in_local_mode(): void
    {
        $before = $this->config->widget();
        $modes = [];
        $this->withExtension(static function (ExtensionHooks $hooks) use (&$modes): void {
            $hooks->filterPageConfig(static function (array $config, bool $cloud) use (&$modes): array {
                $modes[] = $cloud;
                $config['assetBaseUrl'] = 'https://example.test/recorder/assets';

                return $config;
            });
        });

        $after = $this->config->widget();

        $this->assertSame('https://example.test/recorder/assets', $after['assetBaseUrl']);
        $this->assertSame([false], $modes);
        unset($before['assetBaseUrl'], $after['assetBaseUrl']);
        $this->assertSame(wp_json_encode($before), wp_json_encode($after));
    }

    public function test_the_config_filter_reaches_the_inline_body(): void
    {
        $before = $this->config->widget()['bootstrapConfig'];
        $this->withExtension(static function (ExtensionHooks $hooks): void {
            $hooks->filterConfig(static function (array $body): array {
                $body['plugins']['ui'][] = ['id' => 'recorder'];

                return $body;
            });
        });

        $after = $this->config->widget()['bootstrapConfig'];

        $this->assertSame([], $before['plugins']['ui']);
        $this->assertSame([['id' => 'recorder']], $after['plugins']['ui']);
        $this->assertSame($before['plugins']['worker'], $after['plugins']['worker']);
        $this->assertNotSame($before['configVersion'], $after['configVersion']);
    }

    /**
     * @param \Closure(ExtensionHooks): void $points
     */
    private function withExtension(\Closure $points): void
    {
        $this->extensions = new ExtensionPoints(static function (): void {
        });
        $points(new ExtensionHooks($this->extensions, 'recorder'));
        $this->build();
    }
}
