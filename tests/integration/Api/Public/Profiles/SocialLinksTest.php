<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Profiles;

use Quelora\Comments\Domain\Profiles\Social\SocialAccounts;
use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;

/**
 * Members' social accounts (decision D145, plan specs/social-accounts.md): the save route, who sees them in the
 * profile reads, and that no other answer of the public API carries them (§7).
 *
 * User 1 (fixtureone, 4 approved comments) owns the accounts; user 2 (fixturetwo) views them.
 */
final class SocialLinksTest extends ProfilesTestCase
{
    /** A host the test makes the site's own, so WordPress's remote check accepts it without a DNS lookup. */
    private const SITE_HOST = 'quelora-members.example';

    /** Every network on. */
    private const ALL = [
        'instagram' => true,
        'x' => true,
        'tiktok' => true,
        'youtube' => true,
        'linkedin' => true,
        'website' => true,
        'whatsapp' => true,
    ];

    /** The accounts user 1 stores, as stored. */
    private const ACCOUNTS = [
        'instagram' => 'qlsocial.insta',
        'x' => 'qlsocialx',
        'tiktok' => 'qlsocialtok',
        'youtube' => 'qlsocial-tube',
        'linkedin' => 'qlsocial-in',
        'website' => 'https://quelora-members.example/qlsocial',
        'whatsapp' => '5491155550101',
    ];

    public function test_nothing_while_the_feature_is_off(): void
    {
        $this->store()->save($this->user1['userId'], new SocialAccounts(self::ACCOUNTS, 'everyone'));

        foreach ([[], ['enabled' => true], ['enabled' => false, 'networks' => self::ALL]] as $module) {
            $this->configure($module);
            $own = $this->call('GET', '/profile/get')['body']['profile'];
            $seen = $this->viewedBy2();
            $this->assertArrayNotHasKey('socialLinks', $own);
            $this->assertArrayNotHasKey('socialLinksEdit', $own);
            $this->assertArrayNotHasKey('socialLinks', $seen);
            $this->assertSame(
                ['status' => 403, 'body' => ['status' => 'error', 'message' => 'Social accounts are not enabled.']],
                $this->call('PUT', '/profile/social-links', ['accounts' => ['x' => 'other']])
            );
        }
        $this->assertSame('qlsocialx', $this->store()->read($this->user1['userId'])->accounts['x'], 'Kept.');
    }

    public function test_a_member_saves_handles_and_the_profile_reads_build_the_links(): void
    {
        $this->configure(['enabled' => true, 'networks' => self::ALL]);
        $own = $this->call('GET', '/profile/get')['body']['profile'];
        $this->assertSame([], $own['socialLinks']);
        $this->assertSame([
            'networks' => array_keys(self::ALL),
            'values' => [],
            'whatsappAudience' => 'followers',
            'eligible' => true,
            'eligibility' => 'everyone',
        ], $own['socialLinksEdit']);

        $saved = $this->save([
            'instagram' => ' @qlsocial.insta ',
            'x' => '@qlsocialx',
            'tiktok' => 'qlsocialtok',
            'youtube' => 'qlsocial-tube',
            'linkedin' => 'qlsocial-in',
            'website' => 'https://quelora-members.example/qlsocial',
            'whatsapp' => '+54 9 11 5555-0101',
        ]);

        $this->assertSame(200, $saved['status']);
        $this->assertSame('ok', $saved['body']['status']);
        $this->assertSame(self::ACCOUNTS, $saved['body']['socialLinksEdit']['values']);
        $this->assertSame([
            ['network' => 'instagram', 'handle' => 'qlsocial.insta', 'url' => 'https://instagram.com/qlsocial.insta'],
            ['network' => 'x', 'handle' => 'qlsocialx', 'url' => 'https://x.com/qlsocialx'],
            ['network' => 'tiktok', 'handle' => 'qlsocialtok', 'url' => 'https://www.tiktok.com/@qlsocialtok'],
            ['network' => 'youtube', 'handle' => 'qlsocial-tube', 'url' => 'https://www.youtube.com/@qlsocial-tube'],
            ['network' => 'linkedin', 'handle' => 'qlsocial-in', 'url' => 'https://www.linkedin.com/in/qlsocial-in'],
            [
                'network' => 'website',
                'handle' => 'quelora-members.example/qlsocial',
                'url' => 'https://quelora-members.example/qlsocial',
            ],
            ['network' => 'whatsapp', 'handle' => '+5491155550101', 'url' => 'https://wa.me/5491155550101'],
        ], $saved['body']['socialLinks']);
        $read = $this->call('GET', '/profile/get')['body']['profile'];
        $this->assertSame($saved['body']['socialLinks'], $read['socialLinks']);

        // Another member: everything but WhatsApp, which is for followers by default.
        $seen = $this->viewedBy2();
        $this->assertSame(
            ['instagram', 'x', 'tiktok', 'youtube', 'linkedin', 'website'],
            array_column($seen['socialLinks'], 'network')
        );
        $this->assertArrayNotHasKey('socialLinksEdit', $seen);
        $mention = $this->call('GET', '/profile/fixtureone/mention', null, $this->user2['token']);
        $this->assertSame($seen['socialLinks'], $mention['body']['profile']['socialLinks']);

        // A network the administrator unchecks is neither shown nor offered; its value stays stored.
        $this->configure(['enabled' => true, 'networks' => ['x' => true, 'whatsapp' => true]]);
        $this->assertSame(['x'], array_column($this->viewedBy2()['socialLinks'], 'network'));
        $own = $this->call('GET', '/profile/get')['body']['profile'];
        $this->assertSame(['x', 'whatsapp'], $own['socialLinksEdit']['networks']);
        $this->assertSame(['x' => 'qlsocialx', 'whatsapp' => '5491155550101'], $own['socialLinksEdit']['values']);

        // `""` or null removes an account; a network left out keeps its value.
        $removed = $this->call('PUT', '/profile/social-links', ['accounts' => ['x' => '', 'whatsapp' => null]]);
        $this->assertSame([], $removed['body']['socialLinks']);
        $this->assertSame(
            'qlsocial.insta',
            $this->store()->read($this->user1['userId'])->accounts['instagram'] ?? null,
            'An unchecked network kept.'
        );
    }

    public function test_refusals_name_the_fields_and_store_nothing(): void
    {
        $this->configure(['enabled' => true, 'networks' => ['instagram' => true, 'x' => true, 'website' => true]]);
        $this->store()->save($this->user1['userId'], new SocialAccounts(['x' => 'qlsocialx']));
        $invalid = static fn (array $errors): array => [
            'status' => 400,
            'body' => ['status' => 'error', 'message' => 'Invalid social accounts.', 'errors' => $errors],
        ];

        $this->assertSame(
            $invalid([
                'instagram' => 'invalid',
                'x' => 'too_long',
                'website' => 'invalid',
                'whatsapp' => 'not_allowed',
            ]),
            $this->call('PUT', '/profile/social-links', ['accounts' => [
                'instagram' => 'https://instagram.com/qlsocial',
                'x' => str_repeat('a', 16),
                'website' => 'http://quelora-members.example',
                'whatsapp' => '5491155550101',
            ]])
        );
        foreach (
            [
                ['instagram' => '<script>alert(1)</script>'],
                ['instagram' => 'evil.com'],
                ['instagram' => "qlsoci\u{0430}l"],
                ['x' => 'javascript:alert(1)'],
                ['website' => 'javascript:alert(1)'],
                ['website' => 'https://www.instagrarn.example'],
                ['website' => 'https://bit.ly/qlsocial'],
                ['website' => 'https://127.0.0.1/'],
                ['instagram' => ['qlsocial']],
            ] as $accounts
        ) {
            $this->assertSame(
                $invalid([(string) array_key_first($accounts) => 'invalid']),
                $this->call('PUT', '/profile/social-links', ['accounts' => $accounts]),
                (string) wp_json_encode($accounts)
            );
        }
        // WordPress's own check of remote addresses: a host that does not resolve.
        $this->assertSame(
            $invalid(['website' => 'invalid']),
            $this->call('PUT', '/profile/social-links', ['accounts' => ['website' => 'https://qlsocial.invalid/']])
        );
        foreach (
            [
                ['accounts' => ['facebook' => 'qlsocial']],
                ['accounts' => ['qlsocial']],
                ['accounts' => 'qlsocial'],
                ['whatsappAudience' => 'public'],
            ] as $body
        ) {
            $this->assertSame($invalid([]), $this->call('PUT', '/profile/social-links', $body));
        }
        $this->assertSame(['x' => 'qlsocialx'], $this->store()->read($this->user1['userId'])->accounts);
    }

    public function test_the_website_is_prefilled_from_the_account_when_it_passes_the_rules(): void
    {
        $this->configure(['enabled' => true, 'networks' => ['website' => true]]);
        wp_update_user(['ID' => $this->user1['userId'], 'user_url' => 'https://quelora-members.example/blog']);
        $own = $this->call('GET', '/profile/get')['body']['profile'];
        $this->assertSame('https://quelora-members.example/blog', $own['socialLinksEdit']['suggestedWebsite']);
        $this->assertSame([], $own['socialLinks'], 'A suggestion, not an account.');

        wp_update_user(['ID' => $this->user1['userId'], 'user_url' => 'http://quelora-members.example/blog']);
        $own = $this->call('GET', '/profile/get')['body']['profile'];
        $this->assertArrayNotHasKey('suggestedWebsite', $own['socialLinksEdit'], 'Not https.');

        $this->save(['website' => 'https://quelora-members.example/qlsocial']);
        wp_update_user(['ID' => $this->user1['userId'], 'user_url' => 'https://quelora-members.example/blog']);
        $own = $this->call('GET', '/profile/get')['body']['profile'];
        $this->assertArrayNotHasKey('suggestedWebsite', $own['socialLinksEdit'], 'One is stored.');
    }

    public function test_the_profiles_privacy_whatsapps_audience_blocks_and_bans_decide_what_others_see(): void
    {
        $this->configure(['enabled' => true, 'networks' => self::ALL]);
        $this->store()->save($this->user1['userId'], new SocialAccounts(self::ACCOUNTS));
        $this->assertNotContains('whatsapp', $this->networksSeen(), 'Followers only by default.');

        $this->showActivity($this->user1['profile']->id, 'onlyme');
        $this->assertSame([], $this->networksSeen());
        $this->assertCount(7, $this->call('GET', '/profile/get')['body']['profile']['socialLinks'], 'The owner.');

        $this->showActivity($this->user1['profile']->id, 'followers');
        $this->assertSame([], $this->networksSeen(), 'Not a follower.');
        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['settings_privacy_followerApproval' => 0],
            ['_id' => $this->user1['profile']->id]
        );
        $follow = $this->call('POST', '/profile/' . $this->vars['AUTHOR'] . '/follow', null, $this->user2['token']);
        $this->assertSame(200, $follow['status']);
        $this->assertSame(array_keys(self::ACCOUNTS), $this->networksSeen(), 'A follower sees WhatsApp too.');

        $this->store()->save($this->user1['userId'], new SocialAccounts(self::ACCOUNTS, 'onlyme'));
        $this->assertNotContains('whatsapp', $this->networksSeen());
        $this->call('DELETE', '/profile/' . $this->vars['AUTHOR'] . '/follow', null, $this->user2['token']);
        $this->showActivity($this->user1['profile']->id, 'everyone');
        $this->store()->save($this->user1['userId'], new SocialAccounts(self::ACCOUNTS, 'everyone'));
        $this->assertSame(array_keys(self::ACCOUNTS), $this->networksSeen(), 'WhatsApp for everyone.');

        $this->call('POST', '/profile/' . $this->vars['AUTHOR_2'] . '/block');
        $this->assertSame([], $this->networksSeen(), 'Not to a member the owner blocked.');
        $this->call('DELETE', '/profile/' . $this->vars['AUTHOR_2'] . '/cancel-block');
        $this->assertCount(7, $this->networksSeen());

        $this->ban($this->user1['profile']->id);
        $this->assertSame([], $this->networksSeen(), 'A banned member shows none.');
    }

    public function test_the_administrators_rule_decides_who_may_show_them(): void
    {
        $this->store()->save($this->user1['userId'], new SocialAccounts(['x' => 'qlsocialx']));

        $x = ['enabled' => true, 'networks' => ['x' => true]];
        $this->configure($x + ['eligibility' => 'comments', 'minComments' => 4]);
        $this->assertSame(['x'], $this->networksSeen(), 'Four approved comments.');

        $this->configure($x + ['eligibility' => 'comments', 'minComments' => 5]);
        $this->assertSame([], $this->networksSeen());
        $own = $this->call('GET', '/profile/get')['body']['profile'];
        $this->assertFalse($own['socialLinksEdit']['eligible']);
        $edit = $own['socialLinksEdit'];
        $this->assertSame(['comments', 5], [$edit['eligibility'], $edit['minComments']]);
        $this->assertSame(['x'], array_column($own['socialLinks'], 'network'), 'The owner still sees them.');

        // Without gamification no member has a level: nobody qualifies.
        $this->configure($x + ['eligibility' => 'level', 'minLevel' => 0]);
        $this->assertSame([], $this->networksSeen());
        $this->assertFalse($this->call('GET', '/profile/get')['body']['profile']['socialLinksEdit']['eligible']);
    }

    public function test_without_a_persistent_cache_a_save_loop_is_refused_at_the_strict_limit(): void
    {
        $this->assertNoPersistentCache();
        $this->configure(['enabled' => true, 'networks' => self::ALL]);
        $this->clock->advance(4000);
        // Within one window of the strict limiter (10 every 2 s): the helpers' calls each start a new one.
        $put = function (string $handle): int {
            $this->newRequest();
            $headers = ['Authorization' => 'Bearer ' . $this->user1['token']];

            return $this->dispatch('PUT', '/profile/social-links', $headers, ['accounts' => ['x' => $handle]])
                ->get_status();
        };
        for ($i = 1; $i <= 10; ++$i) {
            $this->assertSame(200, $put('qlsocialx' . $i), 'Save ' . $i);
        }

        $this->assertSame(429, $put('qlsocialx11'));
        $this->assertSame('qlsocialx10', $this->store()->read($this->user1['userId'])->accounts['x']);
        $this->clock->advance(2001);
        $this->assertSame(200, $put('qlsocialx12'), 'The next window admits it again.');
    }

    public function test_a_banned_member_saves_nothing(): void
    {
        $this->configure(['enabled' => true, 'networks' => self::ALL]);
        $this->ban($this->user1['profile']->id);

        $this->assertSame(
            ['status' => 403, 'body' => ['message' => 'Your account has been suspended.']],
            $this->call('PUT', '/profile/social-links', ['accounts' => ['x' => 'qlsocialx']])
        );
        $this->assertTrue($this->store()->read($this->user1['userId'])->isEmpty());
    }

    public function test_a_member_reports_spam_links_in_a_profile_not_in_a_comment(): void
    {
        $report = ['reason' => 'spamlinks'];
        $profile = $this->call('POST', '/profile/' . $this->vars['AUTHOR'] . '/report', $report, $this->user2['token']);
        $this->assertSame(200, $profile['status']);
        $this->assertSame(
            'spamlinks',
            $this->db()->get_var(
                $this->db()->prepare(
                    'SELECT report_type FROM %i WHERE profile_id = %s',
                    $this->table(TableRegistry::REPORT_ENTRIES),
                    $this->user2['profile']->id
                )
            )
        );
        $comment = $this->call(
            'POST',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['COMMENT_ID'] . '/report',
            ['reason' => 'spamlinks'],
            $this->user2['token']
        );
        // As the original answers any type a comment report does not take (the recorded `report-invalid-reason`).
        $this->assertSame(500, $comment['status']);
        $this->assertStringContainsString(
            '`spamlinks` is not a valid enum value',
            (string) wp_json_encode($comment['body'])
        );
    }

    /**
     * Decision D145 item 3: the accounts are in the profile reads only. With every account stored and shown to
     * everyone, no other answer a member or a guest gets carries them.
     */
    public function test_no_other_answer_carries_the_accounts(): void
    {
        $this->configure(['enabled' => true, 'networks' => self::ALL]);
        $this->store()->save($this->user1['userId'], new SocialAccounts(self::ACCOUNTS, 'everyone'));
        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['settings_privacy_followerApproval' => 0],
            ['_id' => $this->user1['profile']->id]
        );
        $follow = $this->call('POST', '/profile/' . $this->vars['AUTHOR'] . '/follow', null, $this->user2['token']);
        $this->assertSame(200, $follow['status']);
        $this->assertCount(7, $this->networksSeen(), 'The probe would see them.');
        $mails = [];
        add_filter('pre_wp_mail', static function ($short, array $mail) use (&$mails) {
            $mails[] = $mail;

            return true;
        }, 10, 2);
        $entity = $this->post->entity;
        $two = $this->user2['token'];

        $answers = [
            'thread (guest)' => $this->guest('/posts/' . $entity . '/thread'),
            'thread' => $this->call('GET', '/posts/' . $entity . '/thread', null, $two),
            'replies (guest)' => $this->guest('/posts/' . $entity . '/replies/' . $this->vars['COMMENT_ID']),
            'replies' => $this->call('GET', '/posts/' . $entity . '/replies/' . $this->vars['COMMENT_ID'], null, $two),
            'nested' => $this->call(
                'GET',
                '/posts/' . $entity . '/nested?commentId=' . $this->vars['COMMENT_ID'] . '&replyId='
                . $this->vars['NESTED_REPLY_ID'],
                null,
                $two
            ),
            'comment' => $this->call('POST', '/comments/' . $entity . '/comment', ['text' => 'Un comentario nuevo']),
            'reply' => $this->call(
                'POST',
                '/comments/' . $entity . '/comment/' . $this->vars['COMMENT_ID_2'] . '/reply',
                ['text' => 'Una respuesta nueva']
            ),
            'comment likers' => $this->call(
                'GET',
                '/comments/likes/' . $entity . '/comments/' . $this->vars['REPLY_ID_2'],
                null,
                $two
            ),
            'post likers' => $this->call('GET', '/posts/likes/' . $entity, null, $two),
            'followers search' => $this->call('GET', '/profile/search-followers?query=fixture', null, $two),
            'mutuals' => $this->call('GET', '/profile/mutuals', null, $two),
            'following activities' => $this->call('GET', '/profile/following/activities', null, $two),
            'profile search' => $this->call(
                'GET',
                '/profile/' . $this->vars['AUTHOR'] . '/search?type=comments',
                null,
                $two
            ),
            'own profile search' => $this->call('GET', '/profile/' . $this->vars['AUTHOR'] . '/search?type=likes'),
            'blocked' => $this->call('GET', '/profile/blocked'),
            'settings' => $this->call('PATCH', '/profile/settings', ['key' => 'notifications.web', 'value' => true]),
            'update fields' => $this->call('PATCH', '/profile/update-fields', ['family_name' => 'Changed']),
        ];
        $this->runJobs();

        foreach ($answers as $case => $answer) {
            $this->assertLessThan(300, $answer['status'], $case);
            $this->assertNoAccounts((string) wp_json_encode($answer['body']), $case);
        }
        $this->assertNoAccounts((string) wp_json_encode($mails), 'e-mails');
        $this->assertNoAccounts((string) wp_json_encode($this->activities()), 'activity rows');
    }

    /**
     * Saves the `profiles` module's `socialLinks`.
     *
     * @param array<string, mixed> $socialLinks
     */
    private function configure(array $socialLinks): void
    {
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))
            ->save(['profiles' => ['socialLinks' => $socialLinks]]);
    }

    /**
     * User 1 saves accounts, with the test's host as the site's own for WordPress's check of remote addresses only
     * (the session's token is bound to the real address).
     *
     * @param array<string, string> $accounts
     * @return array{status: int, body: mixed}
     */
    private function save(array $accounts): array
    {
        $home = static function (mixed $pre): mixed {
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                if ('wp_http_validate_url' === ($frame['function'] ?? '')) {
                    return 'https://' . self::SITE_HOST;
                }
            }

            return $pre;
        };
        add_filter('pre_option_home', $home);
        try {
            return $this->call('PUT', '/profile/social-links', ['accounts' => $accounts]);
        } finally {
            remove_filter('pre_option_home', $home);
        }
    }

    /**
     * User 1's profile as user 2 reads it.
     *
     * @return array<string, mixed>
     */
    private function viewedBy2(): array
    {
        $response = $this->call('GET', '/profile/' . $this->vars['AUTHOR'] . '/get', null, $this->user2['token']);
        $this->assertSame(200, $response['status']);

        return $response['body']['profile'];
    }

    /**
     * The networks user 2 sees in user 1's profile.
     *
     * @return list<string>
     */
    private function networksSeen(): array
    {
        return array_column($this->viewedBy2()['socialLinks'] ?? [], 'network');
    }

    /**
     * A request without a token, as a new HTTP request.
     *
     * @return array{status: int, body: mixed}
     */
    private function guest(string $path): array
    {
        $this->nextRequest();
        $response = $this->dispatch('GET', $path, []);

        return ['status' => $response->get_status(), 'body' => $this->body($response)];
    }

    private function assertNoAccounts(string $json, string $case): void
    {
        $this->assertStringNotContainsString('qlsocial', $json, $case);
        $this->assertStringNotContainsString('5491155550101', $json, $case);
        $this->assertStringNotContainsString('socialLinks', $json, $case);
    }

    private function store(): SocialAccountStore
    {
        return new SocialAccountStore();
    }
}
