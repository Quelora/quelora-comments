<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Tests\Integration\Api\Public\PublicRoutesTestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * A body that is not JSON answers as Express's body parser made the original answer, before the tenant header,
 * rate limit and token checks (the parser ran first there).
 */
final class MalformedJsonTest extends PublicRoutesTestCase
{
    public function test_malformed_json_answers_400_before_every_other_check(): void
    {
        // No client id and no token: either would answer first if the body were read later.
        $response = $this->post('/quelora/v1/comments/' . self::ENTITY . '/comment', '{"text": "unterminated');

        $this->assertSame(400, $response->get_status());
        $this->assertSame(
            ['error' => ['message' => 'Internal Server Error', 'status' => 400]],
            $this->body($response)
        );
    }

    public function test_other_namespaces_keep_the_wordpress_error(): void
    {
        $response = $this->post('/wp/v2/posts', '{"title": ');

        $this->assertSame('rest_invalid_json', $this->body($response)['code']);
    }

    /**
     * Dispatches a POST with a raw JSON body.
     */
    private function post(string $route, string $body): WP_REST_Response
    {
        $request = new WP_REST_Request('POST', $route);
        $request->set_header('Content-Type', 'application/json');
        $request->set_body($body);

        return rest_do_request($request);
    }
}
