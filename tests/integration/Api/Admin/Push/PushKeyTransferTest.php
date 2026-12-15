<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Push;

use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Push\PushSubscriptionRepository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\SystemClock;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Integrations\WebPush\P256;
use Quelora\Comments\Integrations\WebPush\PushKeyFile;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use WP_REST_Request;

/**
 * The push key file (decision D153): `POST /settings/push/export` and `/settings/push/import`, administrators only,
 * with the nonce, in local mode only. The keys are made at run time.
 */
final class PushKeyTransferTest extends AdminRoutesTestCase
{
    public function tear_down(): void
    {
        delete_option(OptionNames::PUSH);
        delete_option(OptionNames::PUSH_PRIVATE_KEY);
        update_option(OptionNames::MODE, CloudMode::LOCAL);
        parent::tear_down();
    }

    public function test_the_export_is_the_sites_key_pair_and_is_not_stored_by_any_cache(): void
    {
        $this->logIn('administrator');
        $state = $this->body($this->call('PUT', '/settings/push', ['enabled' => true]));

        $response = $this->call('POST', '/settings/push/export');

        $this->assertSame(200, $response->get_status());
        $this->assertSame('no-store, private', $response->get_headers()['Cache-Control'] ?? null);
        $file = $this->body($response);
        $this->assertSame(['format', 'version', 'publicKey', 'privateKey', 'createdAt'], array_keys($file));
        $this->assertSame(['quelora-push-keys', 1], [$file['format'], $file['version']]);
        $this->assertSame($state['publicKey'], $file['publicKey']);
        $this->assertSame($state['createdAt'], $file['createdAt']);
        $pair = Plugin::pushKeys()->signingKeys();
        $this->assertNotNull($pair);
        $this->assertSame(Base64Url::encode($pair[0]), $file['privateKey']);
        // The other answers never carry the private key.
        $this->assertStringNotContainsString(
            (string) $file['privateKey'],
            (string) wp_json_encode($this->body($this->call('GET', '/settings/push')))
        );
        $this->assertSame(404, $this->call('GET', '/settings/push/export')->get_status());
    }

    public function test_the_export_is_refused_without_keys_or_with_a_key_that_no_longer_decrypts(): void
    {
        $this->logIn('administrator');
        $none = $this->call('POST', '/settings/push/export');
        $this->call('PUT', '/settings/push', ['enabled' => true]);
        $this->breakPrivateKey();

        $unreadable = $this->call('POST', '/settings/push/export');

        $this->assertSame([409, 'no_keys'], [$none->get_status(), $this->body($none)['code']]);
        $this->assertSame([409, 'key_unreadable'], [$unreadable->get_status(), $this->body($unreadable)['code']]);
        $this->assertStringContainsString('import a key file or rotate', $this->body($unreadable)['error']);
        $this->assertArrayNotHasKey('privateKey', $this->body($unreadable));
    }

    public function test_only_administrators_with_the_nonce_reach_the_routes(): void
    {
        $file = $this->newFile();
        $this->logIn('editor');
        foreach (['/settings/push/export', '/settings/push/import'] as $path) {
            $this->assertSame(403, $this->call('POST', $path, $file)->get_status(), $path);
        }

        $this->logIn('administrator');
        foreach (['/settings/push/export', '/settings/push/import'] as $path) {
            $request = new WP_REST_Request('POST', '/quelora/v1/admin' . $path);
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($file));
            $this->assertSame(403, rest_do_request($request)->get_status(), $path);
        }
        $this->assertFalse(get_option(OptionNames::PUSH));
        $this->assertFalse(get_option(OptionNames::PUSH_PRIVATE_KEY));
    }

    public function test_in_cloud_mode_the_cloud_owns_the_keys(): void
    {
        $this->logIn('administrator');
        $this->call('PUT', '/settings/push', ['enabled' => true]);
        $before = [get_option(OptionNames::PUSH), get_option(OptionNames::PUSH_PRIVATE_KEY)];
        update_option(OptionNames::MODE, CloudMode::CLOUD);

        $export = $this->call('POST', '/settings/push/export');
        $import = $this->call('POST', '/settings/push/import', $this->newFile());

        $this->assertSame([409, 'cloud_mode'], [$export->get_status(), $this->body($export)['code']]);
        $this->assertArrayNotHasKey('privateKey', $this->body($export));
        $this->assertSame([409, 'cloud_mode'], [$import->get_status(), $this->body($import)['code']]);
        $this->assertSame($before, [get_option(OptionNames::PUSH), get_option(OptionNames::PUSH_PRIVATE_KEY)]);
    }

    public function test_importing_the_sites_own_file_changes_nothing(): void
    {
        $admin = $this->logIn('administrator');
        $this->call('PUT', '/settings/push', ['enabled' => true]);
        $file = $this->body($this->call('POST', '/settings/push/export'));
        $this->subscribe($admin);
        $before = [get_option(OptionNames::PUSH), get_option(OptionNames::PUSH_PRIVATE_KEY)];

        $answer = $this->body($this->call('POST', '/settings/push/import', $file));

        $this->assertSame(['unchanged', 0, 1], [$answer['imported'], $answer['removed'], $answer['subscriptions']]);
        $this->assertTrue($answer['enabled']);
        $this->assertSame($before, [get_option(OptionNames::PUSH), get_option(OptionNames::PUSH_PRIVATE_KEY)]);
    }

    public function test_the_import_restores_a_key_that_no_longer_decrypts_and_keeps_the_subscriptions(): void
    {
        $admin = $this->logIn('administrator');
        $this->call('PUT', '/settings/push', ['enabled' => true]);
        $file = $this->body($this->call('POST', '/settings/push/export'));
        $this->subscribe($admin);
        // The same database on a server with other salts.
        $this->breakPrivateKey();
        $this->assertTrue($this->body($this->call('GET', '/settings/push'))['keyUnreadable']);

        $answer = $this->body($this->call('POST', '/settings/push/import', $file));

        $this->assertSame(['restored', 0, 1], [$answer['imported'], $answer['removed'], $answer['subscriptions']]);
        $this->assertFalse($answer['keyUnreadable']);
        $this->assertTrue($answer['enabled']);
        $this->assertSame($file['publicKey'], $answer['publicKey']);
        $this->assertSame($file['createdAt'], $answer['createdAt']);
        $pair = Plugin::pushKeys()->signingKeys();
        $this->assertNotNull($pair);
        $this->assertSame($file['privateKey'], Base64Url::encode($pair[0]));
    }

    public function test_importing_other_keys_replaces_them_and_removes_every_subscription(): void
    {
        $admin = $this->logIn('administrator');
        $this->call('PUT', '/settings/push', ['enabled' => true]);
        $this->subscribe($admin);
        $file = $this->newFile();

        $answer = $this->body($this->call('POST', '/settings/push/import', $file));

        $this->assertSame(['replaced', 1, 0], [$answer['imported'], $answer['removed'], $answer['subscriptions']]);
        $this->assertTrue($answer['enabled']);
        $this->assertSame($file['publicKey'], $answer['publicKey']);
        $this->assertSame($file['publicKey'], Plugin::pushKeys()->publicKey());
        $this->assertSame($file['createdAt'], $answer['createdAt']);
        foreach ([OptionNames::PUSH_PRIVATE_KEY, OptionNames::PUSH] as $name) {
            $this->assertStringNotContainsString((string) $file['privateKey'], (string) get_option($name), $name);
        }
    }

    public function test_importing_while_the_key_no_longer_decrypts_works_with_other_keys_too(): void
    {
        $admin = $this->logIn('administrator');
        $this->call('PUT', '/settings/push', ['enabled' => true]);
        $this->subscribe($admin);
        $this->breakPrivateKey();
        $file = $this->newFile();

        $answer = $this->body($this->call('POST', '/settings/push/import', $file));

        $this->assertSame(['replaced', 1, 0], [$answer['imported'], $answer['removed'], $answer['subscriptions']]);
        $this->assertFalse($answer['keyUnreadable']);
    }

    public function test_a_site_without_keys_imports_them_and_keeps_push_off(): void
    {
        $this->logIn('administrator');
        $file = $this->newFile();

        $answer = $this->body($this->call('POST', '/settings/push/import', $file));

        $this->assertSame(['replaced', false, $file['publicKey']], [
            $answer['imported'],
            $answer['enabled'],
            $answer['publicKey'],
        ]);
        $on = $this->body($this->call('PUT', '/settings/push', ['enabled' => true]));
        $this->assertSame($file['publicKey'], $on['publicKey']);
    }

    public function test_a_refused_file_answers_its_reason_and_changes_nothing(): void
    {
        $admin = $this->logIn('administrator');
        $this->call('PUT', '/settings/push', ['enabled' => true]);
        $this->subscribe($admin);
        $before = [get_option(OptionNames::PUSH), get_option(OptionNames::PUSH_PRIVATE_KEY)];
        $file = $this->newFile();
        $other = $this->newFile();

        $cases = [
            'invalid_format' => ['format' => 'other'] + $file,
            'unsupported_version' => ['version' => 2] + $file,
            'invalid_encoding' => ['privateKey' => $file['privateKey'] . '='] + $file,
            'invalid_private_key' => ['privateKey' => Base64Url::encode(str_repeat("\x00", 32))] + $file,
            'invalid_public_key' => ['publicKey' => Base64Url::encode(str_repeat("\x04", 64))] + $file,
            'key_mismatch' => ['publicKey' => $other['publicKey']] + $file,
        ];
        foreach ($cases as $code => $body) {
            $response = $this->call('POST', '/settings/push/import', $body);
            $this->assertSame([400, $code], [$response->get_status(), $this->body($response)['code']], $code);
            $this->assertStringNotContainsString(
                (string) $file['privateKey'],
                (string) wp_json_encode($this->body($response))
            );
        }
        $this->assertSame(400, $this->call('POST', '/settings/push/import')->get_status());
        $this->assertSame($before, [get_option(OptionNames::PUSH), get_option(OptionNames::PUSH_PRIVATE_KEY)]);
        $this->assertSame(1, $this->body($this->call('GET', '/settings/push'))['subscriptions']);
    }

    /**
     * A key file of a new pair, as an export answers it.
     *
     * @return array<string, mixed>
     */
    private function newFile(): array
    {
        [$private, $public] = P256::generate();

        return PushKeyFile::contents($private, $public, 1_700_000_000);
    }

    /**
     * Makes the stored private key unreadable, as a change of the WordPress salts does: a well-formed cipher that the
     * key in force does not open.
     */
    private function breakPrivateKey(): void
    {
        $cipher = bin2hex(random_bytes(16)) . ':' . bin2hex(random_bytes(48));
        update_option(OptionNames::PUSH_PRIVATE_KEY, $cipher, false);
    }

    /**
     * Gives the WordPress user a profile and one subscribed browser.
     */
    private function subscribe(int $userId): void
    {
        global $wpdb;
        $tables = new TableRegistry($wpdb->prefix);
        $clock = new SystemClock();
        $now = SqlDateTime::fromMilliseconds($clock->milliseconds());
        $profileId = substr(hash('sha256', 'push-transfer-' . $userId), 0, 24);
        (new ProfileRepository($wpdb, $tables, $clock))->insert(new ProfileRecord(
            $profileId,
            hash('sha256', (string) $userId),
            'admin' . $userId,
            $now,
            $now,
            $now,
            $now,
            $now,
            wpUserId: $userId
        ));
        [, $public] = P256::generate();
        (new PushSubscriptionRepository($wpdb, $tables, $clock, ObjectIdGenerator::fromSystem()))->save(
            $profileId,
            'sub-' . $userId,
            'https://push.example.com/' . $userId,
            Base64Url::encode($public),
            Base64Url::encode(random_bytes(16)),
            'web'
        );
    }
}
