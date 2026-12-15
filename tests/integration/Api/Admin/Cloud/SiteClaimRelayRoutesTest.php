<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Cloud;

use Quelora\Comments\Cloud\SiteVerification\SiteVerification;
use Quelora\Comments\Frontend\SiteVerificationProof;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;

/**
 * The site claim the cloud relays for an existing tenant (decision D156, bridge contract point 21), as the loaded
 * plugin reads it on Test connection over WordPress's HTTP API and the mock cloud: a pending claim is served in place
 * of a pasted token, `pending: false` and a refused key stop it, an unreachable cloud changes nothing.
 */
final class SiteClaimRelayRoutesTest extends CloudModeTestCase
{
    private const PASTED = 'pastedTokenAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    private const RELAYED = 'relayed_Token-BBBBBBBBBBBBBBBBBBBBBBBBBBBB';

    private const ROUTE = '/v1/integration/site-verification';

    public function set_up(): void
    {
        parent::set_up();
        update_option(OptionNames::MODE, 'local');
        $this->logIn('administrator');
        $pasted = $this->call('PUT', '/settings/site-verification', ['token' => self::PASTED]);
        $this->assertSame(200, $pasted->get_status());
        $this->cloud->requests = [];
    }

    public function tear_down(): void
    {
        delete_option(OptionNames::SITE_VERIFICATION);
        parent::tear_down();
    }

    public function test_a_pending_claim_is_relayed_and_served(): void
    {
        $this->cloud->siteClaim = ['token' => self::RELAYED, 'expiresAt' => gmdate('Y-m-d\TH:i:s.v\Z', time() + 7200)];

        $tested = $this->call('POST', '/cloud/test');
        $shown = $this->body($this->call('GET', '/settings/site-verification'))['siteVerification'];

        $this->assertSame(200, $tested->get_status());
        $this->assertCount(1, $this->cloud->requestsTo(self::ROUTE));
        $this->assertSame('relayed', $shown['status']);
        $this->assertSame(self::RELAYED, $shown['token']);
        $this->assertEqualsWithDelta(time() + 7200, $shown['expiresAt'], 5);
        $this->assertSame(self::PASTED, $shown['pasted']['token'], 'The pasted token is kept underneath.');
        $this->assertSame(self::RELAYED . "\n", $this->served());
        $this->assertStringNotContainsString(
            self::RELAYED,
            (string) wp_json_encode(get_option(OptionNames::CLOUD_STATUS)),
            'The cloud status never records the token.'
        );
    }

    public function test_no_pending_claim_stops_the_relayed_token(): void
    {
        $this->cloud->siteClaim = ['token' => self::RELAYED, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 7200)];
        $this->call('POST', '/cloud/test');
        $this->cloud->siteClaim = null;
        $this->cloud->requests = [];

        $this->call('POST', '/cloud/test');

        $this->assertSame([], $this->cloud->requestsTo(self::ROUTE), 'whoami said no claim is pending.');
        $this->assertSame('pasted', $this->status());
        $this->assertSame(self::PASTED . "\n", $this->served());
    }

    public function test_not_pending_from_the_route_stops_the_relayed_token(): void
    {
        $this->relayed();
        $this->cloud->whoamiWithoutSiteClaim = true;

        $this->call('POST', '/cloud/test');

        $this->assertCount(1, $this->cloud->requestsTo(self::ROUTE));
        $this->assertSame('pasted', $this->status());
    }

    public function test_a_refused_key_stops_the_relayed_token_only(): void
    {
        foreach (
            [
                [401, ['success' => false, 'code' => 'site_key_invalid', 'message' => 'Invalid site key']],
                [403, ['success' => false, 'code' => 'site_key_scope', 'message' => 'Wrong client']],
            ] as [$status, $body]
        ) {
            $this->relayed();
            $this->cloud->siteClaim = ['token' => self::RELAYED, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 60)];
            $this->cloud->siteClaimFailure = [$status, $body];

            $this->call('POST', '/cloud/test');

            $this->assertSame('pasted', $this->status(), (string) $status);
            $this->assertSame(self::PASTED . "\n", $this->served());
        }
    }

    public function test_an_unavailable_cloud_changes_nothing(): void
    {
        $this->relayed();
        $this->cloud->siteClaim = ['token' => self::RELAYED, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 60)];
        $this->cloud->siteClaimFailure = [503, ['success' => false, 'message' => 'Service unavailable']];

        $this->call('POST', '/cloud/test');

        $this->assertSame('relayed', $this->status());
    }

    public function test_a_cloud_that_cannot_be_reached_changes_nothing(): void
    {
        $this->relayed();
        $this->cloud->unreachable();

        $this->call('POST', '/cloud/test');

        $this->assertSame('relayed', $this->status());
        $this->assertSame(self::RELAYED . "\n", $this->served());
    }

    /**
     * A relayed token, stored as the relay stores it.
     */
    private function relayed(): void
    {
        (new SiteVerification(new WordPressOptionStore(), static fn (): int => time()))
            ->relay(self::RELAYED, time() + 3600);
        $this->assertSame('relayed', $this->status());
    }

    /**
     * The status the Cloud tab shows.
     */
    private function status(): string
    {
        return (string) $this->body($this->call('GET', '/settings/site-verification'))['siteVerification']['status'];
    }

    /**
     * The body of the proof file.
     */
    private function served(): ?string
    {
        $proof = new SiteVerificationProof(
            new SiteVerification(new WordPressOptionStore(), static fn (): int => time()),
            static fn (): string => '/'
        );

        return $proof->answer('GET', SiteVerificationProof::FILE)['body'] ?? null;
    }
}
