<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

use Closure;
use Quelora\Comments\Domain\Identity\AuthenticatedUser;
use Quelora\Comments\Domain\Identity\AuthenticationFailure;
use Quelora\Comments\Domain\Identity\RequestAuthenticator;
use Quelora\Comments\Infrastructure\Http\Access\BlockList;
use Quelora\Comments\Infrastructure\Http\Captcha\CaptchaCheck;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateLimiting;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadLimiter;
use Throwable;
use WeakMap;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Runs a route's checks in the original's middleware order, then its controller (specs/public-api.md §2.3):
 * tenant header → rate limiters → authentication → captcha → controller. Before them, an optional gate may close the
 * API (cloud mode closes the site's own API, LocalApiGate, decision D96), and the block list refuses its addresses
 * (403, decision D140). After authentication, an anonymous request of a comment list counts against the read limits
 * (ReadLimiter, decision D140).
 *
 * The checks run in the permission callback, as WordPress requires of every route; a failed check answers with the
 * original's body through Rejection. Without a persistent object cache, the write limiter needs the user and so
 * runs right after authentication (decision D70); a request of a route that counts events is counted once its
 * answer is known, whether the captcha or the controller gave it (decision D88).
 *
 * The checks run once per request. WordPress calls the permission callbacks of the matched path again after the
 * answer, to fill its `Allow` header (`rest_send_allow_header`); running them again would count the request twice
 * against the limiters and send the captcha token to the provider a second time, where it is already spent. Those
 * calls get the first outcome.
 */
final class RequestPipeline
{
    /** The 403 body of a blocked address (shape A). */
    public const BLOCKED = 'Access from this address is blocked.';

    /**
     * The outcome of each checked request: admitted (the controller receives the user the permission callback
     * found) or the answer of the check that failed.
     *
     * @var WeakMap<WP_REST_Request<array<string, mixed>>, ApiRequest|WP_REST_Response>
     */
    private WeakMap $checked;

    /** @var Closure(): string */
    private Closure $ip;

    /** @var Closure(string): void */
    private Closure $report;

    /** @var (Closure(Route): ?WP_REST_Response)|null */
    private ?Closure $gate;

    /**
     * @param ClientHeader          $clientHeader  The tenant header check.
     * @param RateLimiting          $rateLimits    The limiters.
     * @param RequestAuthenticator  $authenticator The bearer token check.
     * @param CaptchaCheck          $captcha       The captcha check.
     * @param HttpCaching           $caching       Caching headers of the answer.
     * @param Closure(): string     $ip            The client address (ClientIp::current in production).
     * @param Closure(string): void $report        Receives a line about an unexpected exception (error_log).
     * @param (Closure(Route): ?WP_REST_Response)|null $gate The answer of a closed route, null when it is open;
     *                                                       null for an API that is always open.
     * @param BlockList|null        $blocks        The addresses refused; null for none.
     * @param ReadLimiter|null      $reads         The read limits of anonymous comment list reads; null for none.
     */
    public function __construct(
        private ClientHeader $clientHeader,
        private RateLimiting $rateLimits,
        private RequestAuthenticator $authenticator,
        private CaptchaCheck $captcha,
        private HttpCaching $caching,
        Closure $ip,
        Closure $report,
        ?Closure $gate = null,
        private ?BlockList $blocks = null,
        private ?ReadLimiter $reads = null
    ) {
        $this->checked = new WeakMap();
        $this->ip = $ip;
        $this->report = $report;
        $this->gate = $gate;
    }

    /**
     * The permission callback: true when every check passes, otherwise the failed check's answer as a Rejection.
     * A request already checked gets its first outcome.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function admit(WP_REST_Request $request, Route $route): bool|WP_Error
    {
        $result = $this->checked[$request] ?? null;
        if (null === $result) {
            $result = $this->safeCheck($request, $route);
            $this->checked[$request] = $result;
        }

        return $result instanceof WP_REST_Response ? Rejection::wrap($result) : true;
    }

    /**
     * The route callback: the controller's answer with its caching headers. An unexpected exception answers 500
     * with shape C and the production message, never the exception text.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function handle(WP_REST_Request $request, Route $route): WP_REST_Response
    {
        $admitted = $this->checked[$request] ?? $this->safeCheck($request, $route);
        if ($admitted instanceof WP_REST_Response) {
            return $admitted;
        }
        try {
            $response = ($route->handler)($admitted);
        } catch (Throwable $exception) {
            $this->reportFailure($exception, $route, 'answering');
            $response = ErrorResponse::internal();
        }
        $this->record($route, $admitted->user, $admitted->ip, $response);

        return $this->caching->apply($admitted, $route, $response);
    }

    /**
     * Counts the answered request for the rate limits (RateLimiting::record()). The answer is given whatever
     * happens: a failure to count is logged like the other unexpected exceptions.
     */
    private function record(Route $route, ?AuthenticatedUser $user, string $ip, WP_REST_Response $answer): void
    {
        try {
            $this->rateLimits->record($route, $user, $ip, $answer);
        } catch (Throwable $exception) {
            $this->reportFailure($exception, $route, 'counting');
        }
    }

    /**
     * check(), with an unexpected exception (a database error of a limiter, for example) answered as the controller's
     * are: 500 with shape C and the production message, never the exception text, which WordPress's fatal error
     * handler would otherwise print when errors are displayed.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function safeCheck(WP_REST_Request $request, Route $route): ApiRequest|WP_REST_Response
    {
        try {
            return $this->check($request, $route);
        } catch (Throwable $exception) {
            $this->reportFailure($exception, $route, 'checking');

            return ErrorResponse::internal();
        }
    }

    /**
     * The checks; returns the admitted request or the answer of the first check that failed.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function check(WP_REST_Request $request, Route $route): ApiRequest|WP_REST_Response
    {
        $refused = null === $this->gate ? null : ($this->gate)($route);
        if (null !== $refused) {
            return $refused;
        }
        $ip = ($this->ip)();
        if (null !== $this->blocks && $this->blocks->blocks($ip)) {
            $blocked = ErrorResponse::message(403, self::BLOCKED);
            $blocked->header('Cache-Control', 'no-store');

            return $blocked;
        }
        $refused = $this->clientHeader->check($request);
        if (null !== $refused) {
            return $refused;
        }
        $refused = $this->rateLimits->beforeAuthentication($route, $ip);
        if (null !== $refused) {
            return $refused;
        }
        $user = null;
        if (Route::AUTH_OPTIONAL === $route->auth) {
            $user = $this->authenticator->optional($request);
        } elseif (Route::AUTH_REQUIRED === $route->auth) {
            $user = $this->authenticator->required($request);
            if ($user instanceof AuthenticationFailure) {
                return $user->response();
            }
        }
        $refused = $this->rateLimits->afterAuthentication($route, $user, $ip);
        if (null !== $refused) {
            return $refused;
        }
        // Members and administrators keep the limits above; only anonymous list reads are counted (D140).
        if ($route->readLimited && null === $user && null !== $this->reads) {
            $refused = $this->reads->admit($ip);
            if (null !== $refused) {
                return $refused;
            }
        }
        if ($route->captcha) {
            $refused = $this->captcha->check($request, $ip);
            if (null !== $refused) {
                // The captcha provider may have been asked: the refusal counts as the request (decision D88).
                $this->record($route, $user, $ip, $refused);

                return $refused;
            }
        }

        return new ApiRequest($request, $user, $ip);
    }

    /**
     * Logs an unexpected exception: the class and place only, since exception messages may quote user input.
     */
    private function reportFailure(Throwable $exception, Route $route, string $stage): void
    {
        ($this->report)(sprintf(
            'Quelora Comments: %1$s at %2$s:%3$d %4$s %5$s %6$s',
            get_class($exception),
            $exception->getFile(),
            $exception->getLine(),
            $stage,
            $route->method,
            $route->path
        ));
    }
}
