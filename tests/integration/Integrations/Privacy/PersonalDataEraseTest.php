<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Integrations\Privacy;

use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\AuthorId;
use Quelora\Comments\Integrations\Privacy\PrivacyTools;

/**
 * The personal data eraser (stage 4.9): what it removes, rewrites and keeps, table by table, and that it is paged,
 * idempotent and leaves other members and the guests' placeholder alone.
 */
final class PersonalDataEraseTest extends PrivacyTestCase
{
    public function test_no_table_keeps_the_members_personal_data(): void
    {
        $this->buildScenario();
        foreach ($this->personalData() as $word) {
            $this->assertStringContainsString($word, implode("\n", $this->snapshot()), "The scenario stores {$word}.");
        }

        $responses = $this->erase(self::EMAIL);

        $this->assertTrue($responses[0]['items_removed']);
        $this->assertFalse(end($responses)['items_retained']);
        $this->assertSame([], end($responses)['messages']);
        foreach (self::TABLES as $base) {
            $rows = $this->dump($base);
            foreach ($this->personalData() as $word) {
                $this->assertStringNotContainsString($word, $rows, "{$base} still holds {$word}.");
            }
        }
    }

    public function test_the_social_accounts_are_removed_with_the_profile(): void
    {
        $this->buildScenario();
        $this->assertFalse((new SocialAccountStore())->read($this->memberUser)->isEmpty());

        $this->erase(self::EMAIL);

        $this->assertFalse(get_user_option(SocialAccountStore::OPTION, $this->memberUser));
    }

    public function test_the_profile_stays_as_an_anonymous_placeholder(): void
    {
        $this->buildScenario();

        $this->erase(self::EMAIL);

        $erased = $this->reload($this->member);
        $this->assertTrue($erased->isDeleted);
        $this->assertSame(AuthorId::erased($this->member->id), $erased->author);
        $this->assertMatchesRegularExpression('/^user(\d{4})?$/D', $erased->name);
        $this->assertNull($erased->givenName);
        $this->assertNull($erased->familyName);
        $this->assertNull($erased->email);
        $this->assertNull($erased->picture);
        $this->assertNull($erased->background);
        $this->assertNull($erased->locale);
        $this->assertNull($erased->wpUserId);
        $this->assertFalse($erased->settings->notificationsEmail);
        $this->assertFalse($erased->settings->notificationsWeb);
        $this->assertSame(
            [0, 0, 0, 0, 0],
            [
                $erased->commentsCount,
                $erased->likesCount,
                $erased->bookmarksCount,
                $erased->sharesCount,
                $erased->blockedCount,
            ]
        );
        $this->assertNull((new UserProfiles($this->profiles()))->find($this->memberUser), 'Nothing leads back to it.');
    }

    public function test_comments_become_placeholders_and_replies_stay(): void
    {
        $this->buildScenario();

        $this->erase(self::EMAIL);

        $erasedAuthor = AuthorId::erased($this->member->id);
        foreach ($this->mine as $key => $comment) {
            $stored = $this->comments()->findById($comment->id);
            $this->assertNotNull($stored, "The row of {$key} stays: the thread keeps its shape.");
            $this->assertFalse($stored->visible, $key);
            $this->assertSame('This comment was removed.', $stored->text, $key);
            $this->assertSame($erasedAuthor, $stored->author, $key);
            $this->assertSame($this->member->id, $stored->profileId, $key);
            $this->assertNull($stored->toxicityScore, $key);
            $this->assertNull($stored->toxicityScores, $key);
            $this->assertSame($comment->parent, $stored->parent, $key);
            $this->assertSame($comment->root, $stored->root, $key);
        }
        $this->assertSame('moderator', $this->comments()->findById($this->mine['hidden']->id)?->hiddenBy);
        $this->assertSame('author', $this->comments()->findById($this->mine['top']->id)?->hiddenBy);

        foreach ($this->theirs as $key => $comment) {
            $stored = $this->comments()->findById($comment->id);
            $this->assertNotNull($stored);
            $this->assertTrue($stored->visible, $key);
            $this->assertSame($comment->text, $stored->text, $key);
        }
        $this->assertNull($this->translations()->find($this->mine['top']->id, 'fr'));
        $this->assertSame('Un commentaire', $this->translations()->find($this->theirs['top']->id, 'fr'));
    }

    public function test_relations_of_the_member_are_removed_and_those_of_others_kept(): void
    {
        $this->buildScenario();

        $this->erase(self::EMAIL);

        $id = $this->member->id;
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_LIKES, 'profile_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_BOOKMARKS, 'profile_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_SHARES, 'profile_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_BLOCKS, 'blocker_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_BLOCKS, 'blocked_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::REPORT_ENTRIES, 'profile_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::ACTIVITIES, 'profile_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::ACTIVITIES, 'target_profile_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_FOLLOWERS, 'profile_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_FOLLOWERS, 'follower_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_FOLLOW_REQUESTS, 'profile_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_FOLLOW_REQUESTS, 'target_id', $id));

        // Kept: what other members did, including to the member's comments.
        $this->assertSame(1, $this->countRows(TableRegistry::PROFILE_LIKES, 'fk_id', $this->mine['top']->id));
        $this->assertSame(1, $this->countRows(TableRegistry::PROFILE_SHARES, 'profile_id', $this->other->id));
        $this->assertSame(1, $this->countRows(TableRegistry::PROFILE_BLOCKS, 'blocker_id', $this->third->id));
        $this->assertSame(1, $this->countRows(TableRegistry::ACTIVITIES, 'profile_id', $this->third->id));
        $this->assertSame(1, $this->countRows(TableRegistry::PROFILE_FOLLOWERS, 'follower_id', $this->third->id));

        // Reports: one left with its other reporter, one gone with its only reporter, one about the member kept.
        $commentReport = $this->reports()->findByTarget($this->theirs['top']->id, 'comment');
        $this->assertNotNull($commentReport);
        $this->assertSame(1, $this->reports()->countEntries($commentReport->id));
        $this->assertNull($this->reports()->findByTarget($this->other->id, 'profile'));
        $aboutMember = $this->reports()->findByTarget($this->mine['top']->id, 'comment');
        $this->assertNotNull($aboutMember);
        $this->assertSame($this->member->id, $aboutMember->reportedProfile);
        $this->assertSame(1, $this->reports()->countEntries($aboutMember->id));
    }

    public function test_counters_match_the_recount_formulas(): void
    {
        $this->buildScenario();
        [$posts, $profiles, $comments] = $this->counted();
        $this->assertCountersMatchRecount($posts, $profiles, $comments);
        $shares = $this->counter(TableRegistry::POSTS, 'sharesCount', $this->post1->id);

        $this->erase(self::EMAIL);

        $this->assertCountersMatchRecount($posts, $profiles, $comments);
        $this->assertSame($shares, $this->counter(TableRegistry::POSTS, 'sharesCount', $this->post1->id));
        $this->assertSame(0, $this->counter(TableRegistry::PROFILES, 'blockedCount', $this->other->id));
        $this->assertSame([1, 0], [
            $this->counter(TableRegistry::PROFILES, 'followersCount', $this->other->id),
            $this->counter(TableRegistry::PROFILES, 'followingCount', $this->other->id),
        ], 'Olive keeps Theo as a follower.');
        $this->assertSame(1, $this->counter(TableRegistry::COMMENTS, 'likesCount', $this->mine['top']->id));
        $this->assertSame(0, $this->counter(TableRegistry::COMMENTS, 'likesCount', $this->theirs['top']->id));
    }

    public function test_a_second_run_changes_nothing_and_reports_nothing(): void
    {
        $this->buildScenario();
        $this->erase(self::EMAIL);
        $after = $this->snapshot();

        $responses = $this->erase(self::EMAIL);

        $this->assertSame(
            [['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true]],
            $responses
        );
        $this->assertSame($after, $this->snapshot());
    }

    public function test_after_the_erasure_the_export_is_empty(): void
    {
        $this->buildScenario();

        $this->erase(self::EMAIL);

        foreach (self::GROUPS as $group) {
            [$items] = $this->export($group, self::EMAIL);
            $this->assertSame([], $items, $group);
        }
    }

    public function test_other_members_and_the_guests_placeholder_are_unaffected(): void
    {
        $this->buildScenario();
        $guest = $this->guest;
        $third = $this->third;

        $this->erase(self::EMAIL);

        $this->assertEquals($guest, $this->reload($guest));
        $this->assertEquals($third, $this->reload($third));
        $other = $this->reload($this->other);
        $this->assertSame($this->other->author, $other->author);
        $this->assertSame($this->other->name, $other->name);
        $this->assertSame($this->other->email, $other->email);
        $this->assertSame($this->other->likesCount, $other->likesCount);
        $this->assertSame($this->other->blockedCount - 1, $other->blockedCount, 'Their block of the member went.');
        $this->assertSame('A guest comment', $this->comments()->findById($this->theirs['guest']->id)?->text);

        [$items] = $this->export('comments', 'otherwren@example.org');
        $this->assertCount(2, $items);
        [$likes] = $this->export('likes', 'otherwren@example.org');
        $this->assertCount(1, $likes, 'Their like of the member\'s comment stays.');
    }

    public function test_a_large_account_is_erased_over_several_pages(): void
    {
        $this->buildScenario();
        $expected = $this->erasedState($this->tools());

        $responses = $this->erase(self::EMAIL, $this->tools(3));

        $this->assertGreaterThan(3, count($responses));
        foreach (array_slice($responses, 0, -1) as $response) {
            $this->assertFalse($response['done']);
            $this->assertTrue($response['items_removed']);
        }
        $this->assertTrue(end($responses)['done']);
        $this->assertSame($this->withoutGeneratedFields($expected), $this->withoutGeneratedFields($this->snapshot()));
        [$posts, $profiles, $comments] = $this->counted();
        $this->assertCountersMatchRecount($posts, $profiles, $comments);
    }

    public function test_a_banned_member_keeps_the_link_to_the_account_and_nothing_else(): void
    {
        $this->buildScenario();
        $this->profiles()->setBanned($this->member->id, true);

        $responses = $this->erase(self::EMAIL);

        $last = end($responses);
        $this->assertTrue($last['items_retained']);
        $this->assertCount(1, $last['messages']);
        $erased = $this->reload($this->member);
        $this->assertTrue($erased->isBanned);
        $this->assertTrue($erased->isDeleted);
        $this->assertSame($this->memberUser, $erased->wpUserId);
        $this->assertSame(AuthorId::erased($this->member->id), $erased->author);
        $this->assertNull($erased->email);
        $found = (new UserProfiles($this->profiles()))->find($this->memberUser);
        $this->assertSame($this->member->id, $found?->id, 'The account still finds its banned profile.');
        foreach (self::TABLES as $base) {
            foreach ($this->personalData() as $word) {
                $this->assertStringNotContainsString($word, $this->dump($base), "{$base} still holds {$word}.");
            }
        }
        $profile = self::values($this->export('profile', self::EMAIL)[0][0]);
        $this->assertArrayNotHasKey('Email', $profile);
        $this->assertSame('Yes', $profile['Banned']);

        $after = $this->snapshot();
        $again = $this->erase(self::EMAIL);
        $this->assertSame(
            [['items_removed' => false, 'items_retained' => true, 'messages' => $last['messages'], 'done' => true]],
            $again
        );
        $this->assertSame($after, $this->snapshot());
    }

    public function test_the_account_starts_a_new_profile_when_it_comes_back(): void
    {
        $this->buildScenario();
        $this->erase(self::EMAIL);

        $fresh = $this->interact($this->memberUser);

        $this->assertNotSame($this->member->id, $fresh->id);
        $this->assertSame(AuthorId::fromUserId($this->memberUser), $fresh->author);
        $this->assertSame(0, $fresh->commentsCount);
    }

    /**
     * The tables after a one-page erasure, rolled back afterwards so the test can erase again.
     *
     * @return array<string, string>
     */
    private function erasedState(PrivacyTools $tools): array
    {
        $wpdb = $this->db();
        $wpdb->query('SAVEPOINT privacy_expected');
        $this->erase(self::EMAIL, $tools);
        $state = $this->snapshot();
        $wpdb->query('ROLLBACK TO SAVEPOINT privacy_expected');

        return $state;
    }

    /**
     * A snapshot without what differs between two erasures: the generated handle.
     *
     * @param array<string, string> $snapshot
     * @return array<string, string>
     */
    private function withoutGeneratedFields(array $snapshot): array
    {
        $snapshot[TableRegistry::PROFILES] = (string) preg_replace(
            '/"name":"user\d*"/',
            '"name":"user"',
            $snapshot[TableRegistry::PROFILES]
        );

        return $snapshot;
    }
}
