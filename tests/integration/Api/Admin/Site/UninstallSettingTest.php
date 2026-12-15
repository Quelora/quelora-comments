<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Site;

use Quelora\Comments\Infrastructure\Database\Uninstaller;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;

/**
 * `GET` and `PUT /settings/uninstall` (task 6.6, decision D132): the Settings tab's "Delete all data on uninstall",
 * the opt-in uninstall.php reads; administrators only.
 */
final class UninstallSettingTest extends AdminRoutesTestCase
{
    public function tear_down(): void
    {
        delete_option(OptionNames::DELETE_DATA_ON_UNINSTALL);
        parent::tear_down();
    }

    public function test_the_switch_writes_the_option_uninstall_reads(): void
    {
        delete_option(OptionNames::DELETE_DATA_ON_UNINSTALL);
        $this->logIn('administrator');

        $before = $this->call('GET', '/settings/uninstall');
        $on = $this->call('PUT', '/settings/uninstall', ['deleteDataOnUninstall' => true]);
        $stored = get_option(OptionNames::DELETE_DATA_ON_UNINSTALL);
        $optedIn = Uninstaller::optedInBy($stored);
        $off = $this->call('PUT', '/settings/uninstall', ['deleteDataOnUninstall' => false]);

        $this->assertSame(['success' => true, 'deleteDataOnUninstall' => false], $this->body($before));
        $this->assertSame(['success' => true, 'deleteDataOnUninstall' => true], $this->body($on));
        $this->assertSame(['1', true], [$stored, $optedIn]);
        $this->assertSame(['success' => true, 'deleteDataOnUninstall' => false], $this->body($off));
        $this->assertSame('0', get_option(OptionNames::DELETE_DATA_ON_UNINSTALL));
        $this->assertFalse(Uninstaller::optedInBy(get_option(OptionNames::DELETE_DATA_ON_UNINSTALL)));
        $autoload = $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare(
            "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = %s",
            OptionNames::DELETE_DATA_ON_UNINSTALL
        ));
        $this->assertContains($autoload, ['no', 'off'], 'Read only by uninstall.php.');
    }

    public function test_only_a_boolean_is_accepted(): void
    {
        $this->logIn('administrator');

        foreach (['1', 1, 'yes', null] as $value) {
            $response = $this->call('PUT', '/settings/uninstall', ['deleteDataOnUninstall' => $value]);
            $this->assertSame(400, $response->get_status(), (string) wp_json_encode($value));
            $this->assertSame('invalid_value', $this->body($response)['code']);
        }
        $this->assertFalse(get_option(OptionNames::DELETE_DATA_ON_UNINSTALL));
    }

    public function test_only_administrators_see_or_change_it(): void
    {
        $this->logIn('editor');

        $this->assertSame(403, $this->call('GET', '/settings/uninstall')->get_status());
        $this->assertSame(
            403,
            $this->call('PUT', '/settings/uninstall', ['deleteDataOnUninstall' => true])->get_status()
        );
        $this->assertFalse(get_option(OptionNames::DELETE_DATA_ON_UNINSTALL));
    }
}
