<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Notifications\Email;

use InvalidArgumentException;
use Quelora\Comments\Domain\Notifications\Email\ComposedEmail;
use Quelora\Comments\Domain\Notifications\Email\NotificationEmailComposer;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use WP_UnitTestCase;

/**
 * The notification e-mail as NotificationEmailComposer makes it for the job and for the settings' preview
 * (specs/services.md §15.8, decision D155): without branding and without a filter it is byte for byte the e-mail the
 * plugin sent before (the golden files were rendered by the template of plugin `main` before D155); the branding
 * applies first, then the four filters, whose values are validated before they are used.
 */
final class NotificationEmailComposerTest extends WP_UnitTestCase
{
    /** 2025-12-10, for the copyright year. */
    private const NOW = 1_765_400_000_000;

    private const UNSUBSCRIBE = 'https://example.org/?quelora_unsubscribe=5f1a2b3c4d5e6f7a8b9c0d1e&quelora_sig=c2ln';

    private const ACTION = 'https://example.org/a-post/#QUELORA-Q-entity1-c1-c2';

    private const QUOTED = '<b>bold</b> & "quoted" {name}';

    private string $privacy = 'https://example.org/privacy/';

    public function set_up(): void
    {
        parent::set_up();
        update_option('blogname', 'Fixture & Site');
        add_filter('privacy_policy_url', fn (): string => $this->privacy);
    }

    public function tear_down(): void
    {
        delete_option(OptionNames::EMAIL);
        remove_theme_mod('custom_logo');
        parent::tear_down();
    }

    public function test_without_branding_or_filters_the_email_is_unchanged(): void
    {
        $reply = $this->compose('reply', 'en');
        $this->privacy = '';
        $follower = $this->compose('follower', 'he');

        $this->assertSame(self::golden('reply-en.html'), $reply->html);
        $this->assertSame('New comment', $reply->subject);
        $this->assertSame([
            'List-Unsubscribe: <' . self::UNSUBSCRIBE . '>',
            'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
        ], $reply->headers);
        $this->assertSame(self::golden('follower-he.html'), $follower->html);
        $this->assertSame($reply->headers, $follower->headers);
    }

    public function test_every_filter_receives_the_same_context(): void
    {
        $contexts = [];
        foreach (
            [
                NotificationEmailComposer::COLORS_FILTER,
                NotificationEmailComposer::HTML_FILTER,
                NotificationEmailComposer::SUBJECT_FILTER,
                NotificationEmailComposer::HEADERS_FILTER,
            ] as $hook
        ) {
            add_filter($hook, static function (mixed $value, array $context) use ($hook, &$contexts): mixed {
                $contexts[$hook] = $context;

                return $value;
            }, 10, 2);
        }

        $email = $this->compose('mention', 'es');

        $expected = ['type' => 'mention', 'language' => 'es', 'locale' => 'en_US', 'user_id' => 7];
        $this->assertSame(
            [
                NotificationEmailComposer::COLORS_FILTER => $expected,
                NotificationEmailComposer::HTML_FILTER => $expected,
                NotificationEmailComposer::SUBJECT_FILTER => $expected,
                NotificationEmailComposer::HEADERS_FILTER => $expected,
            ],
            $contexts
        );
        $this->assertStringNotContainsString(self::UNSUBSCRIBE, (string) wp_json_encode($contexts));
        $this->assertSame('Nueva mención', $email->subject, 'Returning the value unchanged changes nothing.');
    }

    public function test_the_colors_filter_takes_hexadecimal_colors_of_known_names_only(): void
    {
        add_filter(NotificationEmailComposer::COLORS_FILTER, static fn (array $colors): array => [
            'primary' => '#0A7D4F',
            'text' => 'red',
            'border' => '#000; } </style><script>alert(1)</script>',
            'unknown' => '#123456',
        ] + $colors);

        $html = $this->compose('reply', 'en')->html;

        $this->assertStringContainsString('.header { background-color: #0A7D4F;', $html);
        $this->assertStringNotContainsString('#1fa8f5', $html);
        $this->assertStringContainsString('color: #333333;', $html, 'Not a color: the text keeps its own.');
        $this->assertStringContainsString('border-top: 1px solid #EEEEEE;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('#123456', $html);
    }

    public function test_a_colors_filter_that_returns_no_array_changes_nothing(): void
    {
        add_filter(NotificationEmailComposer::COLORS_FILTER, static fn (): string => '#000000');

        $this->assertSame(self::golden('reply-en.html'), $this->compose('reply', 'en')->html);
    }

    public function test_the_html_filter_replaces_the_document_when_it_returns_one(): void
    {
        add_filter(
            NotificationEmailComposer::HTML_FILTER,
            static fn (string $html): string => str_replace('</body>', '<p>Fixture footer</p></body>', $html)
        );
        $this->assertStringContainsString('<p>Fixture footer</p></body>', $this->compose('reply', 'en')->html);

        remove_all_filters(NotificationEmailComposer::HTML_FILTER);
        foreach ([null, '', 42, ['<p>no</p>']] as $value) {
            add_filter(NotificationEmailComposer::HTML_FILTER, static fn (): mixed => $value);
            $this->assertSame(self::golden('reply-en.html'), $this->compose('reply', 'en')->html);
            remove_all_filters(NotificationEmailComposer::HTML_FILTER);
        }
    }

    public function test_the_subject_filter_changes_the_subject_line_only_and_on_one_line(): void
    {
        add_filter(
            NotificationEmailComposer::SUBJECT_FILTER,
            static fn (string $subject): string => "[Fixture]\r\nBcc: someone@example.org\t" . $subject
        );

        $email = $this->compose('reply', 'en');

        $this->assertSame('[Fixture] Bcc: someone@example.org New comment', $email->subject);
        $this->assertStringContainsString('<title>New comment</title>', $email->html);

        foreach (['', "\r\n", null, ['x']] as $value) {
            remove_all_filters(NotificationEmailComposer::SUBJECT_FILTER);
            add_filter(NotificationEmailComposer::SUBJECT_FILTER, static fn (): mixed => $value);
            $this->assertSame('New comment', $this->compose('reply', 'en')->subject);
        }
    }

    public function test_the_headers_filter_adds_headers_but_keeps_the_unsubscribe_headers(): void
    {
        add_filter(NotificationEmailComposer::HEADERS_FILTER, static fn (array $headers): array => [
            'Reply-To: support@example.org',
            'list-unsubscribe: <https://elsewhere.example/>',
            'List-Unsubscribe-Post: nothing',
            'Content-Type: text/plain',
            "X-Fixture: one\r\nBcc: someone@example.org",
            'Not a header',
            42,
            'X-Campaign: notifications',
        ]);

        $headers = $this->compose('reply', 'en')->headers;

        $this->assertSame([
            'List-Unsubscribe: <' . self::UNSUBSCRIBE . '>',
            'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
            'Reply-To: support@example.org',
            'X-Campaign: notifications',
        ], $headers);
    }

    public function test_a_headers_filter_that_returns_nothing_keeps_the_plugins_headers(): void
    {
        add_filter(NotificationEmailComposer::HEADERS_FILTER, '__return_empty_array');

        $this->assertSame([
            'List-Unsubscribe: <' . self::UNSUBSCRIBE . '>',
            'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
        ], $this->compose('reply', 'en')->headers);
    }

    public function test_the_brand_color_paints_the_header_and_the_button_and_filters_run_after_it(): void
    {
        update_option(OptionNames::EMAIL, ['brandColor' => '#0a7d4f', 'useSiteLogo' => false]);
        $seen = null;
        add_filter(NotificationEmailComposer::COLORS_FILTER, static function (array $colors) use (&$seen): array {
            $seen = $colors['primary'];

            return $colors;
        });

        $html = $this->compose('reply', 'en')->html;

        $this->assertSame('#0a7d4f', $seen);
        $this->assertStringContainsString('.header { background-color: #0a7d4f;', $html);
        $this->assertStringContainsString('background-color: #0a7d4f; color: #ffffff !important;', $html);
        $this->assertStringContainsString('.fallback-link a { color: #0a7d4f;', $html);
        $this->assertSame(
            str_replace('#1fa8f5', '#0a7d4f', self::golden('reply-en.html')),
            $html,
            'Only the primary color changes.'
        );

        add_filter(NotificationEmailComposer::COLORS_FILTER, static fn (array $colors): array => [
            'primary' => '#222222',
        ] + $colors, 20);
        $this->assertStringContainsString('.header { background-color: #222222;', $this->compose('reply', 'en')->html);
    }

    public function test_the_logo_replaces_the_name_in_the_header_when_the_site_has_one(): void
    {
        update_option(OptionNames::EMAIL, ['brandColor' => null, 'useSiteLogo' => true]);

        // Neither a custom logo nor a site icon: the name stays.
        $this->assertSame(self::golden('reply-en.html'), $this->compose('reply', 'en')->html);

        add_filter('get_site_icon_url', static fn (): string => 'https://example.org/icon.png?a=1&b="2"');
        $icon = $this->compose('reply', 'en')->html;
        $this->assertStringContainsString(
            '<a href="http://example.org/" class="header-logo"><img src="https://example.org/icon.png?a=1&#038;b=2"'
                . ' alt="Fixture &amp; Site" style="display: block; max-width: 200px; max-height: 60px; border: 0;'
                . ' margin: 0 auto;"></a>',
            $icon
        );
        $this->assertStringContainsString('© 2025 Fixture &amp; Site.', $icon, 'The footer keeps the name.');

        $logo = self::factory()->attachment->create_object([
            'file' => '2025/12/fixture-logo.png',
            'post_mime_type' => 'image/png',
        ]);
        set_theme_mod('custom_logo', $logo);
        $this->assertMatchesRegularExpression(
            '#<img src="[^"]*/2025/12/fixture-logo\.png" alt="Fixture &amp; Site"#',
            $this->compose('reply', 'en')->html,
            'A custom logo comes before the site icon.'
        );

        update_option(OptionNames::EMAIL, ['brandColor' => null, 'useSiteLogo' => false]);
        $this->assertSame(self::golden('reply-en.html'), $this->compose('reply', 'en')->html, 'Switched off.');
    }

    public function test_the_follow_emails_have_no_button_even_with_a_link(): void
    {
        foreach (['follower', 'follow_request', 'follow_approved'] as $kind) {
            $html = $this->compose($kind, 'en')->html;
            $this->assertStringNotContainsString('class="button"', $html, $kind);
            $this->assertStringNotContainsString(self::ACTION, $html, $kind);
        }
    }

    public function test_an_unknown_kind_is_a_programming_error(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->compose('like', 'en');
    }

    public function test_the_locale_of_the_fixed_strings_follows_the_account_then_the_site_then_english(): void
    {
        $this->assertSame('es_AR', NotificationEmailComposer::locale('es', 'es_AR', 'es_ES'));
        $this->assertSame('es_ES', NotificationEmailComposer::locale('es', 'de_DE', 'es_ES'));
        $this->assertSame('en_US', NotificationEmailComposer::locale('es', 'de_DE', 'fr_FR'));
    }

    private function compose(string $kind, string $language): ComposedEmail
    {
        return Plugin::notificationEmailComposer(new FixedClock(self::NOW))->compose(
            kind: $kind,
            actorName: 'fixture_two',
            quoted: self::QUOTED,
            actionUrl: self::ACTION,
            language: $language,
            locale: 'en_US',
            userId: 7,
            unsubscribeUrl: self::UNSUBSCRIBE
        );
    }

    /**
     * A document the plugin sent before D155, for the inputs of compose().
     */
    private static function golden(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 5) . '/tests/fixtures/email/' . $name);
    }
}
