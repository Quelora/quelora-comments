<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public;

use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Contract\Harness\ContractAssert;
use Quelora\Comments\Tests\Contract\Harness\RestDispatcher;

/**
 * `GET /health` (specs/public-api.md §7) against the golden fixtures.
 */
final class HealthContractTest extends PublicRoutesTestCase
{
    public function test_health_answers_as_recorded(): void
    {
        $fixture = $this->fixture('health/ok');

        $response = (new RestDispatcher())->dispatch($fixture, [], ['X-Client-Id' => self::CLIENT_ID]);

        ContractAssert::matches($fixture, $response);
        $this->assertSame(['status', 'uptime', 'timestamp', 'p2p_enabled'], array_keys((array) $response->body));
        $this->assertSame($this->clock->now, $response->body->timestamp);
    }

    public function test_the_tenant_header_is_still_checked(): void
    {
        $missing = $this->fixture('health/missing-client-id');
        ContractAssert::matches($missing, (new RestDispatcher())->dispatch($missing, [], []));

        $unknown = $this->fixture('health/unknown-client-id');
        ContractAssert::matches(
            $unknown,
            (new RestDispatcher())->dispatch($unknown, [], ['X-Client-Id' => 'QU-OTHER000-00000'])
        );
    }

    public function test_local_mode_is_accepted(): void
    {
        $this->assertSame(200, $this->dispatch('GET', '/health', ['X-Client-Id' => ClientId::LOCAL])->get_status());
    }

    public function test_no_limiter_runs_even_with_a_persistent_cache(): void
    {
        $this->usePersistentCache();

        // Past both the strict (10 in 2 s) and the global (600 a minute) limits, all at the same instant.
        for ($i = 1; $i <= 601; ++$i) {
            $this->assertSame(200, $this->dispatch('GET', '/health')->get_status(), 'Request ' . $i);
        }
    }

    public function test_a_site_without_a_client_id_gets_one_on_its_first_request(): void
    {
        delete_option(OptionNames::CLIENT_ID);
        $this->newRequest();

        $first = $this->dispatch('GET', '/health', ['X-Client-Id' => 'QU-OTHER000-00000']);

        $this->assertSame(403, $first->get_status());
        $created = get_option(OptionNames::CLIENT_ID);
        $this->assertIsString($created);
        $this->assertTrue(ClientId::isValid($created));

        $this->newRequest();
        $this->assertSame(200, $this->dispatch('GET', '/health', ['X-Client-Id' => $created])->get_status());
    }
}
