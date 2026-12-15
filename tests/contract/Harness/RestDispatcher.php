<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Contract\Harness;

use InvalidArgumentException;
use UnexpectedValueException;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Sends a fixture's request to the plugin in-process with rest_do_request() and decodes the answer.
 *
 * It follows WP_REST_Server::serve_request() where that matters for a contract: the request headers are visible in
 * $_SERVER, the current user is determined again (`determine_current_user`), `rest_authentication_errors` runs
 * before dispatching, and `rest_post_dispatch` runs after it. The response goes through wp_json_encode() and
 * json_decode() exactly as it would over HTTP, so the comparison sees what the widget sees (for example, an empty
 * PHP array becomes `[]`, never `{}`).
 */
final class RestDispatcher
{
    /**
     * Route prefixes by fixture API, under /wp-json (docs/product.md, specs/admin-api.md).
     */
    private const BASES = [
        'public' => '/quelora/v1',
        'admin' => '/quelora/v1/admin',
    ];

    /**
     * @param array<string, callable(WP_REST_Request<array<string, mixed>>): void> $authenticators
     *        Prepare a request for each fixture auth type other than "none": add a token or a nonce header (seen by
     *        authentication filters through $_SERVER), or log a user in with wp_set_current_user(). Before each
     *        dispatch the current user is cleared, so WordPress determines it again as it does for an HTTP request.
     */
    public function __construct(private array $authenticators = [])
    {
    }

    /**
     * Dispatches the fixture's request with its variables filled in.
     *
     * @param array<string, string> $variables Values for the `{{NAME}}` placeholders of the request template.
     * @param array<string, string> $headers   Request headers the recorder sent but the fixture does not store, such
     *                                         as `X-Client-Id` (every public request except the
     *                                         `*-missing-client-id` cases) or an invalid `Authorization`.
     */
    public function dispatch(Fixture $fixture, array $variables = [], array $headers = []): ContractResponse
    {
        if (!isset(self::BASES[$fixture->api])) {
            throw new InvalidArgumentException(sprintf('Unknown API "%s" in %s', $fixture->api, $fixture->case));
        }

        $path = Fixture::fill($fixture->path, $variables);
        $request = new WP_REST_Request($fixture->method, self::BASES[$fixture->api] . (string) $path);

        if (null !== $fixture->query) {
            $query = [];
            foreach (get_object_vars(Fixture::fill($fixture->query, $variables)) as $name => $value) {
                $query[(string) $name] = self::queryValue($value, (string) $name, $fixture->case);
            }
            $request->set_query_params($query);
        }
        foreach ($headers as $name => $value) {
            $request->set_header($name, $value);
        }
        if (null !== $fixture->body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode(Fixture::fill($fixture->body, $variables)));
        }

        // Built first: rest_api_init callbacks may ask for the current user, which must not be settled before the
        // request's own headers are in place.
        $server = rest_get_server();
        $savedServer = $_SERVER;
        try {
            // Forget the user of the previous dispatch: the next wp_get_current_user() runs determine_current_user.
            $GLOBALS['current_user'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
            if ('none' !== $fixture->auth) {
                if (!isset($this->authenticators[$fixture->auth])) {
                    throw new InvalidArgumentException(
                        sprintf('No authenticator for auth "%s" (%s)', $fixture->auth, $fixture->case)
                    );
                }
                ($this->authenticators[$fixture->auth])($request);
            }
            foreach ($request->get_headers() as $name => $values) {
                // Header names arrive canonicalized (`content_type`); PHP stores these two without the HTTP_ prefix.
                $key = strtoupper((string) $name);
                $_SERVER[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_' . $key]
                    = implode(',', $values);
            }
            // As in serve_request(): authentication errors (an invalid token, a missing nonce) answer instead of the
            // route, and rest_post_dispatch runs on the response either way.
            $authentication = $server->check_authentication();
            $response = is_wp_error($authentication)
                ? rest_convert_error_to_response($authentication)
                : rest_do_request($request);
            $response = apply_filters('rest_post_dispatch', $response, $server, $request);
        } finally {
            $_SERVER = $savedServer;
        }
        if (!$response instanceof WP_REST_Response) {
            throw new UnexpectedValueException(
                sprintf('rest_post_dispatch returned no response for %s', $fixture->case)
            );
        }
        $data = $server->response_to_data($response, false);
        $json = wp_json_encode($data);
        $body = json_decode(false === $json ? 'null' : $json, false, 512, JSON_THROW_ON_ERROR);
        [$envelope, $expanded] = Envelope::expand($body);

        return new ContractResponse($response->get_status(), $envelope, $expanded);
    }

    /**
     * Converts a query template value the way the recorder does (`String(v)` in JavaScript), so both sides send the
     * same text: booleans become "true"/"false", null "null", lists are joined with commas.
     *
     * @param mixed $value A value decoded from the fixture's JSON.
     */
    private static function queryValue(mixed $value, string $name, string $case): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (null === $value) {
            return 'null';
        }
        if (is_string($value) || is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            // Array.prototype.toString(): items joined with commas, null items as empty strings.
            $items = array_map(
                static fn (mixed $item): string => null === $item ? '' : self::queryValue($item, $name, $case),
                $value
            );

            return implode(',', $items);
        }

        throw new InvalidArgumentException(
            sprintf('Query parameter "%s" of %s is an object; write it as a JSON string', $name, $case)
        );
    }
}
