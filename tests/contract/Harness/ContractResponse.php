<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Contract\Harness;

/**
 * What the plugin answered to a fixture's request, as the widget would decode it.
 */
final class ContractResponse
{
    /**
     * @param int    $status   HTTP status.
     * @param string $envelope Envelope type found in the body ("plain" or "compressed").
     * @param mixed  $body     Decoded JSON body, expanded when it was compressed, not yet normalized.
     */
    public function __construct(
        public int $status,
        public string $envelope,
        public mixed $body
    ) {
    }
}
