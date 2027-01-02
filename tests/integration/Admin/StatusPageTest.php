<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Admin;

use Quelora\Comments\Admin\AdminMenu;
use Quelora\Comments\Admin\App\AdminPage;
use Quelora\Comments\Admin\StatusPage;
use Quelora\Comments\Domain\Posts\PostBackfillJob;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Integrations\AiClient\FakeAiProvider;
use WP_UnitTestCase;
use WPDieException;

/**
 * The Status page of the Quelora menu, as the loaded plugin registered it.
 */
final class StatusPageTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        // The menu API lives in wp-admin, which the test suite does not load; the menu globals outlive a test.
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $GLOBALS['menu'] = [];
        $GLOBALS['submenu'] = [];
    }

    public function test_an_administrator_sees_the_menu_and_the_status(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        self::factory()->post->create(['post_status' => 'publish']);
        wp_schedule_event(time() + 60, 'hourly', JobScheduler::PURGE_HOOK);

        $this->menu()->addMenu();
        $html = $this->render($this->page());

        $this->assertSame(['Status', StatusPage::CAPABILITY, StatusPage::SLUG], $this->submenuEntry());
        $this->assertStringContainsString('<h1 class="wp-heading-inline">Quelora status</h1>', $html);
        $this->assertStringContainsString(
            '<a href="' . esc_url(admin_url('admin.php?page=' . AdminPage::SLUG)) . '" class="page-title-action">',
            $html,
            'The page is outside the tabs of the app: a link goes back to it.'
        );
        $this->assertStringContainsString((string) QUELORA_COMMENTS_VERSION, $html);
        $this->assertMatchesRegularExpression('#<code>QU-[A-Z0-9]{8}-[A-Z0-9]{5}</code>#', $html, 'Created if none.');
        $this->assertStringContainsString('(current)', $html, 'The schema is up to date.');
        $this->assertStringContainsString('HTTP caching only', $html, 'The test site has no object-cache drop-in.');
        $this->assertStringContainsString('QUELORA_COMMENTS_ENCRYPTION_KEY', $html);
        $this->assertMatchesRegularExpression('#Next activity purge</th><td>(?!Not scheduled)#', $html);
        $this->assertMatchesRegularExpression('#Quelora posts</th><td>[1-9]#', $html, 'The post got its row (D73).');
        $this->assertMatchesRegularExpression(
            '#Secrets that no longer decrypt</th><td>0<#',
            $html,
            'The settings hold no secret and the signing secret, if any, was written with the current key.'
        );
    }

    public function test_the_backfill_and_unreadable_secrets_show(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        update_option(OptionNames::JWT_SECRET, str_repeat('ab', 16) . ':' . str_repeat('cd', 16));
        $this->queueBackfill();

        $html = $this->render($this->page());

        $this->assertStringContainsString('Posts backfill</th><td>Waiting<', $html);
        $this->assertMatchesRegularExpression('#Secrets that no longer decrypt</th><td>1<#', $html);
    }

    public function test_the_import_of_native_comments_shows_its_progress_and_its_button(): void
    {
        global $wpdb;
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $wpdb->query($wpdb->prepare('DELETE FROM %i', $wpdb->comments));
        $post = self::factory()->post->create(['post_status' => 'publish']);
        self::factory()->comment->create_post_comments($post, 2);
        self::factory()->comment->create(['comment_post_ID' => $post, 'comment_approved' => 'spam']);
        $_GET['quelora-import'] = 'queued';

        try {
            $html = $this->render($this->page());
        } finally {
            unset($_GET['quelora-import']);
        }

        $this->assertStringContainsString('<h2>Import of WordPress comments</h2>', $html);
        $this->assertStringContainsString('Importable WordPress comments</th><td>2<', $html);
        $this->assertStringContainsString('Imported</th><td>0<', $html);
        $this->assertStringContainsString('Remaining</th><td>2<', $html);
        $this->assertStringContainsString('Import job</th><td>Not queued<', $html);
        $this->assertStringContainsString('The import was queued. It runs in the background.', $html);
        $this->assertStringContainsString('action="' . esc_url(admin_url('admin-post.php')) . '"', $html);
        $this->assertStringContainsString('name="action" value="quelora_comments_import"', $html);
        $this->assertMatchesRegularExpression('#name="_wpnonce" value="[0-9a-f]{10}"#', $html);
        $this->assertMatchesRegularExpression('#<button type="submit" class="button button-primary">#', $html);
    }

    public function test_the_mode_table_names_who_sends_e_mails_and_the_outside_services(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));

        $local = $this->render($this->page());
        $this->assertStringContainsString('<h2>Mode</h2>', $local);
        $this->assertStringContainsString('Mode</th><td>Local: comments, members and moderation are in this', $local);
        $this->assertStringContainsString('Quelora Cloud connection</th><td>Not connected<', $local);
        $this->assertStringContainsString('Notification e-mails</th><td>Sent by this site (wp_mail)<', $local);
        $this->assertStringContainsString(
            'External services</th><td>Quelora Cloud: none (not connected; nothing is sent to it)<',
            $local
        );

        update_option(OptionNames::MODE, 'cloud');
        try {
            $cloud = $this->render($this->page());
        } finally {
            update_option(OptionNames::MODE, 'local');
        }
        $this->assertStringContainsString('Mode</th><td>Quelora Cloud: comments, members and moderation', $cloud);
        $this->assertStringContainsString('Notification e-mails</th><td>Sent by Quelora Cloud. E-mails this', $cloud);
        $this->assertStringContainsString('Cloud sync jobs</th><td>0 waiting, 0 retrying, 0 failed<', $cloud);
    }

    public function test_ai_moderation_that_is_on_says_whether_anything_can_answer(): void
    {
        if (!FakeAiProvider::available()) {
            $this->markTestSkipped(FakeAiProvider::ABSENT);
        }
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $settings = new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource()));
        FakeAiProvider::install();

        try {
            $off = $this->render($this->page());
            $settings->save(['moderation' => ['enabled' => true]]);
            $missing = $this->render($this->page());
            FakeAiProvider::answers();
            $ready = $this->render($this->page());
            add_filter('wp_supports_ai', '__return_false');
            $disabled = $this->render($this->page());
            remove_filter('wp_supports_ai', '__return_false');
            update_option(OptionNames::MODE, 'cloud');
            $cloud = $this->render($this->page());
        } finally {
            update_option(OptionNames::MODE, 'local');
            FakeAiProvider::reset();
        }

        $this->assertStringNotContainsString('<h2>AI moderation</h2>', $off, 'Nothing to say while it is off.');
        $this->assertStringContainsString('<h2>AI moderation</h2>', $missing);
        $this->assertStringContainsString(
            'State</th><td>On, but nothing can answer<p class="description">No AI provider with text generation is set'
            . ' up in Settings → Connectors. New comments are published without the AI check.</p>',
            $missing
        );
        $this->assertStringContainsString('State</th><td>On: the WordPress AI Client answers<', $ready);
        $this->assertStringContainsString(
            'On, but nothing can answer<p class="description">AI is turned off on this site. New comments',
            $disabled
        );
        $this->assertStringNotContainsString('<h2>AI moderation</h2>', $cloud, 'Quelora Cloud moderates.');
        $this->assertSame([], FakeAiProvider::$requests, 'The screen sends nothing to a model.');
    }

    public function test_a_request_through_a_proxy_warns_until_the_filter_names_the_address(): void
    {
        // Finding S-10: behind a proxy every visitor counts as the proxy unless the site names the real address.
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $plain = $this->render($this->page());
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7, 203.0.113.9';
        $_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.7';
        try {
            $proxied = $this->render($this->page());
            $filter = static fn (string $address): string => $address;
            add_filter('quelora_comments_client_ip', $filter);
            $filtered = $this->render($this->page());
            remove_filter('quelora_comments_client_ip', $filter);
        } finally {
            unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CF_CONNECTING_IP']);
        }

        // The apostrophe is &#039; with the legacy wp_kses() parser and &#39; with the HTML API one (WordPress 7.2).
        $this->assertMatchesRegularExpression(
            '~Client address</th><td>The connection&#0?39;s address \(REMOTE_ADDR\)~',
            $plain
        );
        $this->assertStringNotContainsString('data-qlc-proxy-warning', $plain);
        $this->assertStringContainsString('data-qlc-proxy-warning', $proxied);
        $this->assertStringContainsString('(X-Forwarded-For, CF-Connecting-IP)', $proxied);
        $this->assertStringNotContainsString('198.51.100.7', $proxied, 'Header values are not shown.');
        $this->assertStringContainsString('<code>quelora_comments_client_ip</code> filter', $proxied);
        $this->assertStringNotContainsString('data-qlc-proxy-warning', $filtered);
        $this->assertStringContainsString(
            'Client address</th><td>Named by the <code>quelora_comments_client_ip</code> filter',
            $filtered
        );
    }

    public function test_a_moderator_does_not_see_it(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $this->menu()->addMenu();

        $this->assertNull($this->submenuEntry());
        $this->expectException(WPDieException::class);
        $this->render($this->page());
    }

    /**
     * The menu the loaded plugin hooked on `admin_menu`.
     */
    private function menu(): AdminMenu
    {
        global $wp_filter;
        foreach ($wp_filter['admin_menu']->callbacks ?? [] as $callbacks) {
            foreach ($callbacks as $callback) {
                $function = $callback['function'];
                if (is_array($function) && $function[0] instanceof AdminMenu) {
                    return $function[0];
                }
            }
        }
        $this->fail('The plugin hooks its menu on admin_menu.');
    }

    /**
     * The status page the menu holds.
     */
    private function page(): StatusPage
    {
        $property = new \ReflectionProperty(AdminMenu::class, 'status');
        if (PHP_VERSION_ID < 80100) {
            // Needed for a private property before PHP 8.1; deprecated since 8.5.
            $property->setAccessible(true);
        }
        $page = $property->getValue($this->menu());
        $this->assertInstanceOf(StatusPage::class, $page);

        return $page;
    }

    private function render(StatusPage $page): string
    {
        ob_start();
        try {
            $page->render();
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /**
     * Title, capability and slug of the Status entry of the plugin's menu, or null when there is none.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function submenuEntry(): ?array
    {
        foreach ($GLOBALS['submenu'][AdminPage::SLUG] ?? [] as $item) {
            if (StatusPage::SLUG === ($item[2] ?? null)) {
                return [(string) $item[0], (string) $item[1], (string) $item[2]];
            }
        }

        return null;
    }

    /**
     * A waiting posts backfill job, as PostBackfill queues it.
     */
    private function queueBackfill(): void
    {
        global $wpdb;
        $now = gmdate('Y-m-d H:i:s.000');
        $wpdb->insert((new TableRegistry($wpdb->prefix))->name(TableRegistry::JOBS), [
            '_id' => 'b0b0b0b0b0b0b0b0b0b0b0b0',
            'type' => PostBackfillJob::TYPE,
            'payload' => '{}',
            'status' => 'pending',
            'attempts' => 0,
            'max_attempts' => 3,
            'run_after' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
