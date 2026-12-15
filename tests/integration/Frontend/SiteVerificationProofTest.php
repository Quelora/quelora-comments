<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Frontend;

use Quelora\Comments\Cloud\SiteVerification\SiteVerification;
use Quelora\Comments\Frontend\SiteVerificationProof;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_UnitTestCase;

/**
 * Where the site verification token is published (decision D156, the portal's ADR 0058): the file
 * `/.well-known/quelora-site-verification.txt` answered on `parse_request`, and the meta tag in the front page's head;
 * nothing at all without a live token.
 */
final class SiteVerificationProofTest extends WP_UnitTestCase
{
    private const TOKEN = 'pastedTokenAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    /** @var list<array{status: int, headers: array<string, string>, body: string}> */
    private array $sent = [];

    /** @var array<string, mixed> */
    private array $server = [];

    public function set_up(): void
    {
        parent::set_up();
        $this->server = $_SERVER;
    }

    public function tear_down(): void
    {
        $_SERVER = $this->server;
        delete_option(OptionNames::SITE_VERIFICATION);
        parent::tear_down();
    }

    public function test_the_file_carries_the_token_with_its_headers(): void
    {
        $this->paste();

        $this->request('GET', '/.well-known/quelora-site-verification.txt');
        $this->request('GET', '/.well-known/quelora-site-verification.txt?ver=1');
        $this->request('HEAD', '/.well-known/quelora-site-verification.txt');

        $this->assertCount(3, $this->sent);
        $this->assertSame(200, $this->sent[0]['status']);
        $this->assertSame(self::TOKEN . "\n", $this->sent[0]['body']);
        $this->assertSame('text/plain; charset=utf-8', $this->sent[0]['headers']['Content-Type']);
        $this->assertSame('no-store', $this->sent[0]['headers']['Cache-Control']);
        $this->assertSame('noindex', $this->sent[0]['headers']['X-Robots-Tag']);
        $this->assertSame(self::TOKEN . "\n", $this->sent[1]['body']);
        $this->assertSame('', $this->sent[2]['body'], 'HEAD gets the headers only.');
    }

    public function test_other_requests_go_on(): void
    {
        $this->paste();

        foreach (
            [
                ['GET', '/'],
                ['GET', '/.well-known/quelora-site-verification.txt/'],
                ['GET', '/.well-known/quelora-site-verification'],
                ['GET', '/blog/.well-known/quelora-site-verification.txt'],
                ['GET', '/.WELL-KNOWN/quelora-site-verification.txt'],
                ['POST', '/.well-known/quelora-site-verification.txt'],
            ] as [$method, $path]
        ) {
            $this->request($method, $path);
        }

        $this->assertSame([], $this->sent);
    }

    public function test_the_file_follows_the_home_urls_path(): void
    {
        $this->paste();
        $proof = $this->proof('/blog/');

        $this->assertNull($proof->answer('GET', '/.well-known/quelora-site-verification.txt'));
        $this->assertSame(
            self::TOKEN . "\n",
            $proof->answer('GET', '/blog/.well-known/quelora-site-verification.txt')['body'] ?? null
        );
    }

    public function test_without_a_live_token_nothing_is_sent(): void
    {
        $this->request('GET', '/.well-known/quelora-site-verification.txt');
        update_option(OptionNames::SITE_VERIFICATION, [
            'pasted' => ['token' => self::TOKEN, 'savedAt' => time() - SiteVerification::PASTED_TTL - 1],
        ]);
        $this->request('GET', '/.well-known/quelora-site-verification.txt');

        $this->assertSame([], $this->sent);
    }

    public function test_without_a_token_wordpress_answers_its_404(): void
    {
        $this->set_permalink_structure('/%postname%/');
        $this->assertTrue($this->pluginServesTheProof(), 'The plugin answers parse_request.');

        $this->go_to(home_url('/.well-known/quelora-site-verification.txt'));

        $this->assertTrue(is_404());
    }

    public function test_the_meta_tag_is_on_the_front_page_only(): void
    {
        $this->paste();
        $post = self::factory()->post->create(['post_status' => 'publish']);

        $this->go_to(home_url('/'));
        $front = $this->head();
        $this->go_to((string) get_permalink($post));
        $single = $this->head();
        delete_option(OptionNames::SITE_VERIFICATION);
        $this->go_to(home_url('/'));
        $none = $this->head();

        $this->assertStringContainsString(
            '<meta name="quelora-site-verification" content="' . self::TOKEN . '">',
            $front
        );
        $this->assertStringNotContainsString('quelora-site-verification', $single);
        $this->assertStringNotContainsString('quelora-site-verification', $none);
    }

    public function test_the_front_page_reads_the_option_only_from_the_autoloaded_ones(): void
    {
        $queries = [];
        $record = static function (string $query) use (&$queries): string {
            if (str_contains($query, OptionNames::SITE_VERIFICATION)) {
                $queries[] = $query;
            }

            return $query;
        };

        $this->go_to(home_url('/'));
        // As on a new request without a persistent object cache: no option is remembered as missing.
        wp_cache_delete('notoptions', 'options');
        add_filter('query', $record);
        $none = $this->head();
        remove_filter('query', $record);
        $this->paste();
        $this->go_to(home_url('/'));
        add_filter('query', $record);
        $front = $this->head();
        remove_filter('query', $record);

        $this->assertStringNotContainsString('quelora-site-verification', $none);
        $this->assertStringContainsString('name="quelora-site-verification"', $front);
        $this->assertSame([], $queries, 'Without a token no query; with one, it comes with the autoloaded options.');
    }

    public function test_a_static_front_page_carries_the_meta_tag(): void
    {
        $this->paste();
        $page = self::factory()->post->create(['post_type' => 'page', 'post_status' => 'publish']);
        $blog = self::factory()->post->create(['post_type' => 'page', 'post_status' => 'publish']);
        update_option('show_on_front', 'page');
        update_option('page_on_front', $page);
        update_option('page_for_posts', $blog);

        $this->go_to(home_url('/'));
        $front = $this->head();
        $this->go_to((string) get_permalink($blog));
        $posts = $this->head();

        $this->assertStringContainsString('name="quelora-site-verification"', $front);
        $this->assertStringNotContainsString('quelora-site-verification', $posts);
    }

    /**
     * Stores a pasted token through the plugin's own class.
     */
    private function paste(): void
    {
        (new SiteVerification(new WordPressOptionStore(), static fn (): int => time()))->paste(self::TOKEN);
    }

    /**
     * A proof whose answers are recorded instead of sent.
     */
    private function proof(string $homePath = '/'): SiteVerificationProof
    {
        return new SiteVerificationProof(
            new SiteVerification(new WordPressOptionStore(), static fn (): int => time()),
            static fn (): string => $homePath,
            function (array $answer): void {
                $this->sent[] = $answer;
            }
        );
    }

    /**
     * Runs the proof's `parse_request` callback for a request.
     */
    private function request(string $method, string $uri): void
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $uri;
        $this->proof()->onParseRequest();
    }

    /**
     * What the plugin's `wp_head` callbacks print.
     */
    private function head(): string
    {
        ob_start();
        do_action('wp_head');

        return (string) ob_get_clean();
    }

    /**
     * Whether the loaded plugin registered a SiteVerificationProof on `parse_request`.
     */
    private function pluginServesTheProof(): bool
    {
        foreach ($GLOBALS['wp_filter']['parse_request']->callbacks ?? [] as $callbacks) {
            foreach ($callbacks as $callback) {
                if (is_array($callback['function']) && $callback['function'][0] instanceof SiteVerificationProof) {
                    return true;
                }
            }
        }

        return false;
    }
}
