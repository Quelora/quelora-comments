<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Seo;

use Quelora\Comments\Domain\Posts\CommentCount;
use Quelora\Comments\Domain\Posts\CommentCountSource;
use Quelora\Comments\Infrastructure\Settings\ClientId;

/**
 * The comment counts of WordPress posts in cloud mode (task 3.15): the `total` of each post's snapshot of the cloud's
 * public thread (CloudThreadSnapshots, the cloud's `commentCount`), up to a day old.
 *
 * Nothing here calls the cloud. The public `GET /posts/stats` would answer the counts, but it adds a view to every post
 * it is asked about (specs/cloud-mode.md §6.2), and the local `quelora_posts` counters stopped at the switch (decision
 * D96). A post without a snapshot (no page view in the last day) is absent: the posts list then shows "—" and themes
 * keep WordPress's own count. The snapshots of a page of posts are read in one query (none with a persistent object
 * cache). Counts in cloud mode do not link to the admin app: its posts there are the cloud's, whose ids the site does
 * not keep.
 */
final class CloudCommentCounts implements CommentCountSource
{
    /**
     * @param CloudThreadSnapshots $snapshots The snapshots.
     * @param ClientId             $clientId  The site's `cid`, which a snapshot must have been taken for.
     */
    public function __construct(private CloudThreadSnapshots $snapshots, private ClientId $clientId)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function counts(array $postIds): array
    {
        $this->snapshots->prime($postIds);
        $cid = $this->clientId->current();
        $counts = [];
        foreach ($postIds as $postId) {
            $snapshot = $this->snapshots->find($postId, $cid);
            if (null !== $snapshot) {
                $counts[$postId] = new CommentCount($snapshot['total']);
            }
        }

        return $counts;
    }
}
