<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Http;

use Closure;
use Quelora\Comments\Cloud\Connection\CloudConnection;
use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;

/**
 * Builds a CloudClient for a connection, the saved one or one being connected. Building calls nothing.
 */
final class CloudClients
{
    /** @var Closure(): float */
    private Closure $timer;

    /**
     * @param RemoteHttp        $http   WordPress's HTTP API.
     * @param CloudSigner       $signer Signs requests.
     * @param CloudStatus       $status Records calls.
     * @param CloudDevOverrides $dev    Whether private hosts and the integration-token stopgap are accepted.
     * @param Closure(): float  $timer  Returns the current time in seconds.
     */
    public function __construct(
        private RemoteHttp $http,
        private CloudSigner $signer,
        private CloudStatus $status,
        private CloudDevOverrides $dev,
        Closure $timer
    ) {
        $this->timer = $timer;
    }

    /**
     * A client of the connection.
     */
    public function of(CloudConnection $connection): CloudClient
    {
        return new CloudClient(
            $this->http,
            $connection,
            $this->signer,
            $this->status,
            $this->timer,
            !$this->dev->honoured(),
            $this->dev->allowIntegrationJwt()
        );
    }

    /**
     * The signer, for the connection test's widget token.
     */
    public function signer(): CloudSigner
    {
        return $this->signer;
    }
}
