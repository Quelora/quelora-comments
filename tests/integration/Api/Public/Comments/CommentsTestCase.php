<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Tests\Contract\Harness\ContractResponse;
use Quelora\Comments\Tests\Integration\Api\Public\Posts\PostsTestCase;

/**
 * The posts scenario (PostsTestCase) as the comments fixtures need it.
 *
 * The comments fixtures were recorded while that scenario was being built, so a few cases need the state of their
 * moment; the helpers here restore it (a fresh comment to edit, likes not yet given, a comment not yet deleted).
 * The recorded users had no avatar, and the original's `DEFAULT_LANGUAGE` was `es`: the test site has no avatars
 * and speaks Spanish, since comments carry the site's language (decision D13).
 */
abstract class CommentsTestCase extends PostsTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        add_filter('get_avatar_url', '__return_empty_string');
        add_filter('locale', static fn (): string => 'es_ES');
    }

    /**
     * Makes a comment one minute old, unedited and without likes: as `edit` found it, inside the edit window.
     */
    protected function fresh(string $name): void
    {
        $created = SqlDateTime::fromMilliseconds($this->clock->now - 60000);
        $this->updateComment($name, ['created_at' => $created, 'updated_at' => $created, 'likesCount' => 0]);
    }

    /**
     * Removes the scenario's comment likes: the like cases were recorded before anyone liked a comment.
     */
    protected function withoutCommentLikes(): void
    {
        $this->db()->delete($this->table(TableRegistry::PROFILE_LIKES), ['fk_type' => 'comment']);
        $this->updateComment('COMMENT_ID', ['likesCount' => 0]);
        $this->updateComment('REPLY_ID_2', ['likesCount' => 0]);
    }

    /**
     * Makes DELETE_ID visible and counted, as before its author deleted it.
     */
    protected function undeleted(): void
    {
        $this->updateComment('DELETE_ID', ['visible' => 1]);
        $this->db()->query(
            $this->db()->prepare(
                'UPDATE %i SET commentCount = commentCount + 1 WHERE _id = %s',
                $this->table(TableRegistry::POSTS),
                $this->post->id
            )
        );
        $this->addToProfile($this->user1['profile']->id, 'commentsCount', 1);
    }

    /**
     * Decision D90 for a new comment or reply: its `rankingScore` is the stored initial hot score, the baseline of 1
     * plus the author's trust over the gravity of a zero-hour-old comment, `(1 + log10(trust + 1)) / 2^1.8`, where
     * the recording shows the original's 0 (no baseline, a trust of 0). Checks it against the stored row, then puts
     * the 0 back.
     *
     * @return callable(ContractResponse): void
     */
    protected function withInitialHotScore(): callable
    {
        return function (ContractResponse $response): void {
            $comment = $response->body->comment;
            $row = $this->rowById((string) $comment->_id);
            $trust = (float) $row['trust_snapshot_initial_score'];
            $initial = (1 + log10(max($trust, 0) + 1)) / pow(2, 1.8);
            $this->assertEqualsWithDelta($initial, $comment->rankingScore, 1e-9, 'rankingScore of ' . $comment->_id);
            $this->assertEqualsWithDelta($initial, (float) $row['ranking_score'], 1e-9, 'ranking_score stored');
            $comment->rankingScore = 0;
        };
    }

    /**
     * Changes columns of a scenario comment.
     *
     * @param array<string, mixed> $columns
     */
    protected function updateComment(string $name, array $columns): void
    {
        $this->assertNotFalse(
            $this->db()->update($this->table(TableRegistry::COMMENTS), $columns, ['_id' => $this->vars[$name]])
        );
    }

    /**
     * A counter of a profile.
     */
    protected function profileCounter(string $profileId, string $column): int
    {
        return (int) $this->db()->get_var(
            $this->db()->prepare(
                'SELECT %i FROM %i WHERE _id = %s',
                $column,
                $this->table(TableRegistry::PROFILES),
                $profileId
            )
        );
    }

    /**
     * A counter of a comment.
     */
    protected function commentCounter(string $id, string $column): int
    {
        return (int) $this->rowById($id)[$column];
    }

    /**
     * The post's `commentCount` as stored now.
     */
    protected function postComments(): int
    {
        return $this->reload($this->post)->commentCount;
    }

    /**
     * Number of visible comments and replies of the post: what `commentCount` must equal (decision D6).
     */
    protected function visibleComments(): int
    {
        return (int) $this->db()->get_var(
            $this->db()->prepare(
                'SELECT COUNT(*) FROM %i WHERE post = %s AND visible = 1',
                $this->table(TableRegistry::COMMENTS),
                $this->post->id
            )
        );
    }

    /**
     * Number of likes stored for a comment: what its `likesCount` must equal.
     */
    protected function likesOf(string $id): int
    {
        return (int) $this->db()->get_var(
            $this->db()->prepare(
                "SELECT COUNT(*) FROM %i WHERE fk_type = 'comment' AND fk_id = %s",
                $this->table(TableRegistry::PROFILE_LIKES),
                $id
            )
        );
    }

    /**
     * Adds to a profile counter without side effects.
     */
    protected function addToProfile(string $profileId, string $column, int $delta): void
    {
        $this->db()->query(
            $this->db()->prepare(
                'UPDATE %i SET %i = %i + %d WHERE _id = %s',
                $this->table(TableRegistry::PROFILES),
                $column,
                $column,
                $delta,
                $profileId
            )
        );
    }

    /**
     * Marks a profile banned.
     */
    protected function ban(string $profileId): void
    {
        $this->db()->update($this->table(TableRegistry::PROFILES), ['isBanned' => 1], ['_id' => $profileId]);
    }

    /**
     * Sets the post's own configuration (JSON).
     */
    protected function configurePost(string $json): void
    {
        $this->db()->update($this->table(TableRegistry::POSTS), ['config' => $json], ['_id' => $this->post->id]);
    }

    /**
     * Activity rows, oldest first, in the columns the tests compare.
     *
     * @return list<array<string, mixed>>
     */
    protected function activities(): array
    {
        $rows = $this->db()->get_results(
            $this->db()->prepare(
                'SELECT action_type, profile_id, target_profile_id, target_type, target_id, target_author,
                    target_preview, references_entity, references_commentId, references_replyId
                FROM %i ORDER BY created_at, _id',
                $this->table(TableRegistry::ACTIVITIES)
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }
}
