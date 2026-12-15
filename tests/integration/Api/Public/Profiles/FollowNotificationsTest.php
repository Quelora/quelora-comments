<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Profiles;

use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;

/**
 * What follows tell the members (decision D89): the `follower`, `follower-request` and `follow-approval` activities
 * and e-mails, the members' notification settings for in-app activities, the following feed and the "followers"
 * audience of `showActivity`. Mails are caught with `pre_wp_mail`, so nothing is sent.
 */
final class FollowNotificationsTest extends ProfilesTestCase
{
    /**
     * Mails `wp_mail()` was asked to send.
     *
     * @var list<array{to: string, subject: string, message: string}>
     */
    private array $mails = [];

    public function set_up(): void
    {
        parent::set_up();
        $this->db()->query($this->db()->prepare('DELETE FROM %i', $this->table(TableRegistry::JOBS)));
        $this->db()->query($this->db()->prepare('DELETE FROM %i', $this->table(TableRegistry::ACTIVITIES)));
        add_filter('pre_wp_mail', function (mixed $short, array $atts): bool {
            $this->mails[] = [
                'to' => (string) $atts['to'],
                'subject' => (string) $atts['subject'],
                'message' => (string) $atts['message'],
            ];

            return true;
        }, 10, 2);
    }

    public function test_a_request_and_its_approval_notify_both_members(): void
    {
        $this->follow();

        $this->assertSame([$this->followRow('follower-request', $this->user1, $this->user2)], $this->activities());
        $this->assertSame(1, $this->runJobs());
        $this->assertCount(1, $this->mails);
        $this->assertSame($this->address($this->user2['userId']), $this->mails[0]['to']);
        $this->assertSame('New follow request', $this->mails[0]['subject']);
        $message = $this->mails[0]['message'];
        $this->assertStringContainsString('<strong>fixtureone</strong> requested to follow you', $message);
        $this->assertStringNotContainsString('class="button"', $message, 'No page to link to.');

        $approve = '/profile/' . $this->vars['AUTHOR'] . '/follow/approve';
        $this->call('PATCH', $approve, ['approve' => true], $this->user2['token']);

        $this->assertSame(
            $this->followRow('follow-approval', $this->user2, $this->user1),
            $this->activities()[1]
        );
        $this->assertSame(1, $this->runJobs());
        $this->assertSame($this->address($this->user1['userId']), $this->mails[1]['to']);
        $this->assertSame('Request approved', $this->mails[1]['subject']);
        $this->assertStringContainsString(
            '<strong>fixturetwo</strong> approved your follow request!',
            $this->mails[1]['message']
        );
    }

    public function test_a_direct_follow_notifies_once_a_day(): void
    {
        $this->withoutApproval();

        $this->follow();
        $this->call('DELETE', '/profile/' . $this->vars['AUTHOR_2'] . '/follow');
        $this->follow();

        $this->assertSame([$this->followRow('follower', $this->user1, $this->user2)], $this->activities());
        $this->assertSame(1, $this->runJobs());
        $this->assertSame(['New follower'], array_column($this->mails, 'subject'));
        $this->assertStringContainsString(
            'You have a new follower: <strong>fixtureone</strong>',
            $this->mails[0]['message']
        );

        $this->clock->advance(86_400_000);
        $this->call('DELETE', '/profile/' . $this->vars['AUTHOR_2'] . '/follow');
        $this->follow();
        $this->assertCount(2, $this->activities(), 'A day later the follow is news again.');
    }

    public function test_members_who_turned_new_followers_off_are_not_told(): void
    {
        $this->setting($this->user2['profile']->id, 'settings_notifications_newFollowers', 0);

        $this->follow();

        $this->assertSame([], $this->activities());
        $this->assertSame(0, $this->runJobs());
    }

    public function test_a_follow_that_no_longer_holds_is_not_emailed(): void
    {
        $this->withoutApproval();
        $this->follow();
        $this->call('DELETE', '/profile/' . $this->vars['AUTHOR_2'] . '/follow');
        $this->assertSame(1, $this->runJobs());

        $this->clock->advance(86_400_000);
        $this->setting($this->user2['profile']->id, 'settings_privacy_followerApproval', 1);
        $this->follow();
        $this->call('DELETE', '/profile/' . $this->vars['AUTHOR_2'] . '/cancel-follow');
        $this->assertSame(1, $this->runJobs());

        $this->assertSame([], $this->mails, 'The follow ended, and the request was cancelled.');
    }

    public function test_nothing_is_emailed_once_following_is_turned_off(): void
    {
        $this->withoutApproval();
        $this->follow();
        $this->switchFollowing(false);

        $this->assertSame(1, $this->runJobs());

        $this->assertSame([], $this->mails);
    }

    public function test_in_app_activities_follow_the_members_settings(): void
    {
        $this->setting($this->user1['profile']->id, 'settings_notifications_postLikes', 0);
        $this->setting($this->user2['profile']->id, 'settings_notifications_comments', 0);
        $comment = '/comments/' . $this->post->entity . '/comment/';

        // User 2 likes user 1's comment; user 1 replies to user 2's comment.
        $this->call('PUT', $comment . $this->vars['COMMENT_ID'] . '/like', null, $this->user2['token']);
        $this->call('POST', $comment . $this->vars['COMMENT_ID_2'] . '/reply', ['text' => 'A reply']);
        $this->assertSame([], $this->activities());

        $this->setting($this->user1['profile']->id, 'settings_notifications_postLikes', 1);
        $this->setting($this->user2['profile']->id, 'settings_notifications_comments', 1);
        $this->call('PUT', $comment . $this->vars['REPLY_ID'] . '/like', null, $this->user2['token']);
        $this->call('POST', $comment . $this->vars['COMMENT_ID_2'] . '/reply', ['text' => 'Another reply']);
        $this->assertSame(['like', 'reply'], array_column($this->activities(), 'action_type'));
    }

    public function test_the_feed_shows_what_followed_members_did(): void
    {
        $this->withoutApproval();
        $this->follow();
        $this->call('POST', '/comments/' . $this->post->entity . '/comment', ['text' => 'News'], $this->user2['token']);

        $feed = $this->call('GET', '/profile/following/activities')['body']['activities'];

        $this->assertSame(['comment'], array_column($feed, 'action_type'));
        $this->assertSame('fixturetwo', $feed[0]['author']['author_username']);

        $this->showActivity($this->user2['profile']->id, 'onlyme');
        $this->assertSame([], $this->call('GET', '/profile/following/activities')['body']['activities']);
        $this->showActivity($this->user2['profile']->id, 'followers');
        $this->assertCount(1, $this->call('GET', '/profile/following/activities')['body']['activities']);
        $this->switchFollowing(false);
        $this->assertSame([], $this->call('GET', '/profile/following/activities')['body']['activities']);
    }

    public function test_activity_shown_to_followers_needs_a_follow(): void
    {
        $this->showActivity($this->user2['profile']->id, 'followers');
        $profile = '/profile/' . $this->vars['AUTHOR_2'] . '/get';
        $this->assertArrayNotHasKey('activity', $this->call('GET', $profile)['body']['profile']);

        $this->withoutApproval();
        $this->follow();

        $this->assertArrayHasKey('activity', $this->call('GET', $profile)['body']['profile']);
        $this->switchFollowing(false);
        $this->assertArrayNotHasKey('activity', $this->call('GET', $profile)['body']['profile']);
    }

    /**
     * User 1 follows user 2.
     */
    private function follow(): void
    {
        $this->assertSame(200, $this->call('POST', '/profile/' . $this->vars['AUTHOR_2'] . '/follow')['status']);
    }

    /**
     * User 2 accepts followers without approval.
     */
    private function withoutApproval(): void
    {
        $this->setting($this->user2['profile']->id, 'settings_privacy_followerApproval', 0);
    }

    private function setting(string $profileId, string $column, int $value): void
    {
        $this->db()->update($this->table(TableRegistry::PROFILES), [$column => $value], ['_id' => $profileId]);
    }

    /**
     * A follow activity as activities() reads it.
     *
     * @param array{profile: \Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord} $actor
     * @param array{profile: \Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord} $recipient
     * @return array<string, mixed>
     */
    private function followRow(string $action, array $actor, array $recipient): array
    {
        return [
            'action_type' => $action,
            'profile_id' => $actor['profile']->id,
            'target_profile_id' => $recipient['profile']->id,
            'target_type' => 'profile',
            'target_id' => $recipient['profile']->id,
            'target_author' => $recipient['profile']->author,
            'target_preview' => $recipient['profile']->name,
            'references_entity' => null,
            'references_commentId' => null,
            'references_replyId' => null,
        ];
    }

    private function address(int $userId): string
    {
        $account = get_userdata($userId);
        $this->assertNotFalse($account);

        return $account->user_email;
    }

    private function switchFollowing(bool $enabled): void
    {
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))
            ->save(['followers' => ['enabled' => $enabled]]);
    }
}
