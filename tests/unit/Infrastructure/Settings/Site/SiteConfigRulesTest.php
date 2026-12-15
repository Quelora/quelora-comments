<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Settings\Site;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\Site\SiteConfigRules;
use Quelora\Comments\Infrastructure\Settings\Site\SiteDefaults;

/**
 * Covers the site configuration validator and the original messages of specs/admin-api.md §4.2.
 */
final class SiteConfigRulesTest extends TestCase
{
    public function testAcceptsTheDefaultsAndWhatTheDashboardSends(): void
    {
        SiteConfigRules::check(SiteDefaults::MODULES);
        SiteConfigRules::check([]);
        // The dialog merges its own defaults in, so it also sends geolocation, which is discarded.
        SiteConfigRules::check(['geolocation' => ['enabled' => false, 'provider' => 'DLA', 'apiKey' => '']]);
        // Masked secrets pass, including a masked credentialsJson, which is not JSON.
        SiteConfigRules::check([
            'moderation' => ['apiKey' => '********'],
            'captcha' => ['secretKey' => '********', 'credentialsJson' => '********'],
        ]);

        $this->addToAssertionCount(4);
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function invalid(): iterable
    {
        yield 'unknown keys' => [
            ['moderation' => [], 'comments' => [], 'audio' => []],
            'Invalid config keys: comments, audio',
        ];
        yield 'module not an object' => [['giphy' => 'key'], "Configuration for 'giphy' must be an object"];
        yield 'module given as a list' => [['captcha' => [true]], "Configuration for 'captcha' must be an object"];
        yield 'module given as null' => [['toxicity' => null], "Configuration for 'toxicity' must be an object"];
        yield 'enabled not a boolean' => [
            ['moderation' => ['enabled' => 'true']],
            "'enabled' field in moderation must be boolean",
        ];
        yield 'enabled checked in discarded modules too' => [
            ['cors' => ['enabled' => 1]],
            "'enabled' field in cors must be boolean",
        ];
        yield 'enabled before the captcha rule' => [
            ['captcha' => ['enabled' => 'yes']],
            "'enabled' field in captcha must be boolean",
        ];

        // Moderation.
        yield 'moderation key' => [
            ['moderation' => ['apiKey' => str_repeat('k', 256)]],
            'Moderation API key cannot exceed 255 characters',
        ];
        yield 'moderation cipher' => [['moderation' => ['apiKeyCipher' => 5]], 'apiKeyCipher must be a string'];
        yield 'moderation prompt' => [
            ['moderation' => ['prompt' => str_repeat('p', 5001)]],
            'Moderation prompt cannot exceed 5000 characters',
        ];
        yield 'moderation configJson' => [['moderation' => ['configJson' => 'x']], 'configJson must be an object'];
        // The plugin's own (decision D24).
        yield 'moderation failClosed' => [
            ['moderation' => ['failClosed' => 'yes']],
            'Moderation failClosed must be a boolean',
        ];
        // The plugin's own (decision D144, plan specs/frontend-moderation.md §3.2).
        yield 'moderation threadModeration' => [
            ['moderation' => ['threadModeration' => 1]],
            'Moderation threadModeration must be a boolean',
        ];
        yield 'moderation model' => [
            ['moderation' => ['configJson' => ['model' => 'gpt/../files']]],
            'Moderation model must be a model name',
        ];
        yield 'moderation model type' => [
            ['moderation' => ['configJson' => ['model' => 5]]],
            'Moderation model must be a model name',
        ];

        // Toxicity.
        yield 'toxicity key' => [
            ['toxicity' => ['apiKey' => str_repeat('k', 256)]],
            'Toxicity API key cannot exceed 255 characters',
        ];
        yield 'toxicity legacy threshold' => [
            ['toxicity' => ['threshold' => 1.5]],
            'Toxicity threshold must be a number between 0 and 1.',
        ];
        yield 'toxicity legacy threshold null' => [
            ['toxicity' => ['threshold' => null]],
            'Toxicity threshold must be a number between 0 and 1.',
        ];
        yield 'toxicity thresholds' => [
            ['toxicity' => ['thresholds' => 0.5]],
            'Toxicity thresholds must be a valid object.',
        ];
        yield 'toxicity metric' => [
            ['toxicity' => ['thresholds' => ['profanity' => 0.5]]],
            'Invalid toxicity threshold metric: profanity',
        ];
        yield 'toxicity metric value' => [
            ['toxicity' => ['thresholds' => ['insult' => '0.5']]],
            'Toxicity threshold for insult must be a number between 0 and 1.',
        ];
        yield 'toxicity providerDetails' => [
            ['toxicity' => ['providerDetails' => ['a', 'b']]],
            'providerDetails must be a valid object',
        ];
        yield 'toxicity provider key' => [
            ['toxicity' => ['providerDetails' => ['Detoxifi' => ['apiKey' => str_repeat('k', 256)]]]],
            'apiKey for Detoxifi cannot exceed 255 characters',
        ];
        yield 'toxicity provider cipher' => [
            ['toxicity' => ['providerDetails' => ['Perspective' => ['apiKeyCipher' => true]]]],
            'apiKeyCipher for Perspective must be a string',
        ];

        // Translation.
        yield 'translation key' => [
            ['translation' => ['apiKey' => str_repeat('🔑', 128)]],
            'Translation API key cannot exceed 255 characters',
        ];
        yield 'translation configJson' => [['translation' => ['configJson' => 1]], 'configJson must be an object'];

        // Entity configuration.
        yield 'placement missing' => [
            ['entityConfig' => ['selector' => 'article']],
            'interactionPlacement must be a non-null object',
        ];
        yield 'placement deterministic' => [
            ['entityConfig' => ['interactionPlacement' => ['deterministic' => 'true']]],
            'interactionPlacement.deterministic must be a boolean',
        ];
        yield 'selector' => [
            ['entityConfig' => ['selector' => '', 'interactionPlacement' => ['position' => 'after']]],
            'selector must be a non-empty string with max length 100',
        ];
        yield 'entity id attribute' => [
            ['entityConfig' => ['selector' => 'a', 'interactionPlacement' => ['position' => 'after']]],
            'entityIdAttribute must be a non-empty string with max length 100',
        ];
        yield 'position' => [
            [
                'entityConfig' => [
                    'selector' => 'a',
                    'entityIdAttribute' => 'href',
                    'interactionPlacement' => ['position' => 'below'],
                ],
            ],
            'interactionPlacement.position must be either "before", "after", or "inside"',
        ];
        yield 'relative to' => [
            [
                'entityConfig' => [
                    'selector' => 'a',
                    'entityIdAttribute' => 'href',
                    'interactionPlacement' => ['position' => 'after', 'relativeTo' => null],
                ],
            ],
            'interactionPlacement.relativeTo must be a string with max length 100',
        ];
        yield 'goTo' => [
            ['entityConfig' => ['goTo' => 'no', 'interactionPlacement' => ['deterministic' => true]]],
            'goTo must be a boolean',
        ];
        yield 'href attribute' => [
            [
                'entityConfig' => [
                    'hrefAttribute' => str_repeat('h', 101),
                    'interactionPlacement' => ['deterministic' => true],
                ],
            ],
            'hrefAttribute must be a string with max length 100',
        ];

        // Captcha.
        yield 'captcha provider' => [
            ['captcha' => ['provider' => 'hcaptcha']],
            'captcha.provider must be either "turnstile" or "recaptcha"',
        ];
        yield 'captcha site key' => [
            ['captcha' => ['enabled' => true, 'siteKey' => '']],
            'captcha.siteKey must be a non-empty string with max length 250 when enabled',
        ];
        yield 'captcha credentials type' => [
            ['captcha' => ['credentialsJson' => []]],
            'captcha.credentialsJson must be a string',
        ];
        yield 'captcha credentials length' => [
            ['captcha' => ['credentialsJson' => '"' . str_repeat('c', 5000) . '"']],
            'captcha.credentialsJson cannot exceed 5000 characters',
        ];
        yield 'captcha credentials JSON' => [
            ['captcha' => ['credentialsJson' => '{oops']],
            'captcha.credentialsJson must be a valid JSON string',
        ];

        // Identity widget.
        yield 'auth widget selector when enabled' => [
            ['authWidget' => ['enabled' => true, 'selector' => '', 'position' => 'inside']],
            'authWidget selector must be a non-empty string with max length 100 when enabled',
        ];
        yield 'auth widget position when enabled' => [
            ['authWidget' => ['enabled' => true, 'selector' => '#login']],
            'authWidget position must be either "before", "after", or "inside" when enabled',
        ];
        yield 'auth widget selector' => [
            ['authWidget' => ['selector' => 5]],
            'authWidget selector must be a string',
        ];
        yield 'auth widget position' => [
            ['authWidget' => ['position' => 'top']],
            'authWidget position must be either "before", "after", or "inside"',
        ];

        // Giphy.
        yield 'giphy key' => [['giphy' => ['apiKey' => 5]], 'giphy.apiKey must be a string with max length 255'];
        yield 'giphy cipher' => [['giphy' => ['apiKeyCipher' => null]], 'giphy.apiKeyCipher must be a string'];
        yield 'giphy search length' => [
            ['giphy' => ['searchUrl' => 'https://' . str_repeat('g', 493)]],
            'giphy.searchUrl must be a string with max length 500',
        ];
        yield 'followers switch' => [
            ['followers' => ['enabled' => 'yes']],
            "'enabled' field in followers must be boolean",
        ];
        // Embeds and code (plan specs/rich-content.md §6.1).
        yield 'rich content key' => [
            ['richContent' => ['embeds' => [], 'players' => true]],
            'Invalid richContent keys: players',
        ];
        yield 'rich content embeds as a list' => [
            ['richContent' => ['embeds' => true]],
            "Configuration for 'richContent.embeds' must be an object",
        ];
        yield 'rich content provider' => [
            ['richContent' => ['embeds' => ['youtube' => true, 'twitch' => true]]],
            'Invalid richContent.embeds keys: twitch',
        ];
        yield 'rich content provider switch' => [
            ['richContent' => ['embeds' => ['vimeo' => 1]]],
            "'vimeo' field in richContent.embeds must be boolean",
        ];
        yield 'code highlighting switch' => [
            ['richContent' => ['codeHighlighting' => 'on']],
            "'codeHighlighting' field in richContent must be boolean",
        ];
        // Where the thread shows (plan specs/inline-thread.md §13 item 1).
        yield 'thread key' => [
            ['thread' => ['display' => 'drawer', 'inline' => true]],
            'Invalid thread keys: inline',
        ];
        yield 'thread display' => [
            ['thread' => ['display' => 'inline']],
            "'display' field in thread must be one of: drawer, inline_desktop",
        ];
        yield 'thread display as a switch' => [
            ['thread' => ['display' => true]],
            "'display' field in thread must be one of: drawer, inline_desktop",
        ];
        // The comments box's maximum height: whole CSS pixels from 360 to 1200.
        $height = "'inlineMaxHeight' field in thread must be an integer from 360 to 1200";
        yield 'thread box height below the range' => [['thread' => ['inlineMaxHeight' => 359]], $height];
        yield 'thread box height above the range' => [['thread' => ['inlineMaxHeight' => 1201]], $height];
        yield 'thread box height as a string' => [['thread' => ['inlineMaxHeight' => '640']], $height];
        yield 'thread box height as a fraction' => [['thread' => ['inlineMaxHeight' => 640.5]], $height];
        yield 'thread box height null' => [['thread' => ['inlineMaxHeight' => null]], $height];
        // Members' social accounts (decision D145, plan specs/social-accounts.md §3.1).
        yield 'profiles key' => [['profiles' => ['links' => []]], 'Invalid profiles keys: links'];
        yield 'profiles social links not an object' => [
            ['profiles' => ['socialLinks' => true]],
            "'socialLinks' field in profiles must be an object",
        ];
        yield 'profiles social links key' => [
            ['profiles' => ['socialLinks' => ['enabled' => true, 'audience' => 'everyone']]],
            'Invalid profiles.socialLinks keys: audience',
        ];
        yield 'profiles switch' => [
            ['profiles' => ['socialLinks' => ['enabled' => 1]]],
            "'enabled' field in profiles.socialLinks must be boolean",
        ];
        yield 'profiles unknown network' => [
            ['profiles' => ['socialLinks' => ['networks' => ['instagram' => true, 'facebook' => true]]]],
            'Invalid profiles.socialLinks.networks keys: facebook',
        ];
        yield 'profiles network switch' => [
            ['profiles' => ['socialLinks' => ['networks' => ['x' => 'on']]]],
            "'x' field in profiles.socialLinks.networks must be boolean",
        ];
        yield 'profiles eligibility' => [
            ['profiles' => ['socialLinks' => ['eligibility' => 'followers']]],
            "'eligibility' field in profiles.socialLinks must be one of: everyone, level, comments",
        ];
        yield 'profiles negative level' => [
            ['profiles' => ['socialLinks' => ['minLevel' => -1]]],
            "'minLevel' field in profiles.socialLinks must be an integer from 0 to 1000",
        ];
        yield 'profiles comments as text' => [
            ['profiles' => ['socialLinks' => ['minComments' => '5']]],
            "'minComments' field in profiles.socialLinks must be an integer from 0 to 100000",
        ];
        yield 'giphy search URL' => [
            ['giphy' => ['searchUrl' => 'ftp://example.org']],
            'giphy.searchUrl must be a valid HTTP/HTTPS URL',
        ];
        yield 'giphy trending URL' => [
            ['giphy' => ['trendingUrl' => "https://\nexample.org"]],
            'giphy.trendingUrl must be a valid HTTP/HTTPS URL',
        ];
    }

    /**
     * @dataProvider invalid
     *
     * @param array<mixed> $config
     */
    public function testRejectsWithTheOriginalMessage(array $config, string $message): void
    {
        $this->expectException(InvalidSettings::class);
        $this->expectExceptionMessage($message);
        SiteConfigRules::check($config);
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function acceptedByTheOriginal(): iterable
    {
        yield 'deterministic placement skips the selector rules' => [
            ['entityConfig' => ['goTo' => false, 'interactionPlacement' => ['deterministic' => true]]],
        ];
        yield 'a numeric key has no length' => [['moderation' => ['apiKey' => 12345]]];
        yield 'empty configJson from the dashboard' => [['moderation' => ['configJson' => '']]];
        yield 'fail closed and a model name' => [
            ['moderation' => ['failClosed' => true, 'configJson' => ['model' => 'ft:gpt-4.1-mini:org:x:1']]],
        ];
        yield 'moderation from the thread kept' => [['moderation' => ['threadModeration' => true]]];
        yield 'an empty model means the default' => [['moderation' => ['configJson' => ['model' => '']]]];
        yield 'empty giphy values' => [['giphy' => ['apiKey' => '', 'searchUrl' => '', 'trendingUrl' => '']]];
        yield 'disabled captcha without a site key' => [['captcha' => ['enabled' => false, 'siteKey' => '']]];
        yield 'empty credentials' => [['captcha' => ['credentialsJson' => '']]];
        yield 'language has no rules' => [['language' => ['apiKey' => 5, 'default' => 'es']]];
        yield 'discarded login is not checked' => [['login' => ['baseUrl' => 'nope', 'providers' => 'x']]];
        yield 'thresholds at the bounds' => [['toxicity' => ['thresholds' => ['toxicity' => 0, 'threat' => 1]]]];
        yield 'empty objects' => [['toxicity' => ['thresholds' => [], 'providerDetails' => []]]];
        yield 'following turned off' => [['followers' => ['enabled' => false]]];
        yield 'rich content defaults' => [[
            'richContent' => [
                'embeds' => [
                    'youtube' => true,
                    'vimeo' => true,
                    'spotify' => true,
                    'soundcloud' => true,
                    'tiktok' => false,
                ],
                'codeHighlighting' => true,
            ],
        ]];
        yield 'rich content in part' => [['richContent' => ['embeds' => ['tiktok' => true]]]];
        yield 'rich content empty' => [['richContent' => []]];
        yield 'thread in the page on desktop' => [['thread' => ['display' => 'inline_desktop']]];
        yield 'thread in the drawer' => [['thread' => ['display' => 'drawer']]];
        yield 'thread empty' => [['thread' => []]];
        yield 'thread defaults' => [['thread' => SiteDefaults::MODULES['thread']]];
        yield 'thread box at its lowest' => [['thread' => ['display' => 'inline_desktop', 'inlineMaxHeight' => 360]]];
        yield 'thread box at its highest' => [['thread' => ['display' => 'drawer', 'inlineMaxHeight' => 1200]]];
        yield 'profiles defaults' => [['profiles' => SiteDefaults::MODULES['profiles']]];
        yield 'profiles empty' => [['profiles' => []]];
        yield 'social links in part' => [[
            'profiles' => ['socialLinks' => ['enabled' => true, 'networks' => ['whatsapp' => true]]],
        ]];
        yield 'social links by approved comments' => [[
            'profiles' => ['socialLinks' => ['eligibility' => 'comments', 'minComments' => 0, 'minLevel' => 1000]],
        ]];
    }

    /**
     * @dataProvider acceptedByTheOriginal
     *
     * @param array<mixed> $config
     */
    public function testAcceptsWhatTheOriginalAccepts(array $config): void
    {
        SiteConfigRules::check($config);

        $this->addToAssertionCount(1);
    }

    public function testRemovesTheLegacyKeysBeforeValidating(): void
    {
        $config = ['modeDiscovery' => true, 'discoveryDataUrl' => '', 'giphy' => []];

        $config = SiteConfigRules::withoutLegacyKeys($config);

        self::assertSame(['giphy' => []], $config);
    }
}
