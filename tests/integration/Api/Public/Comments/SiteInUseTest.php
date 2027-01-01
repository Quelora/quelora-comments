<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostCommentCounts;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

/**
 * Whether a site has a number of comments, which the admin app asks before its line about a review.
 */
final class SiteInUseTest extends CommentsTestCase
{
    public function test_the_sites_comments_and_replies_count_up_to_the_number_asked(): void
    {
        global $wpdb;
        $tables = new TableRegistry($wpdb->prefix);
        $counts = new PostCommentCounts($wpdb, $tables);
        $this->fresh('COMMENT_ID');
        $now = (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i', $tables->name(TableRegistry::COMMENTS))
        );

        $this->assertGreaterThan(0, $now);
        $this->assertTrue($counts->atLeast($now));
        $this->assertFalse($counts->atLeast($now + 1));

        $wpdb->query($wpdb->prepare('DELETE FROM %i', $tables->name(TableRegistry::COMMENTS)));
        $this->assertFalse($counts->atLeast(1));
    }
}
