<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Cloud;

use Closure;
use Quelora\Comments\Cloud\Admin\AdminAnswer;
use Quelora\Comments\Cloud\Admin\AdminCall;
use Quelora\Comments\Cloud\Admin\CloudAdminProxy;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Decides, for each admin request, whether the local controller or the cloud adapter answers
 * (specs/cloud-mode.md §3.1 item 2): in cloud mode every route but the LOCAL ones goes to the adapter, and a route
 * without a policy is refused; in local and migrating mode nothing changes. Runs after WordPress's checks (the
 * permission callback), so login, nonce, capability and object check come first in both modes.
 */
final class CloudAdminDispatch
{
    /** @var Closure(): CloudAdminProxy */
    private Closure $proxy;

    /**
     * @param CloudMode                  $mode  The site's mode.
     * @param Closure(): CloudAdminProxy $proxy Builds the adapter for one request (only in cloud mode).
     */
    public function __construct(private CloudMode $mode, Closure $proxy)
    {
        $this->proxy = $proxy;
    }

    /**
     * The adapter's answer, or null when the local controller answers.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function answer(AdminRoute $route, WP_REST_Request $request): ?WP_REST_Response
    {
        if (CloudMode::CLOUD !== $this->mode->current() || CloudPolicy::LOCAL === $route->cloud) {
            return null;
        }
        // A route without a policy is refused before anything is read.
        $answer = null === $route->cloud ? AdminAnswer::error(501, CloudAdminProxy::NOT_AVAILABLE) : ($this->proxy)()
            ->answer(new AdminCall(
                $route->cloud,
                $route->method,
                $route->path,
                $request->get_url_params(),
                $request->get_query_params(),
                // A JSON object on writes (`{}` when the request had none, as Express's `req.body`); none on reads.
                'GET' === $route->method ? null : Input::body($request)
            ));
        $response = new WP_REST_Response($answer->body, $answer->status);
        foreach ($answer->headers as $name => $value) {
            $response->header($name, $value);
        }

        return $response;
    }
}
