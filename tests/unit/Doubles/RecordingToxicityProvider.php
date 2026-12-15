<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Domain\Moderation\Toxicity\ToxicityProvider;

/**
 * A toxicity provider that answers fixed scores and records its calls.
 */
final class RecordingToxicityProvider implements ToxicityProvider
{
    /** @var list<array{string, string, array<string, mixed>}> */
    public array $calls = [];

    /**
     * @param array<string, float> $answer The scores of every call.
     */
    public function __construct(private array $answer)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function scores(string $text, string $language, array $credentials): array
    {
        $this->calls[] = [$text, $language, $credentials];

        return $this->answer;
    }
}
