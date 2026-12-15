<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Domain\Notifications\Email\NotificationEmailComposer;
use Quelora\Comments\Domain\Notifications\Email\NotificationEmailJob;
use Quelora\Comments\Domain\Notifications\Email\UnsubscribeLinks;
use Quelora\Comments\Frontend\EmailUnsubscribe;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Cache\WordPressObjectCache;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Plugin;
use WPDieException;

/**
 * The notification e-mails (specs/services.md §15; decisions D33, D67): replies, mentions and comments on one's
 * post are e-mailed from the job queue, in the recipient's language, when the recipient's settings accept them; the
 * unsubscribe link turns them off without a login. Mails are caught with `pre_wp_mail`, so nothing is sent.
 */
final class NotificationEmailsTest extends CommentsTestCase
{
    /**
     * Mails `wp_mail()` was asked to send, with the sender name in force at that moment.
     *
     * @var list<array{to: string, subject: string, message: string, headers: list<string>, fromName: string}>
     */
    private array $mails = [];

    /**
     * What `pre_wp_mail` answers: true pretends the mail was sent, false that the mailer refused it.
     */
    private bool $mailerAccepts = true;

    public function set_up(): void
    {
        parent::set_up();
        // The posts backfill the loaded plugin queued is not this test's business.
        $this->db()->query($this->db()->prepare('DELETE FROM %i', $this->table(TableRegistry::JOBS)));
        update_option('blogname', 'Fixture & Site');
        add_filter('pre_wp_mail', function (mixed $short, array $atts): bool {
            $headers = $atts['headers'];
            $this->mails[] = [
                'to' => (string) $atts['to'],
                'subject' => (string) $atts['subject'],
                'message' => (string) $atts['message'],
                'headers' => is_array($headers) ? array_values($headers) : [],
                'fromName' => (string) apply_filters('wp_mail_from_name', 'WordPress'),
            ];

            return $this->mailerAccepts;
        }, 10, 2);
    }

    public function test_a_reply_is_emailed_to_the_parents_author_from_the_queue(): void
    {
        $id = $this->reply($this->user2, 'COMMENT_ID', 'An answer from the second user');

        $this->assertSame([], $this->mails, 'Nothing is sent during the request.');
        $this->assertSame(1, $this->runJobs());

        $this->assertCount(1, $this->mails);
        $mail = $this->mails[0];
        $this->assertSame($this->address($this->user1), $mail['to']);
        $this->assertSame('New comment', $mail['subject']);
        $this->assertSame('Fixture & Site', $mail['fromName']);
        $this->assertContains('Content-Type: text/html; charset=UTF-8', $mail['headers']);
        $this->assertContains('List-Unsubscribe-Post: List-Unsubscribe=One-Click', $mail['headers']);
        $this->assertStringContainsString(
            '<strong>fixturetwo</strong> commented on your post: Contract fixture comment (edited)',
            $mail['message']
        );
        $link = get_permalink((int) $this->post->wpPostId) . '#QUELORA-Q-' . $this->post->entity . '-'
            . $this->vars['COMMENT_ID'] . '-' . $id;
        $this->assertStringContainsString(
            '<a href="' . esc_url($link) . '" class="button" target="_blank">View reply</a>',
            $mail['message']
        );
        $this->assertStringContainsString('Fixture &amp; Site', $mail['message']);
        $this->assertStringContainsString('<html lang="en" dir="ltr">', $mail['message']);
        $this->assertStringContainsString('href="' . esc_url($this->unsubscribeUrl($mail)) . '"', $mail['message']);
    }

    public function test_the_job_sends_what_the_composer_makes_for_the_same_input(): void
    {
        // The settings' preview and test e-mail compose through the same code (D155): branding and filters included.
        update_option(OptionNames::EMAIL, ['brandColor' => '#0a7d4f', 'useSiteLogo' => false]);
        add_filter(
            NotificationEmailComposer::SUBJECT_FILTER,
            static fn (string $subject): string => '[Fixture] ' . $subject
        );
        add_filter(NotificationEmailComposer::HEADERS_FILTER, static fn (array $headers): array => [
            ...$headers,
            'X-Fixture: yes',
        ]);
        $id = $this->reply($this->user2, 'COMMENT_ID', 'An answer from the second user');
        $this->runJobs();

        $userId = $this->user1['userId'];
        $expected = Plugin::notificationEmailComposer($this->clock)->compose(
            kind: 'reply',
            actorName: 'fixturetwo',
            quoted: 'Contract fixture comment (edited)',
            actionUrl: get_permalink((int) $this->post->wpPostId) . '#QUELORA-Q-' . $this->post->entity . '-'
                . $this->vars['COMMENT_ID'] . '-' . $id,
            language: 'en',
            locale: NotificationEmailComposer::locale('en', get_user_locale($userId), get_locale()),
            userId: $userId,
            unsubscribeUrl: Plugin::unsubscribeLinks()->url($this->user1['profile']->id)
        );
        delete_option(OptionNames::EMAIL);

        $this->assertCount(1, $this->mails);
        $this->assertSame('[Fixture] New comment', $this->mails[0]['subject']);
        $this->assertSame($expected->subject, $this->mails[0]['subject']);
        $this->assertSame($expected->html, $this->mails[0]['message']);
        $this->assertSame(
            ['Content-Type: text/html; charset=UTF-8', ...$expected->headers],
            $this->mails[0]['headers']
        );
        $this->assertContains('X-Fixture: yes', $this->mails[0]['headers']);
    }

    public function test_a_mention_is_emailed_to_the_mentioned_member(): void
    {
        $id = $this->postComment($this->user1, 'Thanks @fixturetwo and @fixtureone');
        $this->runJobs();

        // The author mentioning themselves gets nothing.
        $this->assertCount(1, $this->mails);
        $mail = $this->mails[0];
        $this->assertSame($this->address($this->user2), $mail['to']);
        $this->assertSame('New mention', $mail['subject']);
        $this->assertStringContainsString('<strong>fixtureone</strong> mentioned you in a post', $mail['message']);
        $link = get_permalink((int) $this->post->wpPostId) . '#QUELORA-Q-' . $this->post->entity . '-' . $id;
        $this->assertStringContainsString(
            '<a href="' . esc_url($link) . '" class="button" target="_blank">View comment</a>',
            $mail['message']
        );
    }

    public function test_a_mention_in_a_reply_to_the_mentioned_member_sends_one_mail(): void
    {
        $this->reply($this->user2, 'COMMENT_ID', 'Right, @fixtureone');
        $this->runJobs();

        $this->assertSame(['New comment'], array_column($this->mails, 'subject'));
    }

    public function test_in_cloud_mode_the_cloud_sends_and_the_mails_queued_before_wait(): void
    {
        $this->reply($this->user2, 'COMMENT_ID', 'Queued in local mode');
        $this->assertSame([JobStatus::PENDING], $this->emailJobs());
        update_option(OptionNames::MODE, CloudMode::CLOUD);

        $this->reply($this->user2, 'COMMENT_ID', 'Sent by the cloud (D106)');
        do_action(JobScheduler::RUN_HOOK);

        $this->assertSame([JobStatus::PENDING], $this->emailJobs(), 'None queued; the older one waits.');
        $this->assertSame([], $this->mails);

        update_option(OptionNames::MODE, CloudMode::LOCAL);
        $this->runJobs();
        $this->assertCount(1, $this->mails, 'Back in local mode, it is sent.');
    }

    public function test_the_post_author_is_emailed_about_a_new_comment(): void
    {
        wp_update_post(['ID' => (int) $this->post->wpPostId, 'post_author' => $this->user1['userId']]);

        $this->postComment($this->user2, 'A first comment');
        $this->runJobs();

        $this->assertCount(1, $this->mails);
        $this->assertSame($this->address($this->user1), $this->mails[0]['to']);
        $this->assertStringContainsString(
            '<strong>fixturetwo</strong> commented on your post: Contract fixture post',
            $this->mails[0]['message']
        );
    }

    public function test_nobody_is_emailed_about_their_own_actions(): void
    {
        wp_update_post(['ID' => (int) $this->post->wpPostId, 'post_author' => $this->user1['userId']]);

        $this->reply($this->user1, 'COMMENT_ID', 'Answering myself, @fixtureone');
        $this->clock->advance(60_000);
        $this->postComment($this->user1, 'On my own post');
        $this->assertSame(0, $this->runJobs());
        $this->assertSame([], $this->mails);
    }

    public function test_likes_are_not_emailed(): void
    {
        $this->dispatch(
            'PUT',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['REPLY_ID'] . '/like',
            ['Authorization' => 'Bearer ' . $this->user2['token']]
        );

        $this->assertSame(0, $this->runJobs());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function optOuts(): iterable
    {
        yield 'e-mail notifications off' => ['settings_notifications_email'];
        yield 'comment notifications off' => ['settings_notifications_comments'];
    }

    /**
     * @dataProvider optOuts
     */
    public function test_a_member_who_turned_the_emails_off_gets_none(string $column): void
    {
        $this->setting($this->user1, $column, false);

        $this->reply($this->user2, 'COMMENT_ID', 'An answer nobody is told about');

        $this->assertSame(0, $this->runJobs(), 'No job is queued.');
        $this->assertSame([], $this->mails);
    }

    public function test_settings_changed_before_the_job_runs_are_respected(): void
    {
        $this->reply($this->user2, 'COMMENT_ID', 'An answer');
        $this->setting($this->user1, 'settings_notifications_email', false);

        $this->assertSame(1, $this->runJobs());
        $this->assertSame([], $this->mails);
    }

    public function test_a_reply_removed_before_the_job_runs_is_not_emailed(): void
    {
        $id = $this->reply($this->user2, 'COMMENT_ID', 'An answer');
        $this->db()->update($this->table(TableRegistry::COMMENTS), ['visible' => 0], ['_id' => $id]);

        $this->runJobs();

        $this->assertSame([], $this->mails);
    }

    public function test_the_mail_is_in_the_recipients_language_and_escapes_what_users_wrote(): void
    {
        $this->setting($this->user1, 'locale', 'fr');
        $this->updateComment('COMMENT_ID', ['text' => '<b>bold</b> & "quoted" {comment}']);

        $this->reply($this->user2, 'COMMENT_ID', 'Une réponse');
        $this->runJobs();

        $mail = $this->mails[0];
        $this->assertSame('Nouveau commentaire', $mail['subject']);
        $this->assertStringContainsString(
            '<strong>fixturetwo</strong> a commenté votre publication : '
                . '&lt;b&gt;bold&lt;/b&gt; &amp; &quot;quoted&quot; {comment}',
            $mail['message']
        );
        $this->assertStringContainsString('>Voir la réponse</a>', $mail['message']);
        $this->assertStringContainsString('<html lang="fr" dir="ltr">', $mail['message']);
        $this->assertStringNotContainsString('<b>bold</b>', $mail['message']);
    }

    public function test_a_language_without_texts_falls_back_to_the_account_or_english(): void
    {
        $this->setting($this->user1, 'locale', 'auto');
        $this->setting($this->user1, 'settings_interface_defaultLanguage', 'auto');
        update_user_meta($this->user1['userId'], 'locale', 'de_DE');

        $this->reply($this->user2, 'COMMENT_ID', 'Eine Antwort');
        $this->runJobs();

        $this->assertSame('Neuer Kommentar', $this->mails[0]['subject']);
    }

    public function test_a_refused_mail_is_retried_then_failed(): void
    {
        $this->mailerAccepts = false;
        $this->reply($this->user2, 'COMMENT_ID', 'An answer');

        foreach ([60_000, 120_000, 240_000] as $delay) {
            $this->assertSame(1, $this->runJobs());
            $this->clock->advance($delay);
        }

        $this->assertCount(NotificationEmailJob::MAX_ATTEMPTS, $this->mails);
        $jobs = $this->jobs();
        $this->assertCount(1, $jobs);
        $this->assertSame(JobStatus::FAILED, $jobs[0]['status']);
        $this->assertSame(
            'RuntimeException: wp_mail() did not accept the notification e-mail.',
            $jobs[0]['last_error']
        );
    }

    public function test_the_unsubscribe_link_turns_the_emails_off_after_confirmation(): void
    {
        $this->reply($this->user2, 'COMMENT_ID', 'An answer');
        $this->runJobs();
        parse_str((string) wp_parse_url($this->unsubscribeUrl($this->mails[0]), PHP_URL_QUERY), $query);
        $profileId = (string) $query[UnsubscribeLinks::PROFILE_ARG];
        $signature = (string) $query[UnsubscribeLinks::SIGNATURE_ARG];
        $this->assertSame($this->user1['profile']->id, $profileId);

        $asked = $this->unsubscribe()->answer($profileId, $signature, false);
        $this->assertSame(200, $asked['status']);
        $this->assertStringContainsString('<form method="post"', $asked['html']);
        $this->assertTrue($this->emailSetting($this->user1), 'Opening the link changes nothing.');

        $done = $this->unsubscribe()->answer($profileId, $signature, true);
        $this->assertSame(200, $done['status']);
        $this->assertFalse($this->emailSetting($this->user1));

        $this->clock->advance(60_000);
        $this->reply($this->user2, 'COMMENT_ID', 'Another answer');
        $this->runJobs();
        $this->assertCount(1, $this->mails);
    }

    public function test_the_unsubscribe_page_answers_a_one_click_post(): void
    {
        $url = Plugin::unsubscribeLinks()->url($this->user1['profile']->id);
        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
        $_GET = $query;
        $_SERVER['REQUEST_METHOD'] = 'POST';

        try {
            $this->unsubscribe()->onRequest();
            $this->fail('The page ends the request.');
        } catch (WPDieException) {
            // wp_die() of the test suite.
        } finally {
            $_GET = [];
            $_SERVER['REQUEST_METHOD'] = 'GET';
        }

        $this->assertFalse($this->emailSetting($this->user1));
    }

    public function test_a_tampered_unsubscribe_link_is_refused(): void
    {
        $links = Plugin::unsubscribeLinks();
        parse_str((string) wp_parse_url($links->url($this->user2['profile']->id), PHP_URL_QUERY), $query);
        $signature = (string) $query[UnsubscribeLinks::SIGNATURE_ARG];
        $tampered = ('A' === $signature[0] ? 'B' : 'A') . substr($signature, 1);

        foreach (
            [
                [$this->user1['profile']->id, $signature],
                [$this->user2['profile']->id, $tampered],
                [$this->user2['profile']->id, ''],
            ] as [$profileId, $sig]
        ) {
            $answer = $this->unsubscribe()->answer($profileId, $sig, true);
            $this->assertSame(400, $answer['status']);
        }

        $this->assertTrue($this->emailSetting($this->user1));
        $this->assertTrue($this->emailSetting($this->user2));
    }

    public function test_the_unsubscribe_page_does_not_tell_whether_a_member_exists(): void
    {
        $unknown = self::UNKNOWN_ID;
        $links = Plugin::unsubscribeLinks();
        $signature = static function (string $profileId) use ($links): string {
            parse_str((string) wp_parse_url($links->url($profileId), PHP_URL_QUERY), $query);

            return (string) $query[UnsubscribeLinks::SIGNATURE_ARG];
        };

        $member = $this->user2['profile']->id;
        $known = $this->unsubscribe()->answer($member, $signature($member), true);
        $again = $this->unsubscribe()->answer($member, $signature($member), true);
        $nobody = $this->unsubscribe()->answer($unknown, $signature($unknown), true);

        $this->assertSame($known, $nobody);
        $this->assertSame($known, $again);
    }

    /**
     * Posts a top-level comment on the scenario's post; returns its id.
     *
     * @param array{token: string} $user
     */
    private function postComment(array $user, string $text): string
    {
        $response = $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment',
            ['Authorization' => 'Bearer ' . $user['token']],
            ['text' => $text]
        );
        $this->assertSame(201, $response->get_status());

        return (string) $this->body($response)['comment']['_id'];
    }

    /**
     * Replies to a scenario comment; returns the reply's id.
     *
     * @param array{token: string} $user
     */
    private function reply(array $user, string $parent, string $text): string
    {
        $response = $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars[$parent] . '/reply',
            ['Authorization' => 'Bearer ' . $user['token']],
            ['text' => $text]
        );
        $this->assertSame(201, $response->get_status());

        return (string) $this->body($response)['comment']['_id'];
    }

    /**
     * The account address of a scenario user.
     *
     * @param array{userId: int} $user
     */
    private function address(array $user): string
    {
        $account = get_userdata($user['userId']);
        $this->assertNotFalse($account);

        return $account->user_email;
    }

    /**
     * Changes a column of a scenario user's profile.
     *
     * @param array{profile: \Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord} $user
     */
    private function setting(array $user, string $column, bool|string $value): void
    {
        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            [$column => is_bool($value) ? (int) $value : $value],
            ['_id' => $user['profile']->id]
        );
    }

    /**
     * Whether a scenario user's e-mail notifications are on, as stored.
     *
     * @param array{profile: \Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord} $user
     */
    private function emailSetting(array $user): bool
    {
        $profile = (new ProfileRepository($this->db(), new TableRegistry($this->db()->prefix), $this->clock))
            ->findById($user['profile']->id);
        $this->assertNotNull($profile);

        return $profile->settings->notificationsEmail;
    }

    /**
     * The unsubscribe link of a mail, from its `List-Unsubscribe` header.
     *
     * @param array{headers: list<string>} $mail
     */
    private function unsubscribeUrl(array $mail): string
    {
        foreach ($mail['headers'] as $header) {
            if (1 === preg_match('/^List-Unsubscribe: <(.+)>$/', $header, $match)) {
                return $match[1];
            }
        }
        $this->fail('The mail has no List-Unsubscribe header.');
    }

    /**
     * The unsubscribe page as Plugin builds it.
     */
    private function unsubscribe(): EmailUnsubscribe
    {
        return new EmailUnsubscribe(
            Plugin::unsubscribeLinks(),
            new ProfileRepository($this->db(), new TableRegistry($this->db()->prefix), $this->clock),
            new CacheService(new WordPressObjectCache())
        );
    }

    /**
     * The statuses of the notification e-mail jobs, oldest first.
     *
     * @return list<string>
     */
    private function emailJobs(): array
    {
        return array_map('strval', (array) $this->db()->get_col($this->db()->prepare(
            'SELECT status FROM %i WHERE type = %s ORDER BY _id',
            $this->table(TableRegistry::JOBS),
            NotificationEmailJob::TYPE
        )));
    }

    /**
     * The queue's rows.
     *
     * @return list<array<string, mixed>>
     */
    private function jobs(): array
    {
        $rows = $this->db()->get_results(
            $this->db()->prepare('SELECT status, last_error FROM %i', $this->table(TableRegistry::JOBS)),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }
}
