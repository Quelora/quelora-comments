<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Usage;

use Quelora\Comments\Domain\Notifications\Email\WordPressMail;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteResponse;
use Quelora\Comments\Infrastructure\Usage\ExternalSpend;
use Quelora\Comments\Infrastructure\Usage\MeteredRemoteHttp;
use Quelora\Comments\Infrastructure\Usage\RequestSampler;
use Quelora\Comments\Infrastructure\Usage\UsageBuffer;
use Quelora\Comments\Infrastructure\Usage\UsageHooks;
use Quelora\Comments\Infrastructure\Usage\UsageRepository;
use Quelora\Comments\Integrations\Translation\MeteredTranslator;
use Quelora\Comments\Integrations\Translation\TextTranslator;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * What the plugin measures as it runs (stage 10, specs/usage-capacity.md §3): one request in N of its REST namespace,
 * every call to an outside service and every push batch (stage 9's action), written once at the end of the request;
 * never an address or a member; and the sampler's own cost stays within its budget.
 */
final class UsageMeasuresTest extends WP_UnitTestCase
{
    private UsageHooks $hooks;

    public function set_up(): void
    {
        parent::set_up();
        $this->hooks = self::pluginHooks();
        $this->hooks->flush();
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM %i', $wpdb->prefix . TableRegistry::USAGE));
        $GLOBALS['wp_rest_server'] = null;
    }

    public function tear_down(): void
    {
        remove_all_filters(RequestSampler::RATE_FILTER);
        $this->hooks->flush();
        $GLOBALS['wp_rest_server'] = null;
        unset($_SERVER['REMOTE_ADDR']);
        parent::tear_down();
    }

    /**
     * The plugin's own usage hooks, as registered on `shutdown`.
     */
    private static function pluginHooks(): UsageHooks
    {
        foreach ($GLOBALS['wp_filter']['shutdown']->callbacks ?? [] as $callbacks) {
            foreach ($callbacks as $callback) {
                $function = $callback['function'];
                if (is_array($function) && $function[0] instanceof UsageHooks) {
                    return $function[0];
                }
            }
        }
        self::fail('The plugin registers its usage hooks.');
    }

    /**
     * The table's rows by metric, after the request's buffer is written.
     *
     * @return array<string, array<string, mixed>>
     */
    private function rows(): array
    {
        $this->hooks->flush();
        global $wpdb;

        return array_column(
            (array) $wpdb->get_results(
                $wpdb->prepare('SELECT * FROM %i', $wpdb->prefix . TableRegistry::USAGE),
                ARRAY_A
            ),
            null,
            'metric'
        );
    }

    public function test_a_drawn_request_counts_for_n_requests_of_its_family(): void
    {
        add_filter(RequestSampler::RATE_FILTER, static fn (): int => 1);
        rest_do_request(new WP_REST_Request('GET', '/quelora/v1/health'));
        rest_do_request(new WP_REST_Request('GET', '/quelora/v1/health'));
        rest_do_request(new WP_REST_Request('GET', '/wp/v2/types'));

        $rows = $this->rows();
        $this->assertArrayHasKey('rest.config.read', $rows);
        $row = $rows['rest.config.read'];
        $this->assertSame(['2', '2'], [$row['events'], $row['samples']], 'Another namespace is not measured.');
        $this->assertGreaterThan(0, (int) $row['peak'], 'Peak memory, in KiB.');
        $this->assertSame((string) (intdiv(time(), 3600) * 3600), $row['hour_start']);
        foreach (array_keys($rows) as $metric) {
            $this->assertContains($metric, ['rest.config.read', 'cron.overdue']);
        }
    }

    public function test_a_route_in_another_case_is_measured_in_its_family(): void
    {
        add_filter(RequestSampler::RATE_FILTER, static fn (): int => 1);
        // WordPress matches routes without regard to case, so this request reaches `/quelora/v1/health`.
        rest_do_request(new WP_REST_Request('GET', '/QUELORA/V1/Health'));

        $rows = $this->rows();
        $this->assertArrayHasKey('rest.config.read', $rows, 'Measured in its family, not left out or as `other`.');
        $this->assertSame('1', $rows['rest.config.read']['samples']);
    }

    public function test_n_comes_from_the_filter_and_zero_measures_nothing(): void
    {
        add_filter(RequestSampler::RATE_FILTER, static fn (): int => 0);
        rest_do_request(new WP_REST_Request('GET', '/quelora/v1/health'));
        $this->assertSame([], $this->rows());

        $this->assertSame(10, RequestSampler::rate(null));
        $this->assertSame(10, RequestSampler::rate('often'));
        $this->assertSame(1000, RequestSampler::rate(5000));
        $this->assertSame(0, RequestSampler::rate(-3));
        $this->assertSame(25, RequestSampler::rate('25'));
    }

    public function test_the_sampler_draws_one_in_n(): void
    {
        $buffer = new UsageBuffer(static fn (): int => 7200);
        $draws = [];
        $sampler = new RequestSampler(
            $buffer,
            static fn (): int => 20,
            static function (int $rate) use (&$draws): bool {
                $draws[] = $rate;

                return 3 === count($draws);
            },
            static fn (): int => 0,
            static fn (): ?int => null,
            static fn (): int => 0
        );
        for ($i = 0; $i < 5; ++$i) {
            $request = new WP_REST_Request('POST', '/quelora/v1/comments/' . str_repeat('a', 24) . '/comment');
            $sampler->after($sampler->before(null, [], $request), [], $request);
        }

        $this->assertSame([20, 20, 20, 20, 20], $draws);
        $pending = $buffer->pending()[7200];
        $this->assertCount(1, $pending, 'No cron reading when the queue event is not scheduled.');
        $this->assertSame(
            ['rest.comments.write', 20, 1],
            [$pending[0]->metric, $pending[0]->events, $pending[0]->samples]
        );
    }

    public function test_calls_to_outside_services_are_counted(): void
    {
        $translator = new MeteredTranslator(new class implements TextTranslator {
            public function translate(string $text, string $target, string $key): string
            {
                return 'ok';
            }
        });
        $translator->translate('Héllo wörld', 'fr', 'key');
        $translator->translate('Hi', 'fr', 'key');
        $giphy = new MeteredRemoteHttp(
            RecordedRemoteHttp::answers(new RemoteResponse(200, '{}')),
            ExternalSpend::GIPHY
        );
        $giphy->get('https://api.giphy.example/v1/gifs/trending', [], 1.0);
        $this->assertTrue((new WordPressMail())->send('member@example.org', 'Subject', '<p>Body</p>', []));
        do_action(ExternalSpend::ACTION, 'unknown-service', 5);
        do_action(ExternalSpend::ACTION, ExternalSpend::CAPTCHA);

        $rows = $this->rows();
        $this->assertSame(['2', '13'], [$rows['spend.translation']['events'], $rows['spend.translation']['units']]);
        $this->assertSame('1', $rows['spend.giphy']['events']);
        $this->assertSame('1', $rows['spend.email']['events']);
        $this->assertSame('1', $rows['spend.captcha']['events']);
        $this->assertCount(4, $rows, 'An unknown service is ignored.');
    }

    public function test_push_batches_of_stage_9_are_counted(): void
    {
        do_action(UsageHooks::PUSH_BATCH_ACTION, ['sent' => 5, 'failed' => 2, 'removed' => 1]);
        do_action(UsageHooks::PUSH_BATCH_ACTION, ['sent' => 1, 'failed' => 0, 'removed' => 0]);
        do_action(UsageHooks::PUSH_BATCH_ACTION, 'not a batch');
        do_action(UsageHooks::PUSH_BATCH_ACTION, ['sent' => 0, 'failed' => 0]);

        $rows = $this->rows();
        $this->assertSame(['spend.push'], array_keys($rows));
        $this->assertSame('8', $rows['spend.push']['events'], 'Each sent or failed message was a request.');
    }

    public function test_no_address_or_member_reaches_the_table(): void
    {
        add_filter(RequestSampler::RATE_FILTER, static fn (): int => 1);
        $_SERVER['REMOTE_ADDR'] = '203.0.113.77';
        $user = self::factory()->user->create(['role' => 'subscriber', 'user_login' => 'usage-member-login']);
        wp_set_current_user($user);
        rest_do_request(new WP_REST_Request('GET', '/quelora/v1/profile/get'));
        rest_do_request(new WP_REST_Request('GET', '/quelora/v1/profile/' . $user . '/get'));

        $dump = (string) wp_json_encode($this->rows());
        $this->assertStringContainsString('rest.profiles.read', $dump);
        $this->assertStringNotContainsString('203.0.113.77', $dump);
        $this->assertStringNotContainsString('usage-member-login', $dump);
        $this->assertStringNotContainsString('/profile/', $dump);
    }

    public function test_the_samplers_cost_stays_within_its_budget(): void
    {
        $buffer = new UsageBuffer(static fn (): int => time());
        $request = new WP_REST_Request('GET', '/quelora/v1/posts/' . str_repeat('a', 24) . '/thread');
        $sampler = static fn (bool $drawn): RequestSampler => new RequestSampler(
            $buffer,
            static fn (): int => RequestSampler::rate(apply_filters(RequestSampler::RATE_FILTER, 10)),
            static fn (int $rate): bool => $drawn,
            static fn (): int => (int) $GLOBALS['wpdb']->num_queries,
            static fn (): ?int => 0,
            static fn (): int => memory_get_peak_usage(true)
        );
        $skipped = $sampler(false);
        $measured = $sampler(true);
        $runs = 2000;

        $started = hrtime(true);
        for ($i = 0; $i < $runs; ++$i) {
            $skipped->after($skipped->before(null, [], $request), [], $request);
        }
        $skippedUs = (hrtime(true) - $started) / 1000 / $runs;
        $started = hrtime(true);
        for ($i = 0; $i < $runs; ++$i) {
            $measured->after($measured->before(null, [], $request), [], $request);
        }
        $measuredUs = (hrtime(true) - $started) / 1000 / $runs;
        global $wpdb;
        $started = hrtime(true);
        $buffer->flush(new UsageRepository($wpdb, new TableRegistry($wpdb->prefix)));
        $flushMs = (hrtime(true) - $started) / 1000000;

        // docs/performance.md, "Usage measures": measured about 1 µs, 8 µs and 0.4 ms on a development machine. The
        // budgets leave room for slower machines; what they catch is a query or a write on the skipped path.
        $costs = sprintf(' (%.2f µs skipped, %.2f µs measured, %.3f ms write)', $skippedUs, $measuredUs, $flushMs);
        $this->assertLessThan(50, $skippedUs, 'A request that is not drawn costs microseconds' . $costs);
        $this->assertLessThan(500, $measuredUs, 'A drawn request costs well under a millisecond' . $costs);
        $this->assertLessThan(50, $flushMs, 'The write is one statement' . $costs);
    }
}
