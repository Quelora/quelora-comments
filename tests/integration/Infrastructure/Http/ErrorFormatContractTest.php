<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http;

use Quelora\Comments\Tests\Contract\Harness\ContractAssert;
use Quelora\Comments\Tests\Contract\Harness\Fixture;
use Quelora\Comments\Tests\Contract\Harness\RestDispatcher;

/**
 * Contract tests of the error formats (specs/public-api.md §2.7) against the golden fixtures, answered by the
 * foundation (tenant header, authentication) and by the controller helpers on the probe routes, which use the
 * paths of the recorded cases. Shape D (plain text) has no fixture: RateLimitTest covers it byte for byte.
 */
final class ErrorFormatContractTest extends HttpTestCase
{
    public function test_a_missing_client_id_answers_400_with_shape_b_before_any_other_check(): void
    {
        $cases = ['config/missing-client-id', 'health/missing-client-id', 'comments/create-missing-client-id'];
        foreach ($cases as $case) {
            $this->assertMatches($case, []);
        }
    }

    public function test_another_tenant_answers_403_with_shape_b(): void
    {
        $this->assertMatches('health/unknown-client-id', ['X-Client-Id' => 'QU-OTHER000-00000']);
    }

    public function test_a_missing_token_on_a_required_route_answers_401_with_shape_a(): void
    {
        foreach (['comments/create-unauthenticated', 'posts/like-unauthenticated'] as $case) {
            $this->assertMatches($case, ['X-Client-Id' => self::CLIENT_ID]);
        }
    }

    public function test_controller_validation_answers_with_shape_a(): void
    {
        $this->assertMatches('posts/thread-invalid-entity', ['X-Client-Id' => self::CLIENT_ID]);
    }

    public function test_errors_the_original_passed_to_its_error_handler_answer_with_shape_c(): void
    {
        $this->assertMatches('posts/nested-missing-comment-id', ['X-Client-Id' => self::CLIENT_ID]);
    }

    public function test_an_invalid_token_on_a_required_route_answers_401_instead_of_reaching_the_controller(): void
    {
        // Decision D4: the original let an invalid token through (validateToken returned {}), so the recorded case
        // failed later in the controller with 500. The plugin answers 401 with the original's (then unreachable)
        // message; widget change W3 keeps that from logging the user out of WordPress.
        $fixture = $this->fixture('comments/create-invalid-token');
        $this->assertSame(500, $fixture->status);

        $response = (new RestDispatcher())->dispatch(
            $fixture,
            ['ENTITY_2' => self::ENTITY],
            ['X-Client-Id' => self::CLIENT_ID, 'Authorization' => 'Bearer not.a.token']
        );

        $this->assertSame(401, $response->status);
        $this->assertEquals((object) ['message' => 'Invalid or expired token.'], $response->body);
    }

    /**
     * Dispatches the fixture's request and compares the answer with the recording.
     *
     * @param array<string, string> $headers
     */
    private function assertMatches(string $case, array $headers): void
    {
        $fixture = $this->fixture($case);
        $response = (new RestDispatcher())->dispatch($fixture, ['ENTITY' => self::ENTITY], $headers);

        ContractAssert::matches($fixture, $response);
    }

    private function fixture(string $case): Fixture
    {
        return Fixture::fromFile(dirname(__DIR__, 3) . '/contract/fixtures/public/' . $case . '.json');
    }
}
