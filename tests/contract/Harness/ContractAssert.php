<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Contract\Harness;

use PHPUnit\Framework\Assert;

/**
 * Compares a plugin response with a golden fixture and fails with a readable diff.
 */
final class ContractAssert
{
    /**
     * Envelope the plugin must answer with: it never compresses responses (stage 0, task 0.5). The fixture records
     * the original's envelope for reference only; its body is stored expanded, so bodies compare directly.
     */
    public const PLUGIN_ENVELOPE = Envelope::PLAIN;

    /**
     * Lists every difference between the fixture and the response; empty when they match.
     *
     * @param array<string, string> $context Run literals masked by the normalizer (FIXTURE_EMAIL, RUN, CID).
     * @return list<string>
     */
    public static function differences(Fixture $fixture, ContractResponse $response, array $context = []): array
    {
        $differences = [];
        if ($fixture->status !== $response->status) {
            $differences[] = sprintf('status: expected %d, got %d', $fixture->status, $response->status);
        }
        if (self::PLUGIN_ENVELOPE !== $response->envelope) {
            $differences[] = sprintf('envelope: expected %s, got %s', self::PLUGIN_ENVELOPE, $response->envelope);
        }
        if (self::widgetWouldUnwrap($fixture)) {
            $differences[] = 'envelope: the recorded body has a top-level "data" key and no "posts" key; the widget '
                . 'unwraps "data" from a plain response, so answering this body plain changes what the widget sees';
        }
        $actual = (new Normalizer($context))->normalize($response->body);
        foreach (JsonDiff::compare($fixture->responseBody, $actual, 'body') as $line) {
            $differences[] = $line;
        }

        return $differences;
    }

    /**
     * Whether the widget would read a plain copy of this fixture's body differently from the original response.
     *
     * The widget worker (quelora-comments-widget, js/worker/queloraWorker.js) expands `{data, dictionary}` and then
     * replaces the response with its `data` member whenever that member is an object (arrays included) and there is
     * no `posts` member, for plain responses too. A compressed original whose expanded body itself has such a
     * `data` member is unwrapped once; the same body answered plain would be unwrapped one level deeper.
     */
    public static function widgetWouldUnwrap(Fixture $fixture): bool
    {
        $body = $fixture->responseBody;

        // Only the widget unwraps: the admin UI passes plain bodies through (specs/admin-api.md §0.5).
        return 'public' === $fixture->api
            && Envelope::COMPRESSED === $fixture->envelope
            && $body instanceof \stdClass
            && property_exists($body, 'data')
            && (is_array($body->data) || $body->data instanceof \stdClass)
            && !property_exists($body, 'posts');
    }

    /**
     * Asserts that the response matches the fixture, listing every difference on failure.
     *
     * @param array<string, string> $context Run literals masked by the normalizer.
     */
    public static function matches(Fixture $fixture, ContractResponse $response, array $context = []): void
    {
        $differences = self::differences($fixture, $response, $context);
        Assert::assertSame(
            [],
            $differences,
            sprintf(
                "Response does not match fixture %s (%s %s):\n  %s\n",
                $fixture->case,
                $fixture->method,
                $fixture->path,
                implode("\n  ", $differences)
            )
        );
    }
}
