<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository;

use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Shares\ShareRecord;

/**
 * Covers `quelora_profile_shares` and the share counters, logged in and anonymous (§6.3, §12.1).
 */
final class ShareRepositoryTest extends RepositoryTestCase
{
    public function test_a_logged_in_share_counts_on_the_post_and_the_profile(): void
    {
        $post = $this->makePost();
        $alice = $this->makeProfile('alice');

        $this->assertSame(1, $this->shares()->share($alice->id, $post->id));
        $this->assertSame(2, $this->shares()->share($alice->id, $post->id), 'Every click is a share.');

        $this->assertSame(2, $this->counter('quelora_profiles', 'sharesCount', $alice->id));
        $this->assertSame(2, $this->countRows('quelora_profile_shares', 'post_id', $post->id));
    }

    public function test_an_anonymous_share_counts_only_on_the_post(): void
    {
        $post = $this->makePost();

        $this->assertSame(1, $this->shares()->share(null, $post->id));

        $this->assertSame(0, $this->countRows('quelora_profile_shares', 'post_id', $post->id));
        $this->assertNull($this->shares()->share(null, $this->ids->generate()), 'An unknown post gives null.');
    }

    public function test_deleting_a_share_decrements_the_profile_but_keeps_the_post_total(): void
    {
        $post = $this->makePost();
        $alice = $this->makeProfile('alice');
        $this->shares()->share($alice->id, $post->id);
        $share = $this->shares()->pageByProfile($alice->id, null, 1)[0];

        $this->assertTrue($this->shares()->delete($share));
        $this->assertFalse($this->shares()->delete($share));

        $this->assertSame(0, $this->counter('quelora_profiles', 'sharesCount', $alice->id));
        $this->assertSame(1, $this->counter('quelora_posts', 'sharesCount', $post->id));
        $this->assertNull($this->shares()->findById($share->id));
    }

    public function test_the_primary_key_is_unique(): void
    {
        $post = $this->makePost();
        $alice = $this->makeProfile('alice');
        $share = new ShareRecord($this->ids->generate(), $alice->id, $post->id, $this->now());
        $this->shares()->insert($share);

        try {
            $this->shares()->insert($share);
            $this->fail('Expected a duplicate.');
        } catch (DuplicateRow $duplicate) {
            $this->assertSame('PRIMARY', $duplicate->key());
        }

        $this->assertEquals($share, $this->shares()->findById($share->id));
        $this->assertSame(1, $this->counter('quelora_posts', 'sharesCount', $post->id));
        $this->assertSame(1, $this->counter('quelora_profiles', 'sharesCount', $alice->id));
    }

    public function test_counters_match_the_recount_formulas(): void
    {
        $post = $this->makePost();
        $alice = $this->makeProfile('alice');
        $this->shares()->share($alice->id, $post->id);
        $this->shares()->share(null, $post->id);
        $this->shares()->share($alice->id, $post->id);

        $this->assertSame(3, $this->counter('quelora_posts', 'sharesCount', $post->id));
        $this->assertCountersMatchRecount([$post->id], [$alice->id], []);
    }
}
