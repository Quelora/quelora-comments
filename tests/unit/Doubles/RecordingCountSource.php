<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Domain\Posts\CommentCount;
use Quelora\Comments\Domain\Posts\CommentCountSource;
use Quelora\Comments\Infrastructure\Database\DatabaseError;

/**
 * A comment count source that answers from an array and records each call's post ids; it can fail as a database does.
 */
final class RecordingCountSource implements CommentCountSource
{
    /** @var list<list<int>> */
    public array $calls = [];

    /** Whether the next calls fail. */
    public bool $fail = false;

    /**
     * @param array<int, CommentCount> $known The counts it knows, by post id.
     */
    public function __construct(private array $known)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function counts(array $postIds): array
    {
        if ($this->fail) {
            throw new DatabaseError('Could not read from wp_quelora_posts: gone away');
        }
        $this->calls[] = $postIds;

        return array_intersect_key($this->known, array_flip($postIds));
    }
}
