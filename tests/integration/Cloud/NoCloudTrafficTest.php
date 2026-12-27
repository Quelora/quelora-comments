<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud;

use Quelora\Comments\Admin\AdminMenu;
use Quelora\Comments\Cloud\Availability\CloudAvailability;
use Quelora\Comments\Cloud\Connection\CloudConnection;
use Quelora\Comments\Cloud\Connection\CloudConnectionStore;
use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Cloud\Connection\SiteKey;
use Quelora\Comments\Cloud\Sync\CloudSyncJobs;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;
use WP_Error;

/**
 * Consent (specs/cloud-mode.md §1.2 rules 1 and 4): the loaded plugin sends no request before an administrator saves
 * a connection, and a saved connection is only called by an administrator's Connect or Test, never by loading the
 * plugin, a page view, the admin pages or the settings routes; no page and no settings answer holds a cloud secret.
 * Quelora Cloud's availability switch (decision D165) is no exception: opening the Cloud tab reads the kept answer,
 * and the file is read only when an administrator presses "Check availability" or connects (WordPress.org
 * guideline 7); the request carries no site data.
 *
 * In local mode no cloud hook exists (specs/cloud-mode.md §6.1, stages 5.4 and 5.5): the WordPress events the cloud
 * sync follows, a page view and WordPress's personal data tools queue no cloud job and send nothing, even on a
 * connected site.
 *
 * Every outgoing request of the test site is recorded here, before any other callback could answer it.
 */
final class NoCloudTrafficTest extends AdminRoutesTestCase
{
    /** @var list<string> */
    private array $requests = [];

    public function set_up(): void
    {
        parent::set_up();
        // The menu API lives in wp-admin, which the test suite does not load; the menu globals outlive a test.
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $GLOBALS['menu'] = [];
        $GLOBALS['submenu'] = [];
        add_filter('pre_http_request', [$this, 'record'], 1, 3);
    }

    public function tear_down(): void
    {
        remove_filter('pre_http_request', [$this, 'record'], 1);
        parent::tear_down();
    }

    /**
     * Records the request and answers it with a transport error, so nothing leaves the machine.
     *
     * @param mixed                $preempt Unused.
     * @param array<string, mixed> $args    The request.
     * @param string               $url     The URL.
     */
    public function record($preempt, $args, $url): WP_Error
    {
        unset($preempt);
        $this->requests[] = strtoupper((string) ($args['method'] ?? 'GET')) . ' ' . $url;

        return new WP_Error('http_request_failed', 'Recorded by the test.');
    }

    public function test_an_unconnected_site_sends_nothing(): void
    {
        delete_transient(CloudAvailability::TRANSIENT);
        do_action('init');
        $this->postPage();
        $this->logIn('administrator');
        $this->adminPages();
        $this->assertSame([], $this->requests, 'A page view and the admin pages read nothing, the switch included.');

        $html = $this->everything();

        $this->assertSame([], $this->requests, 'The Cloud tab\'s status reads nothing either: nobody asked.');
        $this->assertStringContainsString('QUELORA_CONFIG', $html, 'The page and the admin pages were rendered.');

        // The switch is read when an administrator asks, and only then (D165).
        $this->assertSame(200, $this->call('POST', '/cloud/availability', [], ['cid' => 'local'])->get_status());
        $this->assertSame(['GET ' . CloudAvailability::URL], $this->requests);
    }

    public function test_a_saved_connection_is_not_called_on_its_own_and_its_secrets_stay_on_the_server(): void
    {
        $options = new WordPressOptionStore();
        update_option(OptionNames::CLIENT_ID, MockCloud::CID);
        (new CloudConnectionStore(
            $options,
            new SecretCipher(new WordPressKeySource()),
            new CloudDevOverrides($options, static fn (): string => wp_get_environment_type())
        ))->save(new CloudConnection(
            MockCloud::CID,
            MockCloud::DASHBOARD,
            MockCloud::PUBLIC_API,
            new SiteKey(MockCloud::KEY_ID, Secret::of(MockCloud::KEY_SECRET)),
            Secret::of(MockCloud::WIDGET_SECRET)
        ));
        // The older plugin's plain-text secret is read too, and encrypted, without a call.
        update_option(OptionNames::CLOUD_WIDGET_SECRET, MockCloud::WIDGET_SECRET);

        $html = $this->everything();

        $this->assertSame([], $this->requests);
        foreach ([MockCloud::KEY_SECRET, MockCloud::WIDGET_SECRET] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
        $stored = (string) get_option(OptionNames::CLOUD_WIDGET_SECRET);
        $this->assertStringNotContainsString(MockCloud::WIDGET_SECRET, $stored, 'Encrypted on first read.');
    }

    public function test_in_local_mode_no_cloud_hook_is_registered_and_wordpress_events_queue_no_cloud_job(): void
    {
        global $wp_filter;
        require_once ABSPATH . 'wp-admin/includes/user.php';
        foreach ($wp_filter as $hook => $callbacks) {
            foreach ($callbacks->callbacks as $registered) {
                foreach ($registered as $callback) {
                    $function = $callback['function'];
                    $class = is_array($function) && is_object($function[0]) ? get_class($function[0]) : '';
                    foreach (['Sync', 'Seo', 'Privacy'] as $namespace) {
                        $prefix = 'Quelora\\Comments\\Cloud\\' . $namespace . '\\';
                        $this->assertStringStartsNotWith($prefix, $class, (string) $hook);
                    }
                }
            }
        }
        $this->saveConnection();

        $postId = self::factory()->post->create(['post_status' => 'publish']);
        wp_update_post(['ID' => $postId, 'post_title' => 'Edited']);
        wp_trash_post($postId);
        wp_untrash_post($postId);
        $userId = self::factory()->user->create(['role' => 'subscriber']);
        wp_update_user(['ID' => $userId, 'first_name' => 'Ivy']);
        wp_delete_user($userId);
        register_post_type('quelora_local', ['public' => true]);
        update_option(OptionNames::POST_TYPES, ['post', 'page', 'quelora_local']);
        $postId = self::factory()->post->create(['post_status' => 'publish']);
        wp_update_post(['ID' => $postId, 'post_status' => 'draft']);
        wp_delete_post($postId, true);
        // A page view (stage 5.5: no SEO snapshot) and WordPress's personal data tools (only the local ones).
        $this->postPage();
        $email = 'ivy-fixture@example.test';
        self::factory()->user->create(['role' => 'subscriber', 'user_email' => $email]);
        $exporters = apply_filters('wp_privacy_personal_data_exporters', []);
        $erasers = apply_filters('wp_privacy_personal_data_erasers', []);
        $this->assertArrayNotHasKey('quelora-comments-cloud', $exporters);
        $this->assertArrayNotHasKey('quelora-comments-cloud', $erasers);
        foreach (array_merge(array_values($exporters), array_values($erasers)) as $tool) {
            $tool['callback']($email, 1);
        }
        do_action(JobScheduler::RUN_HOOK);

        $this->assertSame([], $this->requests);
        global $wpdb;
        $types = CloudSyncJobs::TYPES;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test's count of the plugin's own queue.
        $queued = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE type IN (' . implode(', ', array_fill(0, count($types), '%s')) . ')',
            array_merge([$wpdb->prefix . 'quelora_jobs'], $types)
        ));
        $this->assertSame(0, $queued);
    }

    /**
     * Saves a connection to the mock cloud, as Connect does.
     */
    private function saveConnection(): void
    {
        $options = new WordPressOptionStore();
        update_option(OptionNames::CLIENT_ID, MockCloud::CID);
        (new CloudConnectionStore(
            $options,
            new SecretCipher(new WordPressKeySource()),
            new CloudDevOverrides($options, static fn (): string => wp_get_environment_type())
        ))->save(new CloudConnection(
            MockCloud::CID,
            MockCloud::DASHBOARD,
            MockCloud::PUBLIC_API,
            new SiteKey(MockCloud::KEY_ID, Secret::of(MockCloud::KEY_SECRET)),
            Secret::of(MockCloud::WIDGET_SECRET)
        ));
    }

    /**
     * Runs what a site does without an administrator connecting: WordPress's `init`, a post's page for a visitor,
     * the plugin's admin pages and the admin routes that read the settings, the cloud status and the migration.
     * Returns the HTML and the response bodies.
     */
    private function everything(): string
    {
        do_action('init');
        $html = $this->postPage();

        $this->logIn('administrator');
        $html .= $this->adminPages();
        $reads = [['GET', '/user/clients'], ['GET', '/cloud/status'], ['GET', '/cloud/migration'], ['GET', '/jobs']];
        foreach ($reads as [$method, $path]) {
            $response = $this->call($method, $path, null, ['cid' => 'local']);
            $this->assertSame(200, $response->get_status(), $path);
            $html .= (string) wp_json_encode($this->body($response));
        }

        return $html;
    }

    /**
     * A published post's page as a visitor gets it.
     */
    private function postPage(): string
    {
        $postId = self::factory()->post->create(['post_status' => 'publish', 'comment_status' => 'open']);
        $this->go_to((string) get_permalink($postId));
        // A new script queue, as a page request has: the loader and its configuration print in the footer.
        $GLOBALS['wp_scripts'] = null;
        ob_start();
        do_action('wp_head');
        while (have_posts()) {
            the_post();
            the_content();
        }
        do_action('wp_footer');

        return (string) ob_get_clean();
    }

    /**
     * The plugin's app page and status page.
     */
    private function adminPages(): string
    {
        $menu = $this->menu();
        $menu->addMenu();
        $html = '';
        foreach (['app', 'status'] as $name) {
            $property = new \ReflectionProperty(AdminMenu::class, $name);
            if (PHP_VERSION_ID < 80100) {
                // Needed for a private property before PHP 8.1; deprecated since 8.5.
                $property->setAccessible(true);
            }
            $page = $property->getValue($menu);
            ob_start();
            try {
                $page->render();
            } finally {
                $html .= (string) ob_get_clean();
            }
        }

        return $html;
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
}
