<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Contract;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Tests\Contract\Harness\ContractAssert;
use Quelora\Comments\Tests\Contract\Harness\ContractResponse;
use Quelora\Comments\Tests\Contract\Harness\Envelope;
use Quelora\Comments\Tests\Contract\Harness\Fixture;

/**
 * Covers the status, envelope and body checks of a contract comparison.
 */
final class ContractAssertTest extends TestCase
{
    private string $file = '';

    protected function tearDown(): void
    {
        if ('' !== $this->file && is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testAMatchingPlainResponseHasNoDifferences(): void
    {
        $fixture = $this->fixture('compressed', '{"comments":[],"entity":"<oid:1>"}');
        $body = $this->json('{"entity":"65f0a1b2c3d4e5f6a7b8c9d0","comments":[]}');
        $response = new ContractResponse(200, Envelope::PLAIN, $body);

        self::assertSame([], ContractAssert::differences($fixture, $response));
    }

    public function testReportsStatusAndEnvelope(): void
    {
        $fixture = $this->fixture('plain', '{"ok":true}');
        $response = new ContractResponse(500, Envelope::COMPRESSED, $this->json('{"ok":true}'));

        self::assertSame(
            ['status: expected 200, got 500', 'envelope: expected plain, got compressed'],
            ContractAssert::differences($fixture, $response)
        );
    }

    public function testFlagsBodiesTheWidgetWouldUnwrap(): void
    {
        $unwrapped = $this->fixture('compressed', '{"data":[1],"total":1}');
        $withPosts = $this->fixture('compressed', '{"data":[1],"posts":[]}');
        $wasPlain = $this->fixture('plain', '{"data":[1]}');
        $admin = $this->fixture('compressed', '{"data":[1],"total":1}', 'admin');

        self::assertTrue(ContractAssert::widgetWouldUnwrap($unwrapped));
        self::assertFalse(ContractAssert::widgetWouldUnwrap($withPosts));
        self::assertFalse(ContractAssert::widgetWouldUnwrap($wasPlain));
        self::assertFalse(ContractAssert::widgetWouldUnwrap($admin), 'The admin UI passes plain bodies through.');
        $response = new ContractResponse(200, Envelope::PLAIN, $this->json('{"data":[1],"total":1}'));
        self::assertStringStartsWith(
            'envelope: the recorded body has a top-level "data" key',
            ContractAssert::differences($unwrapped, $response)[0]
        );
    }

    private function fixture(string $envelope, string $body, string $api = 'public'): Fixture
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'quelora-fixture-');
        file_put_contents($this->file, sprintf(
            '{"case":"unit/case","request":{"api":"%s","method":"GET","path":"/x"},'
            . '"response":{"status":200,"envelope":"%s","body":%s}}',
            $api,
            $envelope,
            $body
        ));

        return Fixture::fromFile($this->file);
    }

    private function json(string $text): mixed
    {
        return json_decode($text, false, 512, JSON_THROW_ON_ERROR);
    }
}
