<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Admin;

/**
 * One admin API request as the cloud adapter sees it, without WordPress: the route's cloud policy and path
 * template, the matched path parameters, the query and the JSON body (specs/cloud-mode.md §3.2). WordPress's checks
 * (login, nonce, capability, object check) have passed before one is built.
 *
 * @immutable
 */
final class AdminCall
{
    /**
     * @param string               $policy   The route's cloud policy (CloudPolicy).
     * @param string               $method   GET, POST, PUT, PATCH or DELETE.
     * @param string               $template The route's path under `/admin`, as a route regex (AdminRoute::$path).
     * @param array<string, mixed> $params   The path parameters.
     * @param array<string, mixed> $query    The query parameters.
     * @param array<string, mixed>|null $body The JSON body's fields; null when the request had none.
     */
    public function __construct(
        public string $policy,
        public string $method,
        public string $template,
        public array $params,
        public array $query,
        public ?array $body
    ) {
    }

    /**
     * A path parameter as text; `""` when absent.
     */
    public function param(string $name): string
    {
        $value = $this->params[$name] ?? '';

        return is_string($value) ? $value : '';
    }
}
