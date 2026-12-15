<?php

/**
 * Connects the end-to-end site to the mock cloud and back (tests/e2e/cloud-mode.spec.mjs), run with `wp eval-file`
 * after the `quelora_e2e_cloud` option turned the mock on (mu-plugin.php). No `declare(strict_types=1)`:
 * `wp eval-file` evaluates the file's code.
 *
 * Arguments:
 * - `connect <admin login>`: the Cloud tab's acceptance of Quelora Cloud's terms (`POST /cloud/terms`, decision D149)
 *   and Connect (`POST /cloud/connect`) as that administrator, with a version 2 connection string of the mock cloud
 *   for the site's `cid`; prints the answer's `cloudSettings`.
 * - `terms <accept|forget> <admin login>`: accepts Quelora Cloud's terms as that administrator, or forgets every
 *   acceptance (the tests of the Cloud tab's checkbox start without one); prints whether the acceptance is current.
 * - `disconnect <admin login>`: back to local mode, without the migration state and its export (stage 5.7) or the
 *   mock cloud's uploads and exports, then Disconnect (`DELETE /cloud/connect`), and the acceptance of the cloud's
 *   terms forgotten.
 * - `mode <cloud|local>`: the bare switch of stage 5.3 (`CloudModeSwitch`), without the move of stage 5.7, for the
 *   tests that only need the site in cloud mode; prints the mode.
 * - `synced <user id>`: prints the user's cloud profile sync state.
 * - `sync-status <admin login>`: prints the cloud sync status of the Cloud tab (`GET /cloud/status` `sync`).
 * - `connection-string`: prints a version 2 connection string of the mock cloud for the site's `cid`, which the
 *   Cloud tab's test pastes (tests/e2e/admin-cloud.spec.mjs); the mock's key is synthetic.
 * - `cloud-package <in> <out>`: writes the package Quelora Cloud would export for the site from the plugin's own
 *   export `<in>` (same files, the manifest's direction, generator and time the cloud's, with data the plugin
 *   leaves behind), for the way back through the import (paths relative to the plugin's folder).
 * - `cloud-export <file>`: makes the package `<file>` the one the mock cloud's exports serve (decision D158), so the
 *   way back brings it from the cloud (path relative to the plugin's folder); prints its SHA-256.
 *
 * @package Quelora\Comments
 */

use Quelora\Comments\Cloud\Export\Manifest;
use Quelora\Comments\Cloud\Legal\CloudLegal;
use Quelora\Comments\Cloud\Sync\CloudProfileSync;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;

defined('ABSPATH') || exit;

/** @var list<string> $args Positional arguments of `wp eval-file`. */
$quelora_e2e_action = $args[0] ?? '';

/**
 * Sends an admin API request as the administrator, with the REST nonce, and returns the answer's body.
 *
 * @param array<string, mixed>|null $body
 * @return array<string, mixed>
 */
$quelora_e2e_admin = static function (string $login, string $method, string $path, ?array $body = null): array {
    $user = get_user_by('login', $login);
    if (!$user instanceof WP_User) {
        WP_CLI::error('No user ' . $login);
    }
    wp_set_current_user($user->ID);
    $request = new WP_REST_Request($method, '/quelora/v1/admin' . $path);
    $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
    if (null !== $body) {
        $request->set_header('Content-Type', 'application/json');
        $request->set_body((string) wp_json_encode($body));
    }
    $response = rest_do_request($request);
    $data = $response->get_data();
    if ($response->get_status() >= 300 || !is_array($data)) {
        WP_CLI::error($method . ' ' . $path . ': ' . $response->get_status() . ' ' . wp_json_encode($data));
    }

    return $data;
};

/**
 * Accepts Quelora Cloud's terms as the administrator, as the Cloud tab's checkbox does.
 */
$quelora_e2e_accept = static function (string $login) use ($quelora_e2e_admin): array {
    return $quelora_e2e_admin($login, 'POST', '/cloud/terms', [
        'termsVersion' => CloudLegal::TERMS_VERSION,
        'privacyVersion' => CloudLegal::PRIVACY_VERSION,
    ]);
};

if ('connect' === $quelora_e2e_action) {
    $quelora_e2e_accept($args[1] ?? '');
    $quelora_e2e_answer = $quelora_e2e_admin($args[1] ?? '', 'POST', '/cloud/connect', [
        'connectionString' => MockCloud::v2String(MockCloud::KEY_SECRET, (string) get_option('quelora_client_id')),
    ]);
    WP_CLI::line((string) wp_json_encode($quelora_e2e_answer['cloudSettings'] ?? null));
} elseif ('disconnect' === $quelora_e2e_action) {
    update_option('quelora_comments_mode', 'local');
    delete_option('quelora_comments_cloud_migration');
    // The package's files, if an export is left (404 when there is none).
    $quelora_e2e_user = get_user_by('login', $args[1] ?? '');
    wp_set_current_user($quelora_e2e_user instanceof WP_User ? $quelora_e2e_user->ID : 0);
    $quelora_e2e_cancel = new WP_REST_Request('DELETE', '/quelora/v1/admin/cloud/export');
    $quelora_e2e_cancel->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
    rest_do_request($quelora_e2e_cancel);
    $quelora_e2e_admin($args[1] ?? '', 'DELETE', '/cloud/connect');
    // The site as it was: no acceptance of the cloud's terms either (decision D149).
    delete_option('quelora_comments_cloud_terms');
    // The mock cloud's uploads and exports (mu-plugin.php).
    delete_option('quelora_e2e_cloud_migration');
    WP_CLI::line('disconnected');
} elseif ('mode' === $quelora_e2e_action) {
    $quelora_e2e_options = new WordPressOptionStore();
    $quelora_e2e_switch = Plugin::cloudServices(
        $quelora_e2e_options,
        new SecretCipher(new WordPressKeySource()),
        new ClientId($quelora_e2e_options)
    )->modeSwitch();
    if ('cloud' === ($args[1] ?? '')) {
        $quelora_e2e_switch->toCloud();
    } else {
        $quelora_e2e_switch->toLocal();
    }
    WP_CLI::line('Mode: ' . (string) get_option('quelora_comments_mode'));
} elseif ('terms' === $quelora_e2e_action) {
    if ('accept' === ($args[1] ?? '')) {
        $quelora_e2e_accept($args[2] ?? '');
    } else {
        delete_option('quelora_comments_cloud_terms');
    }
    WP_CLI::line((string) wp_json_encode(
        $quelora_e2e_admin($args[2] ?? '', 'GET', '/cloud/status')['terms']['current'] ?? null
    ));
} elseif ('synced' === $quelora_e2e_action) {
    WP_CLI::line((string) wp_json_encode(CloudProfileSync::state((int) ($args[1] ?? 0))));
} elseif ('sync-status' === $quelora_e2e_action) {
    WP_CLI::line((string) wp_json_encode($quelora_e2e_admin($args[1] ?? '', 'GET', '/cloud/status')['sync'] ?? null));
} elseif ('connection-string' === $quelora_e2e_action) {
    WP_CLI::line(MockCloud::v2String(MockCloud::KEY_SECRET, (string) get_option('quelora_client_id')));
} elseif ('cloud-package' === $quelora_e2e_action) {
    $quelora_e2e_in = new ZipArchive();
    $quelora_e2e_out = new ZipArchive();
    if (
        true !== $quelora_e2e_in->open((string) ($args[1] ?? ''))
        || true !== $quelora_e2e_out->open((string) ($args[2] ?? ''), ZipArchive::CREATE | ZipArchive::OVERWRITE)
    ) {
        WP_CLI::error('cloud-package <in> <out>');
    }
    for ($quelora_e2e_index = 0; $quelora_e2e_index < $quelora_e2e_in->numFiles; $quelora_e2e_index++) {
        $quelora_e2e_name = (string) $quelora_e2e_in->getNameIndex($quelora_e2e_index);
        $quelora_e2e_content = (string) $quelora_e2e_in->getFromIndex($quelora_e2e_index);
        if ('manifest.json' === $quelora_e2e_name) {
            $quelora_e2e_manifest = (array) json_decode($quelora_e2e_content, true);
            $quelora_e2e_manifest['direction'] = 'cloud-to-self-hosted';
            $quelora_e2e_manifest['generator'] = ['name' => 'quelora-cloud', 'version' => 'e2e'];
            // Made after the switch, as the cloud's export would be: the way back then needs no acknowledgement.
            $quelora_e2e_manifest['created_at'] = Manifest::time((int) floor(microtime(true) * 1000));
            $quelora_e2e_manifest['excluded'] = ['pushsubscriptions' => 2, 'fields' => ['profiles.passkeys']];
            $quelora_e2e_manifest['warnings'] = ['Synthetic warning of the end-to-end package.'];
            $quelora_e2e_content = (string) wp_json_encode($quelora_e2e_manifest);
        }
        $quelora_e2e_out->addFromString($quelora_e2e_name, $quelora_e2e_content);
        $quelora_e2e_out->setCompressionName($quelora_e2e_name, ZipArchive::CM_DEFLATE);
    }
    $quelora_e2e_in->close();
    $quelora_e2e_out->close();
    WP_CLI::line('written');
} elseif ('cloud-export' === $quelora_e2e_action) {
    $quelora_e2e_bytes = (string) file_get_contents((string) ($args[1] ?? ''));
    if ('' === $quelora_e2e_bytes) {
        WP_CLI::error('cloud-export <file>');
    }
    $quelora_e2e_state = get_option('quelora_e2e_cloud_migration');
    $quelora_e2e_state = is_array($quelora_e2e_state) ? $quelora_e2e_state : [];
    $quelora_e2e_state['package'] = base64_encode($quelora_e2e_bytes);
    $quelora_e2e_state['exportPolls'] = 0;
    update_option('quelora_e2e_cloud_migration', $quelora_e2e_state, false);
    WP_CLI::line(hash('sha256', $quelora_e2e_bytes));
} else {
    WP_CLI::error(
        'connect, disconnect, mode, terms, synced, sync-status, connection-string, cloud-package or cloud-export'
    );
}
