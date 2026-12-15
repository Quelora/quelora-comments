<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Email;

use Quelora\Comments\Api\Admin\Email\EmailSettingsController;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Domain\Notifications\Email\NotificationEmailComposer;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use WP_REST_Request;

/**
 * Settings → E-mail notifications (specs/services.md §15.8, decision D155): `/settings/email`, its preview and its
 * test e-mail. Administrators only, with the nonce; the test goes to the current administrator's own address and no
 * other, a few times per window; the preview is what the test sends, composed as the job composes its e-mails.
 * Mails are caught with `pre_wp_mail`, so nothing is sent.
 */
final class EmailSettingsTest extends AdminRoutesTestCase
{
    /**
     * Mails `wp_mail()` was asked to send.
     *
     * @var list<array{to: mixed, subject: string, message: string, headers: list<string>}>
     */
    private array $mails = [];

    /**
     * What `pre_wp_mail` answers: true pretends the mail was sent, false that the mailer refused it.
     */
    private bool $mailerAccepts = true;

    public function set_up(): void
    {
        parent::set_up();
        update_option('blogname', 'Fixture & Site');
        add_filter('pre_wp_mail', function (mixed $short, array $atts): bool {
            $headers = $atts['headers'];
            $this->mails[] = [
                'to' => $atts['to'],
                'subject' => (string) $atts['subject'],
                'message' => (string) $atts['message'],
                'headers' => is_array($headers) ? array_values($headers) : [],
            ];

            return $this->mailerAccepts;
        }, 10, 2);
    }

    public function tear_down(): void
    {
        delete_option(OptionNames::EMAIL);
        update_option(OptionNames::MODE, CloudMode::LOCAL);
        parent::tear_down();
    }

    public function test_the_branding_is_saved_validated_and_cleared(): void
    {
        $admin = $this->logIn('administrator');

        $before = $this->body($this->call('GET', '/settings/email'));
        $saved = $this->body(
            $this->call('PUT', '/settings/email', ['brandColor' => '#0A7D4F', 'useSiteLogo' => true])
        );
        $badColor = $this->call('PUT', '/settings/email', ['brandColor' => '#0a7d4f;}', 'useSiteLogo' => true]);
        $badSwitch = $this->call('PUT', '/settings/email', ['brandColor' => '#0a7d4f', 'useSiteLogo' => 'yes']);
        $stored = get_option(OptionNames::EMAIL);
        $cleared = $this->body($this->call('PUT', '/settings/email', ['brandColor' => '', 'useSiteLogo' => false]));

        $this->assertSame([
            'success' => true,
            'brandColor' => null,
            'useSiteLogo' => false,
            'defaultColor' => '#1fa8f5',
            'siteLogo' => false,
            'types' => ['reply', 'comment', 'mention', 'follower', 'follow_request', 'follow_approved'],
            'languages' => ['ar', 'de', 'en', 'es', 'fr', 'he', 'hi', 'it', 'ja', 'pt', 'ru', 'zh'],
            'address' => (string) get_userdata($admin)->user_email,
            'cloud' => false,
        ], $before);
        $this->assertSame('#0a7d4f', $saved['brandColor']);
        $this->assertTrue($saved['useSiteLogo']);
        $this->assertSame([400, 'invalid_value'], [$badColor->get_status(), $this->body($badColor)['code']]);
        $this->assertSame([400, 'invalid_value'], [$badSwitch->get_status(), $this->body($badSwitch)['code']]);
        $this->assertSame(['brandColor' => '#0a7d4f', 'useSiteLogo' => true], $stored, 'Refused values: no change.');
        $this->assertNull($cleared['brandColor']);
        $this->assertFalse(get_option(OptionNames::EMAIL), 'Without branding no option is kept.');
    }

    public function test_only_administrators_reach_the_section(): void
    {
        $this->logIn('editor');

        $routes = [
            ['GET', '/settings/email', null, []],
            ['PUT', '/settings/email', ['brandColor' => '#000000', 'useSiteLogo' => true], []],
            ['GET', '/settings/email/preview', null, ['type' => 'reply', 'language' => 'en']],
            ['POST', '/settings/email/test', ['type' => 'reply', 'language' => 'en'], []],
        ];
        foreach ($routes as [$method, $path, $body, $query]) {
            $this->assertSame(403, $this->call($method, $path, $body, $query)->get_status(), $method . ' ' . $path);
        }
        $this->assertFalse(get_option(OptionNames::EMAIL));
        $this->assertSame([], $this->mails);
    }

    public function test_every_route_needs_the_nonce(): void
    {
        $this->logIn('administrator');

        foreach (
            [
                ['GET', '/settings/email/preview?type=reply&language=en'],
                ['POST', '/settings/email/test'],
                ['PUT', '/settings/email'],
            ] as [$method, $path]
        ) {
            $parts = explode('?', $path, 2);
            $request = new WP_REST_Request($method, '/quelora/v1/admin' . $parts[0]);
            parse_str($parts[1] ?? '', $query);
            $request->set_query_params($query);
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode([
                'type' => 'reply',
                'language' => 'en',
                'brandColor' => '#000000',
                'useSiteLogo' => true,
            ]));

            $this->assertSame(403, rest_do_request($request)->get_status(), $method . ' ' . $path);
        }
        $this->assertSame([], $this->mails);
        $this->assertFalse(get_option(OptionNames::EMAIL));
    }

    public function test_the_preview_is_the_email_the_test_sends(): void
    {
        $this->logIn('administrator');
        update_option(OptionNames::EMAIL, ['brandColor' => '#0a7d4f', 'useSiteLogo' => false]);
        add_filter(
            NotificationEmailComposer::SUBJECT_FILTER,
            static fn (string $subject): string => '[Fixture] ' . $subject
        );

        $preview = $this->body($this->call('GET', '/settings/email/preview', null, [
            'type' => 'reply',
            'language' => 'es',
        ]));
        $sent = $this->call('POST', '/settings/email/test', ['type' => 'reply', 'language' => 'es']);

        $this->assertSame(['success', 'subject', 'html'], array_keys($preview));
        $this->assertSame('[Fixture] Nuevo comentario', $preview['subject']);
        $this->assertStringContainsString('<html lang="es" dir="ltr">', $preview['html']);
        $this->assertStringContainsString('<strong>sample_member</strong>', $preview['html']);
        $this->assertStringContainsString('.header { background-color: #0a7d4f;', $preview['html']);
        $this->assertSame(200, $sent->get_status());
        $this->assertCount(1, $this->mails);
        $this->assertSame($preview['subject'], $this->mails[0]['subject']);
        $this->assertSame($preview['html'], $this->mails[0]['message']);
        $this->assertSame('Content-Type: text/html; charset=UTF-8', $this->mails[0]['headers'][0]);
        $this->assertContains('List-Unsubscribe-Post: List-Unsubscribe=One-Click', $this->mails[0]['headers']);
    }

    public function test_each_type_and_language_has_a_preview(): void
    {
        $this->logIn('administrator');

        foreach (NotificationEmailComposer::KINDS as $type) {
            foreach (EmailSettingsController::LANGUAGES as $language) {
                $response = $this->call('GET', '/settings/email/preview', null, [
                    'type' => $type,
                    'language' => $language,
                ]);
                $this->assertSame(200, $response->get_status(), $type . ' ' . $language);
                $html = $this->body($response)['html'];
                $this->assertStringContainsString('<html lang="' . $language . '"', $html);
                $this->assertSame(
                    in_array($type, ['reply', 'comment', 'mention'], true),
                    str_contains($html, 'class="button"'),
                    $type . ' ' . $language
                );
            }
        }
        $this->assertStringContainsString(
            'dir="rtl"',
            $this->body($this->call('GET', '/settings/email/preview', null, [
                'type' => 'reply',
                'language' => 'he',
            ]))['html']
        );
        $this->assertSame([], $this->mails, 'A preview sends nothing.');
    }

    public function test_an_unknown_type_or_language_is_refused(): void
    {
        $this->logIn('administrator');

        foreach (
            [
                [['type' => 'like', 'language' => 'en'], 'invalid_type'],
                [['type' => 'reply', 'language' => 'xx'], 'invalid_language'],
                [['type' => 'reply', 'language' => '../en'], 'invalid_language'],
                [['type' => 'reply'], 'invalid_language'],
            ] as [$query, $code]
        ) {
            $preview = $this->call('GET', '/settings/email/preview', null, $query);
            $test = $this->call('POST', '/settings/email/test', $query);
            $this->assertSame([400, $code], [$preview->get_status(), $this->body($preview)['code']]);
            $this->assertSame([400, $code], [$test->get_status(), $this->body($test)['code']]);
        }
        $this->assertSame([], $this->mails);
    }

    public function test_the_test_goes_to_the_current_administrator_only(): void
    {
        $other = self::factory()->user->create(['role' => 'administrator', 'user_email' => 'other@example.org']);
        $admin = $this->logIn('administrator');
        $own = (string) get_userdata($admin)->user_email;

        $sent = $this->body($this->call('POST', '/settings/email/test', [
            'type' => 'follower',
            'language' => 'en',
            'to' => 'someone@example.org',
            'address' => 'someone@example.org',
            'user' => $other,
        ]));

        $this->assertSame(['success' => true, 'sent' => true, 'to' => $own], $sent);
        $this->assertCount(1, $this->mails);
        $this->assertSame($own, $this->mails[0]['to']);
    }

    public function test_tests_are_limited_per_administrator(): void
    {
        $first = $this->logIn('administrator');
        for ($i = 0; $i < EmailSettingsController::TEST_LIMIT; ++$i) {
            $this->assertSame(200, $this->call('POST', '/settings/email/test', ['type' => 'reply', 'language' => 'en'])
                ->get_status());
        }

        $refused = $this->call('POST', '/settings/email/test', ['type' => 'reply', 'language' => 'en']);

        $this->assertSame(429, $refused->get_status());
        $this->assertSame('rate_limited', $this->body($refused)['code']);
        $retry = $this->body($refused)['retryAfter'];
        $this->assertGreaterThan(0, $retry);
        $this->assertLessThanOrEqual(EmailSettingsController::TEST_WINDOW, $retry);
        $this->assertCount(EmailSettingsController::TEST_LIMIT, $this->mails);

        // Another administrator has a count of their own.
        $this->logIn('administrator');
        $this->assertSame(200, $this->call('POST', '/settings/email/test', ['type' => 'reply', 'language' => 'en'])
            ->get_status());

        // Once the window has passed, the first can test again.
        wp_set_current_user($first);
        $old = time() - EmailSettingsController::TEST_WINDOW - 1;
        $times = array_fill(0, EmailSettingsController::TEST_LIMIT, $old);
        update_user_meta($first, EmailSettingsController::TEST_META, $times);
        $this->assertSame(200, $this->call('POST', '/settings/email/test', ['type' => 'reply', 'language' => 'en'])
            ->get_status());
    }

    public function test_a_refused_mail_is_reported(): void
    {
        $this->logIn('administrator');
        $this->mailerAccepts = false;

        $failed = $this->call('POST', '/settings/email/test', ['type' => 'mention', 'language' => 'en']);

        $this->assertSame(502, $failed->get_status());
        $this->assertSame(
            [
                'success' => false,
                'sent' => false,
                'code' => 'mail_failed',
                'error' => 'wp_mail() did not accept the e-mail.',
            ],
            $this->body($failed)
        );
        $this->assertCount(1, $this->mails);
    }

    public function test_an_administrator_without_a_valid_address_cannot_test(): void
    {
        $admin = $this->logIn('administrator');
        global $wpdb;
        $wpdb->update($wpdb->users, ['user_email' => 'not-an-address'], ['ID' => $admin]);
        clean_user_cache($admin);

        $refused = $this->call('POST', '/settings/email/test', ['type' => 'reply', 'language' => 'en']);

        $this->assertSame([409, 'no_address'], [$refused->get_status(), $this->body($refused)['code']]);
        $this->assertNull($this->body($this->call('GET', '/settings/email'))['address']);
        $this->assertSame([], $this->mails);
    }

    public function test_in_cloud_mode_the_section_only_reads(): void
    {
        $this->logIn('administrator');
        update_option(OptionNames::MODE, CloudMode::CLOUD);

        $state = $this->call('GET', '/settings/email');
        $preview = $this->call('GET', '/settings/email/preview', null, ['type' => 'reply', 'language' => 'en']);
        $write = $this->call('PUT', '/settings/email', ['brandColor' => '#000000', 'useSiteLogo' => true]);
        $test = $this->call('POST', '/settings/email/test', ['type' => 'reply', 'language' => 'en']);

        $this->assertSame(200, $state->get_status());
        $this->assertTrue($this->body($state)['cloud']);
        $this->assertSame(200, $preview->get_status());
        $this->assertSame([409, 'cloud_mode'], [$write->get_status(), $this->body($write)['code']]);
        $this->assertSame([409, 'cloud_mode'], [$test->get_status(), $this->body($test)['code']]);
        $this->assertFalse(get_option(OptionNames::EMAIL));
        $this->assertSame([], $this->mails);
    }
}
