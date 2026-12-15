<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Settings;

use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Tests\Contract\Harness\ContractAssert;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use stdClass;

/**
 * S1 `GET /user/clients` and S2 `PUT /client/update-cid` (specs/admin-api.md §2) against the golden fixtures.
 *
 * The recordings are the cloud's answers for a cloud client. The plugin's answers differ where the spec or a
 * decision says so, and each difference is applied to the expected body below, with its reason; everything else
 * must match.
 */
final class ClientsContractTest extends AdminRoutesTestCase
{
    /** The recorded client's description. */
    private const DESCRIPTION = 'Demo';

    public function test_the_client_list_answers_as_recorded_with_the_documented_differences(): void
    {
        update_option(OptionNames::DESCRIPTION, self::DESCRIPTION);
        $fixture = $this->fixture('user/clients');

        $response = $this->dispatcher()->dispatch($fixture);

        $client = $fixture->responseBody->clients[0];
        $this->withThePluginsClient($client);
        $client->resilience = new stdClass();
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
    }

    public function test_an_update_answers_as_recorded_with_the_documented_differences(): void
    {
        $fixture = $this->fixture('client/update-cid');
        // §0.5: the sub-objects travel as plain JSON, not as the recorded "<ivHex>:<cipherHex>" strings.
        $fixture->body->config = json_decode((string) wp_json_encode(self::defaultConfig()));
        $fixture->body->postConfig = json_decode((string) wp_json_encode(SitePostConfigStore::DEFAULTS));

        $response = $this->dispatcher()->dispatch($fixture, [
            'CID' => self::CID,
            'CLIENT_DESCRIPTION' => self::DESCRIPTION,
            'CLIENT_API_URL' => 'https://api.example.org',
            'CLIENT_SITE_URL' => 'https://www.example.org',
        ]);

        $this->withThePluginsClient($fixture->responseBody->client);
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
    }

    public function test_a_blank_description_is_refused_as_recorded(): void
    {
        $fixture = $this->fixture('client/update-cid-missing-description');

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
    }

    public function test_an_invalid_config_is_refused_with_the_documented_status(): void
    {
        $fixture = $this->fixture('client/update-cid-invalid-config');
        update_option(OptionNames::SETTINGS, '{"captcha":{"enabled":false}}');

        $response = $this->dispatcher()->dispatch($fixture, [
            'CID' => self::CID,
            'CLIENT_DESCRIPTION' => self::DESCRIPTION,
        ]);

        // §0.6 and S2: validator failures are 400 with the validator's message, not the original's 500 through its
        // global error handler.
        $fixture->status = 400;
        $fixture->responseBody = (object) ['success' => false, 'error' => 'Invalid config keys: notAModule'];
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
        $this->assertSame('{"captcha":{"enabled":false}}', get_option(OptionNames::SETTINGS), 'Nothing is saved.');
        $this->assertFalse(get_option(OptionNames::DESCRIPTION), 'Not even the description.');
    }

    public function test_another_client_is_refused_with_the_documented_status(): void
    {
        $fixture = $this->fixture('client/update-cid-unknown-cid');

        $response = $this->dispatcher()->dispatch($fixture);

        // §0.3: a cid other than the site's is refused before any lookup, so the original's 404 is unreachable.
        $fixture->status = 403;
        $fixture->responseBody = (object) ['success' => false, 'error' => 'Access denied to this client'];
        ContractAssert::matches($fixture, $response);
    }

    /**
     * The plugin's client: the recorded fields with the values the spec gives them.
     */
    private function withThePluginsClient(stdClass $client): void
    {
        // S1: the read-only URLs are the site's.
        $client->apiUrl = untrailingslashit(rest_url('quelora/v1'));
        $client->siteUrl = home_url();
        // §0.5: plain objects instead of encrypted strings; complete trees with every default (S2: "MUST be
        // complete").
        $client->config = json_decode((string) wp_json_encode(self::defaultConfig()));
        $client->postConfig = json_decode((string) wp_json_encode(SitePostConfigStore::DEFAULTS));
        // §4.6: the subtrees the plugin drops are empty.
        foreach (['vapid', 'email', 'turn', 'nostr', 'p2p'] as $dropped) {
            $client->{$dropped} = new stdClass();
        }
    }

    /**
     * The `config` of a site whose settings were never saved (specs/admin-api.md §4.2 defaults, secrets empty).
     *
     * @return array<string, mixed>
     */
    private static function defaultConfig(): array
    {
        return [
            'login' => [
                'queloraSession' => false,
                'loginUrl' => '',
                'logoutUrl' => '',
                'registrationUrl' => '',
                'baseUrl' => '',
                'providers' => [],
                'providerDetails' => new stdClass(),
            ],
            'moderation' => [
                'enabled' => false,
                'provider' => 'OpenAI',
                'apiKey' => '',
                'configJson' => '',
                'prompt' => '',
                // Plugin addition (decision D24).
                'failClosed' => false,
                // Plugin addition (decision D144).
                'threadModeration' => false,
            ],
            'toxicity' => [
                'enabled' => false,
                'provider' => 'Perspective',
                'thresholds' => [
                    'toxicity' => 0.8,
                    'severe_toxicity' => 0.8,
                    'obscene' => 0.8,
                    'threat' => 0.8,
                    'insult' => 0.8,
                    'identity_attack' => 0.8,
                ],
                'providerDetails' => [
                    'Perspective' => ['apiKey' => '', 'url' => ''],
                    'Detoxifi' => ['apiKey' => '', 'url' => ''],
                ],
            ],
            'translation' => [
                'enabled' => false,
                'provider' => 'Google Translate',
                'apiKey' => '',
                'configJson' => '',
            ],
            'language' => ['enabled' => false, 'provider' => '', 'apiKey' => ''],
            'cors' => ['enabled' => false, 'allowedOrigins' => []],
            'captcha' => [
                'enabled' => false,
                'provider' => 'turnstile',
                'siteKey' => '',
                'secretKey' => '',
                'credentialsJson' => '{}',
            ],
            'authWidget' => ['enabled' => false, 'selector' => '', 'position' => 'inside'],
            'giphy' => ['apiKey' => '', 'searchUrl' => '', 'trendingUrl' => ''],
            // D17: the plugin renders the anchors itself.
            'entityConfig' => [
                'selector' => 'article',
                'entityIdAttribute' => 'href',
                'goTo' => false,
                'hrefAttribute' => 'href',
                'interactionPlacement' => [
                    'position' => 'after',
                    'relativeTo' => '.article-actions',
                    'deterministic' => true,
                ],
            ],
            // Plugin addition (decision D89): "Members can follow each other".
            'followers' => ['enabled' => true],
            // Plugin addition (decision D133): embeds and code highlighting, with their defaults.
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
            // Plugin addition (decision D146): the comments drawer everywhere; the box's height for the page.
            'thread' => ['display' => 'drawer', 'inlineMaxHeight' => 640],
            // Plugin addition (decision D145): members' social accounts, off, every network unchecked.
            'profiles' => [
                'socialLinks' => [
                    'enabled' => false,
                    'networks' => [
                        'instagram' => false,
                        'x' => false,
                        'tiktok' => false,
                        'youtube' => false,
                        'linkedin' => false,
                        'website' => false,
                        'whatsapp' => false,
                    ],
                    'eligibility' => 'everyone',
                    'minLevel' => 1,
                    'minComments' => 5,
                ],
            ],
        ];
    }
}
