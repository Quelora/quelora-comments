<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Settings;

use Quelora\Comments\Api\Admin\Settings\JsonObjects;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Contract\Harness\ContractAssert;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;

/**
 * S3 `PATCH /client/:cid/quick-setup` (specs/admin-api.md §2) against the golden fixtures, and what it changes.
 */
final class QuickSetupContractTest extends AdminRoutesTestCase
{
    /** The recorded client's description. */
    private const DESCRIPTION = 'Demo';

    /** A secret already stored, which the setup must keep. */
    private const SECRET = 'sk-quick-setup-secret';

    public function test_the_setup_answers_as_recorded_with_the_documented_differences(): void
    {
        $settings = new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource()));
        $settings->save([
            'moderation' => ['enabled' => true, 'prompt' => 'Be kind'],
            'translation' => ['enabled' => true, 'apiKey' => self::SECRET],
            'language' => ['enabled' => true, 'provider' => 'detectlanguage', 'apiKey' => ''],
        ]);
        $fixture = $this->fixture('client/quick-setup');

        $response = $this->dispatcher()->dispatch($fixture, [
            'CID' => self::CID,
            'CLIENT_DESCRIPTION' => self::DESCRIPTION,
            'CLIENT_SITE_URL' => 'https://demo.quelora.local',
        ]);

        $client = $fixture->responseBody->client;
        // S1: the site URL is the site's own, read-only.
        $client->siteUrl = home_url();
        // §0.5: `config` is a plain object, not the recorded encrypted string; secrets masked (D46).
        $browser = $settings->load()->forBrowser();
        $client->config = json_decode((string) wp_json_encode(JsonObjects::of($browser)));
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);

        $this->assertSame(self::DESCRIPTION, get_option(OptionNames::DESCRIPTION));
        $this->assertSame(
            [
                'selector' => 'article',
                'entityIdAttribute' => 'id',
                'goTo' => false,
                'hrefAttribute' => 'href',
                'interactionPlacement' => ['position' => 'after', 'relativeTo' => '', 'deterministic' => false],
            ],
            $browser['entityConfig']
        );
        // Defect D6: only the default language is set; the detection settings stay.
        $this->assertSame('en', $browser['language']['default']);
        $this->assertTrue($browser['language']['enabled']);
        $this->assertSame('detectlanguage', $browser['language']['provider']);
        $this->assertSame(self::SECRET, $settings->load()->secret('translation', 'apiKey')->reveal());
        $this->assertSame('Be kind', $browser['moderation']['prompt']);
        $this->assertStringNotContainsString(self::SECRET, (string) wp_json_encode($response->body));
    }

    public function test_another_client_is_refused_with_the_documented_status(): void
    {
        $fixture = $this->fixture('client/quick-setup-unknown-cid');

        $response = $this->dispatcher()->dispatch($fixture);

        // §0.3, S3: a cid other than the site's is refused before any lookup; the original's 404 is unreachable.
        $fixture->status = 403;
        $fixture->responseBody = (object) ['success' => false, 'error' => 'Access denied to this client.'];
        ContractAssert::matches($fixture, $response);
        $this->assertFalse(get_option(OptionNames::DESCRIPTION));
    }

    public function test_a_request_without_a_placement_keeps_the_stored_one(): void
    {
        $this->logIn('administrator');

        $response = $this->call('PATCH', '/client/local/quick-setup', ['siteName' => 'Example', 'language' => 'es']);

        $this->assertSame(200, $response->get_status());
        $config = $this->body($response)['client']['config'];
        $this->assertTrue($config['entityConfig']['interactionPlacement']['deterministic'], 'Decision D17 stays.');
        $this->assertSame('es', $config['language']['default']);
        $this->assertSame('Example', $this->body($response)['client']['description']);
    }

    public function test_an_invalid_setup_changes_nothing(): void
    {
        $this->logIn('administrator');

        $long = $this->call('PATCH', '/client/local/quick-setup', ['siteName' => str_repeat('x', 51)]);
        $placement = $this->call('PATCH', '/client/local/quick-setup', [
            'siteName' => 'Example',
            'config' => ['entityConfig' => ['interactionPlacement' => ['position' => 'below']]],
        ]);

        $this->assertSame(400, $long->get_status());
        $this->assertSame('Description cannot exceed 50 characters', $long->get_data()['error']);
        $this->assertSame(400, $placement->get_status());
        $this->assertSame(
            'interactionPlacement.position must be either "before", "after", or "inside"',
            $placement->get_data()['error']
        );
        $this->assertFalse(get_option(OptionNames::DESCRIPTION));
        $this->assertFalse(get_option(OptionNames::SETTINGS));
    }

    public function test_only_administrators_run_the_setup(): void
    {
        $this->logIn('editor');

        $response = $this->call('PATCH', '/client/local/quick-setup', ['siteName' => 'Example']);

        $this->assertSame(403, $response->get_status());
        $this->assertSame('rest_forbidden', $response->get_data()['code']);
    }
}
