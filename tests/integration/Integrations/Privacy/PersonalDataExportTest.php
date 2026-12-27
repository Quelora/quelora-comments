<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Integrations\Privacy;

use Quelora\Comments\Cloud\Legal\CloudLegal;
use Quelora\Comments\Integrations\Privacy\PrivacyPolicyText;
use Quelora\Comments\Integrations\Privacy\PrivacyTools;

/**
 * The personal data exporters (stage 4.9): one per group, each paged, holding the member's own data only.
 */
final class PersonalDataExportTest extends PrivacyTestCase
{
    public function test_the_plugin_registers_its_exporters_and_its_eraser(): void
    {
        $exporters = apply_filters('wp_privacy_personal_data_exporters', []);
        $erasers = apply_filters('wp_privacy_personal_data_erasers', []);

        foreach (self::GROUPS as $group) {
            $this->assertArrayHasKey('quelora-comments-' . $group, $exporters);
            $this->assertIsCallable($exporters['quelora-comments-' . $group]['callback']);
            $this->assertNotEmpty($exporters['quelora-comments-' . $group]['exporter_friendly_name']);
        }
        $this->assertArrayHasKey(PrivacyTools::ERASER, $erasers);
        $this->assertIsCallable($erasers[PrivacyTools::ERASER]['callback']);
        $this->assertSame('Quelora Comments', $erasers[PrivacyTools::ERASER]['eraser_friendly_name']);
    }

    public function test_the_profile_holds_identity_settings_and_status(): void
    {
        $this->buildScenario();

        [$items, $pages] = $this->export('profile', self::EMAIL);

        $this->assertSame(1, $pages);
        $this->assertCount(1, $items);
        $this->assertSame('quelora-comments-profile', $items[0]['group_id']);
        $values = self::values($items[0]);
        $this->assertSame('zebraquill', $values['Handle']);
        $this->assertSame('Ximena', $values['First name']);
        $this->assertSame('Quorndale', $values['Last name']);
        $this->assertSame(self::EMAIL, $values['Email']);
        $this->assertSame('https://example.org/avatars/zebraquill.png', $values['Picture']);
        $this->assertSame('Yes', $values['Email notifications']);
        $this->assertSame('everyone', $values['Activity visible to']);
        $this->assertSame('No', $values['Banned']);
        $this->assertSame('2026-12-05 00:00:00 UTC', $values['Profile created']);
    }

    public function test_the_social_accounts_are_one_item_with_whatsapps_audience(): void
    {
        $this->buildScenario();

        [$items] = $this->export('social-links', self::EMAIL);

        $this->assertCount(1, $items);
        $this->assertSame('quelora-comments-social-links', $items[0]['group_id']);
        $this->assertSame('Profile links', $items[0]['group_label']);
        $this->assertSame(
            ['X' => 'zebraquillx', 'WhatsApp' => '+5491155550199', 'Who can see WhatsApp' => 'Only me'],
            self::values($items[0])
        );
        [$others] = $this->export('social-links', 'otherwren@example.org');
        $this->assertSame([], $others, 'A member without accounts.');
    }

    public function test_comments_include_replies_and_removed_ones_with_their_post(): void
    {
        $this->buildScenario();

        [$items] = $this->export('comments', self::EMAIL);

        $byText = [];
        foreach ($items as $item) {
            $values = self::values($item);
            $byText[$values['Comment']] = $values;
        }
        $this->assertSame(
            [self::SECRET . ' alpha', self::SECRET . ' beta', self::SECRET . ' gamma', self::SECRET . ' delta'],
            array_keys($byText),
            'Only the member\'s comments, in creation order.'
        );
        $this->assertSame('Comment', $byText[self::SECRET . ' alpha']['Type']);
        $this->assertSame('Published', $byText[self::SECRET . ' alpha']['Status']);
        $this->assertSame('First post', $byText[self::SECRET . ' alpha']['Post']);
        $this->assertSame('https://example.org/first-post/', $byText[self::SECRET . ' alpha']['Post URL']);
        $this->assertSame('Reply', $byText[self::SECRET . ' beta']['Type']);
        $this->assertSame('Second post', $byText[self::SECRET . ' beta']['Post']);
        $this->assertSame('Deleted by its author', $byText[self::SECRET . ' gamma']['Status']);
        $this->assertSame('Hidden by a moderator', $byText[self::SECRET . ' delta']['Status']);
        $this->assertSame('quelora-comments-comments-' . $this->mine['top']->id, $items[0]['item_id']);
    }

    public function test_likes_bookmarks_shares_blocks_reports_and_notifications(): void
    {
        $this->buildScenario();

        [$likes] = $this->export('likes', self::EMAIL);
        $this->assertSame(
            [['Post', 'First post'], ['Comment', 'Second post']],
            array_map(
                static fn (array $item): array => [self::values($item)['Liked'], self::values($item)['Post']],
                $likes
            )
        );
        $this->assertStringNotContainsString('A comment by Olive', (string) wp_json_encode($likes));

        [$bookmarks] = $this->export('bookmarks', self::EMAIL);
        $this->assertCount(1, $bookmarks);
        $this->assertSame('https://example.org/second-post/', self::values($bookmarks[0])['Post URL']);

        [$shares] = $this->export('shares', self::EMAIL);
        $this->assertCount(1, $shares, 'Another member\'s share of the same post is not the member\'s.');
        $this->assertSame('First post', self::values($shares[0])['Post']);

        [$blocks] = $this->export('blocks', self::EMAIL);
        $this->assertCount(1, $blocks, 'Blocks the member made; being blocked is another member\'s data.');
        $this->assertSame($this->third->name, self::values($blocks[0])['Blocked member']);

        [$reports] = $this->export('reports', self::EMAIL);
        $this->assertCount(2, $reports);
        $comment = self::values($reports[0]);
        $this->assertSame('Comment', $comment['Reported']);
        $this->assertSame('spam', $comment['Reason']);
        $this->assertSame(self::SECRET . ' report', $comment['Details']);
        $this->assertSame('Second post', $comment['Post']);
        $this->assertSame('Member', self::values($reports[1])['Reported']);
        $this->assertStringNotContainsString('Reported by Olive', (string) wp_json_encode($reports));

        [$notifications] = $this->export('notifications', self::EMAIL);
        $this->assertCount(1, $notifications, 'Only what others addressed to the member.');
        $notification = self::values($notifications[0]);
        $this->assertSame('Reply', $notification['Notification']);
        $this->assertSame($this->other->name, $notification['From']);
        $this->assertSame(self::SECRET . ' alpha', $notification['About']);
    }

    public function test_follows_both_ways_and_follow_requests(): void
    {
        $this->buildScenario();

        [$follows] = $this->export('follows', self::EMAIL);
        $this->assertSame(
            [['Follows', $this->other->name], ['Followed by', $this->other->name]],
            array_map(
                static fn (array $item): array => [self::values($item)['Relation'], self::values($item)['Member']],
                $follows
            ),
            'Theo following Olive is not the member\'s.'
        );
        $this->assertMatchesRegularExpression('/^2026-12-05 [\\d:]{8} UTC$/', self::values($follows[0])['Date']);

        [$requests] = $this->export('follow-requests', self::EMAIL);
        $this->assertCount(2, $requests);
        $sent = self::values($requests[0]);
        $this->assertSame(
            ['Sent', $this->third->name, 'Pending'],
            [$sent['Request'], $sent['Member'], $sent['Status']]
        );
        $this->assertArrayNotHasKey('Answered', $sent);
        $received = self::values($requests[1]);
        $this->assertSame(
            ['Received', $this->third->name, 'Rejected', $received['Date']],
            [$received['Request'], $received['Member'], $received['Status'], $received['Answered']]
        );
    }

    public function test_long_lists_are_paged(): void
    {
        $this->buildScenario();
        $tools = $this->tools(100, 3);

        [$items, $pages] = $this->export('comments', self::EMAIL, $tools);

        $this->assertSame(2, $pages, 'Four comments in pages of three.');
        $this->assertCount(4, $items);
        $this->assertCount(4, array_unique(array_column($items, 'item_id')));

        [$exact, $exactPages] = $this->export('comments', self::EMAIL, $this->tools(100, 2));
        $this->assertSame(3, $exactPages, 'A full last page is followed by an empty one that says done.');
        $this->assertCount(4, $exact);
    }

    public function test_nothing_is_exported_for_an_address_without_a_profile(): void
    {
        $this->buildScenario();
        $this->userId('quiet@example.org');

        foreach (['quiet@example.org', 'nobody@example.org'] as $email) {
            foreach (['profile', 'comments', 'likes', 'notifications'] as $group) {
                [$items, $pages] = $this->export($group, $email);
                $this->assertSame([], $items);
                $this->assertSame(1, $pages);
            }
        }
    }

    public function test_the_guests_placeholder_is_never_exported(): void
    {
        $this->buildScenario();

        foreach (['guest', 'guest@example.org'] as $email) {
            [$items] = $this->export('comments', $email);
            $this->assertSame([], $items);
        }
    }

    public function test_the_policy_text_is_added_in_wp_admin_only(): void
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
        $store = new \ReflectionProperty(\WP_Privacy_Policy_Content::class, 'policy_content');
        if (PHP_VERSION_ID < 80100) {
            $store->setAccessible(true);
        }
        $saved = $store->getValue();
        $store->setValue(null, []);

        // Outside wp-admin: nothing is added, and WordPress reports no incorrect usage (the test would fail).
        $this->tools()->addPolicyContent();
        $outside = $store->getValue();

        // Inside wp-admin, during admin_init (marked as running, so no other admin_init callback runs here).
        global $wp_current_filter;
        set_current_screen('options-privacy');
        $wp_current_filter[] = 'admin_init';
        $this->tools()->addPolicyContent();
        array_pop($wp_current_filter);
        set_current_screen('front');
        $inside = $store->getValue();
        $store->setValue(null, $saved);

        $this->assertSame([], $outside);
        $this->assertContains('Quelora Comments', array_column($inside, 'plugin_name'));
    }

    public function test_the_policy_text_names_the_services_the_plugin_calls(): void
    {
        $html = PrivacyPolicyText::html();

        foreach (
            [
                'Akismet',
                'Cloudflare Turnstile',
                'Google reCAPTCHA',
                'Perspective',
                'Detoxifi',
                'the AI provider this site set up in Settings → Connectors',
                'Google Cloud Translation',
                'Detect Language',
                'Giphy',
                'https://giphy.com/privacy',
                'Gravatar',
                'Quelora Cloud',
                CloudLegal::PRIVACY_URL,
            ] as $service
        ) {
            $this->assertStringContainsString($service, $html);
        }
        // The AI moderation asks through WordPress's AI Client: the plugin names no AI service of its own.
        foreach (['OpenAI', 'Gemini', 'Grok', 'DeepSeek'] as $earlier) {
            $this->assertStringNotContainsString($earlier, $html);
        }
        $this->assertStringContainsString(
            'This site sends it the profile of every account on this site, whether or not it comments.',
            $html,
            'Cloud sync sends every account, e-mail included (D97).'
        );
        // Compared with entities decoded: WordPress 7.2's kses writes `esc_html()`'s `&#039;` as `&#39;`.
        $this->assertSame(
            html_entity_decode($html, ENT_QUOTES | ENT_HTML5),
            html_entity_decode(wp_kses_post($html), ENT_QUOTES | ENT_HTML5),
            'The text survives the policy guide\'s own filtering.'
        );
        $this->assertStringContainsString('privacy-policy-tutorial', $html);
    }
}
