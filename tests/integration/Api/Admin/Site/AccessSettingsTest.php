<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Site;

use Quelora\Comments\Infrastructure\Http\ClientIp;
use Quelora\Comments\Infrastructure\Http\RateLimit\ApcuCounters;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadLimiter;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;

/**
 * Settings → Access protection (task 6.9, decision D140): `GET /settings/access`, the read limits and the block list
 * routes; administrators only; the option is autoloaded and the public block list service sees the changes.
 */
final class AccessSettingsTest extends AdminRoutesTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        delete_option(OptionNames::ACCESS);
        // The address the public API sees for the administrator (restored with the hooks after the test).
        add_filter(ClientIp::FILTER, static fn (): string => '198.51.100.10');
    }

    public function tear_down(): void
    {
        delete_option(OptionNames::ACCESS);
        parent::tear_down();
    }

    public function test_the_state_with_the_defaults(): void
    {
        $this->logIn('administrator');

        $this->assertSame([
            'success' => true,
            'readLimits' => ['perMinute' => 300, 'perHour' => 6000],
            'defaults' => ['perMinute' => 300, 'perHour' => 6000],
            'blockList' => [],
            'counting' => ApcuCounters::available() ? ReadLimiter::MODE_APCU : ReadLimiter::MODE_DATABASE,
            'yourAddress' => '198.51.100.10',
        ], $this->body($this->call('GET', '/settings/access')));
    }

    public function test_the_read_limits_are_validated_and_stored(): void
    {
        $this->logIn('administrator');

        $saved = $this->call('PUT', '/settings/access/read-limits', ['perMinute' => 120, 'perHour' => 0]);

        $this->assertSame(['perMinute' => 120, 'perHour' => 0], $this->body($saved)['readLimits']);
        foreach (
            [
                ['perMinute' => 5, 'perHour' => 100],
                ['perMinute' => '120', 'perHour' => 100],
                ['perMinute' => 120],
                ['perMinute' => -1, 'perHour' => 100],
                ['perMinute' => 120, 'perHour' => 2000000],
            ] as $body
        ) {
            $refused = $this->call('PUT', '/settings/access/read-limits', $body);
            $this->assertSame([400, 'invalid_value'], [
                $refused->get_status(),
                $this->body($refused)['code'] ?? null,
            ], (string) wp_json_encode($body));
        }
        $this->assertSame(
            ['perMinute' => 120, 'perHour' => 0],
            $this->body($this->call('GET', '/settings/access'))['readLimits']
        );
        $autoload = $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare(
            "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = %s",
            OptionNames::ACCESS
        ));
        $this->assertContains($autoload, ['yes', 'on', 'auto-on'], 'Every public request reads it.');
    }

    public function test_entries_are_added_and_removed(): void
    {
        $this->logIn('administrator');

        $added = $this->body($this->call('POST', '/settings/access/block-list', [
            'value' => '203.0.113.77/24',
            'note' => '<b>Scraper</b>',
        ]));
        $this->call('POST', '/settings/access/block-list', ['value' => '2001:DB8::/32']);

        $this->assertSame('203.0.113.0/24', $added['entry']['value']);
        $this->assertSame('Scraper', $added['entry']['note']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $added['entry']['addedAt']);
        $list = $this->body($this->call('GET', '/settings/access'))['blockList'];
        $this->assertSame(['203.0.113.0/24', '2001:db8::/32'], array_column($list, 'value'));
        $this->assertTrue(Plugin::blockList(new WordPressOptionStore())->blocks('203.0.113.200'));

        $removed = $this->call('DELETE', '/settings/access/block-list', null, ['value' => '203.0.113.0/24']);
        $again = $this->call('DELETE', '/settings/access/block-list', null, ['value' => '203.0.113.0/24']);

        $this->assertSame(['2001:db8::/32'], array_column($this->body($removed)['blockList'], 'value'));
        $this->assertSame([404, 'not_found'], [$again->get_status(), $this->body($again)['code']]);
        $this->assertFalse(Plugin::blockList(new WordPressOptionStore())->blocks('203.0.113.200'));
    }

    public function test_refused_entries_answer_their_reason(): void
    {
        $this->logIn('administrator');
        $this->call('POST', '/settings/access/block-list', ['value' => '203.0.113.7']);

        $cases = [
            ['invalid_address', ['value' => 'example.com']],
            ['invalid_address', ['value' => '10.0.0.0/4']],
            ['invalid_address', ['note' => 'no value']],
            ['duplicate', ['value' => '203.0.113.7/32']],
        ];
        foreach ($cases as [$code, $body]) {
            $response = $this->call('POST', '/settings/access/block-list', $body);
            $label = (string) wp_json_encode($body);
            $this->assertSame([400, $code], [$response->get_status(), $this->body($response)['code']], $label);
            $this->assertNotSame('', $this->body($response)['error']);
        }
    }

    public function test_only_administrators_see_or_change_it(): void
    {
        $this->logIn('editor');

        $this->assertSame(403, $this->call('GET', '/settings/access')->get_status());
        $this->assertSame(
            403,
            $this->call('POST', '/settings/access/block-list', ['value' => '203.0.113.7'])->get_status()
        );
        $this->assertSame(
            403,
            $this->call('PUT', '/settings/access/read-limits', ['perMinute' => 0, 'perHour' => 0])->get_status()
        );
        $this->assertFalse(get_option(OptionNames::ACCESS));
    }
}
