<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation\Toxicity;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Moderation\Toxicity\ToxicityProviders;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * The providers' timeout (specs/services.md §5.7): 5 s by default, a filtered value kept between 1 and 10 s.
 */
final class ToxicityProvidersTest extends TestCase
{
    public function testTheTimeoutIsKeptWithinItsBounds(): void
    {
        $this->assertSame(5.0, ToxicityProviders::timeout(5));
        $this->assertSame(2.5, ToxicityProviders::timeout('2.5'));
        $this->assertSame(1.0, ToxicityProviders::timeout(0));
        $this->assertSame(10.0, ToxicityProviders::timeout(60));
        $this->assertSame(5.0, ToxicityProviders::timeout(null));
        $this->assertSame(5.0, ToxicityProviders::timeout('slow'));
        $this->assertSame(5.0, ToxicityProviders::timeout(NAN));
    }

    public function testEveryProviderGetsTheTimeout(): void
    {
        $http = RecordedRemoteHttp::fixture('detoxifi-polite.json');
        $analysis = ToxicityProviders::analysis($http, 3);

        $analysis->analyze('Hi', 'en', ['enabled' => true, 'provider' => 'Detoxifi', 'url' => 'http://x.test']);
        $analysis->analyze('Hi', 'en', ['enabled' => true, 'provider' => 'Perspective', 'apiKey' => 'k']);

        $this->assertSame([3.0, 3.0], array_column($http->requests, 'timeout'));
    }
}
