<?php

/**
 * Prepares the end-to-end site, run by the suite's global setup with `wp eval-file` (tests/e2e/lib/site.mjs).
 *
 * Argument: a run id for the post title. Prints, as JSON, the post the scenario runs on, the users (two subscribers
 * for the scenario, administrators and an editor for the admin app) and their password, made for this run (printed
 * rather than passed in, so it never shows in a command line).
 *
 * The site counts as set up (no setup wizard first). The users are created once and reused (their password is reset
 * on every run); every run gets a new post, so each scenario starts from an empty thread. The `quelora-e2e-many`
 * category gets, once, more posts than one listing page may show anchors for (tests/e2e/listing.spec.mjs). No
 * `declare(strict_types=1)`: `wp eval-file` evaluates the file's code.
 *
 * @package Quelora\Comments
 */

defined('ABSPATH') || exit;

/** @var list<string> $args Positional arguments of `wp eval-file`. */
$quelora_e2e_run = $args[0];
$quelora_e2e_password = wp_generate_password(24, false);

update_option('quelora_e2e', '1');
// Where the must-use plugin reads the recorded answers: next to this file, wherever the plugin is installed.
update_option('quelora_e2e_fixtures', dirname(__DIR__, 2) . '/fixtures/');
update_option('show_avatars', '0');
// A run starts from the plugin's default settings and post defaults, with no recorded outbound calls or e-mails: a
// run cut short (a reboot, a killed process) never reaches the restore of the specs that turn services on, and its
// CAPTCHA or moderation would then refuse every comment of the next run, or its content moderation without a prompt
// would block every save of the post dialog.
delete_option('quelora_settings');
delete_option('quelora_post_config');
delete_option('quelora_e2e_outbound');
delete_option('quelora_e2e_mails');
// As if an administrator had pressed "Check availability" and Quelora Cloud takes new sites (decision D165): the Cloud
// tab reads the kept answer and never asks on its own, so the specs of the connection and the move meet the cloud
// they expect. admin-cloud.spec.mjs forgets it to test the button.
set_transient(
    'quelora_comments_cloud_availability',
    ['available' => true, 'signUpUrl' => null, 'checkedAt' => time(), 'failed' => false],
    DAY_IN_SECONDS
);
// A run cut short in cloud mode (cloud-mode.spec.mjs) would leave every page pointing the widget at the mock cloud.
foreach (
    [
        'quelora_e2e_cloud',
        'quelora_comments_mode',
        'quelora_dashboard_api_url',
        'quelora_api_url',
        'quelora_sso_secret_key',
        'quelora_comments_cloud_key',
        'quelora_comments_cloud_status',
    ] as $quelora_e2e_option
) {
    delete_option($quelora_e2e_option);
}
// The suite runs on a site that is set up: a new site waits for the setup wizard (SetupState), which would open in
// place of every admin screen. admin-setup.spec.mjs marks the site as new for its own tests.
delete_option('quelora_comments_setup_pending');

$quelora_e2e_mu_dir = WPMU_PLUGIN_DIR;
if (!is_dir($quelora_e2e_mu_dir)) {
    wp_mkdir_p($quelora_e2e_mu_dir);
}
copy(__DIR__ . '/mu-plugin.php', $quelora_e2e_mu_dir . '/quelora-e2e.php');

$quelora_e2e_users = [];
$quelora_e2e_people = [
    'a' => ['Ada', 'subscriber'],
    'b' => ['Bruno', 'subscriber'],
    // The admin app: an administrator, and an editor, who moderates comments without managing options.
    'admin' => ['Alma', 'administrator'],
    'moderator' => ['Mateo', 'editor'],
    // Administrators whose language and color scheme a test changes (admin.spec.mjs, admin-rtl-dark.spec.mjs), so
    // the tests that run at the same time keep the administrator above in English with the default scheme.
    'admin-prefs' => ['Iris', 'administrator'],
    'admin-rtl' => ['Rafael', 'administrator'],
];
foreach ($quelora_e2e_people as $quelora_e2e_key => [$quelora_e2e_first, $quelora_e2e_role]) {
    $quelora_e2e_login = 'quelora-e2e-' . $quelora_e2e_key;
    $quelora_e2e_user = get_user_by('login', $quelora_e2e_login);
    $quelora_e2e_id = $quelora_e2e_user instanceof WP_User
        ? $quelora_e2e_user->ID
        : wp_insert_user([
            'user_login' => $quelora_e2e_login,
            'user_email' => $quelora_e2e_login . '@example.test',
            'user_pass' => $quelora_e2e_password,
            'first_name' => $quelora_e2e_first,
            'last_name' => 'Tester',
            'role' => $quelora_e2e_role,
        ]);
    if (is_wp_error($quelora_e2e_id)) {
        WP_CLI::error($quelora_e2e_id->get_error_message());
    }
    wp_set_password($quelora_e2e_password, (int) $quelora_e2e_id);
    // A run cut short (a reboot, a killed suite) can leave the language a right-to-left test set; start in English.
    delete_user_meta((int) $quelora_e2e_id, 'locale');
    $quelora_e2e_users[$quelora_e2e_key] = ['login' => $quelora_e2e_login, 'id' => (int) $quelora_e2e_id];
}

// The widget language of the users' profiles, as a new profile gets it (decision D74): profiles made before that
// decision started in Spanish, the schema's first default, and the widget then switched language on every page.
// A site with older test users thus ran A and B in Spanish and a new site in English; every run now starts alike.
global $wpdb;
$quelora_e2e_language = \Quelora\Comments\Domain\Profiles\InterfaceLanguage::forLocale(get_locale());
foreach ($quelora_e2e_users as $quelora_e2e_user_row) {
    $wpdb->update(
        $wpdb->prefix . 'quelora_profiles',
        ['settings_interface_defaultLanguage' => $quelora_e2e_language],
        ['wp_user_id' => $quelora_e2e_user_row['id']]
    );
}

// A listing longer than the 40 anchors one page may hold; its archive shows 50 posts per page (mu-plugin.php).
$quelora_e2e_many = get_category_by_slug('quelora-e2e-many');
$quelora_e2e_many_id = $quelora_e2e_many instanceof WP_Term
    ? $quelora_e2e_many->term_id
    : wp_insert_term('Quelora end-to-end listing', 'category', ['slug' => 'quelora-e2e-many']);
if (is_wp_error($quelora_e2e_many_id)) {
    WP_CLI::error($quelora_e2e_many_id->get_error_message());
}
$quelora_e2e_many_id = (int) (is_array($quelora_e2e_many_id) ? $quelora_e2e_many_id['term_id'] : $quelora_e2e_many_id);
$quelora_e2e_listed = (int) (new WP_Query([
    'cat' => $quelora_e2e_many_id,
    'post_status' => 'publish',
    'fields' => 'ids',
    'posts_per_page' => -1,
]))->found_posts;
for ($quelora_e2e_i = $quelora_e2e_listed; $quelora_e2e_i < 45; $quelora_e2e_i++) {
    wp_insert_post([
        'post_title' => 'Quelora end-to-end listing ' . ($quelora_e2e_i + 1),
        'post_content' => '<!-- wp:paragraph -->' . "\n<p>A listed post.</p>\n" . '<!-- /wp:paragraph -->',
        'post_status' => 'publish',
        'comment_status' => 'open',
        'post_author' => 1,
        'post_category' => [$quelora_e2e_many_id],
        'post_date' => gmdate('Y-m-d H:i:s', strtotime('2026-01-01 00:00:00') + $quelora_e2e_i * 60),
    ]);
}

$quelora_e2e_post = wp_insert_post([
    'post_title' => 'Quelora end-to-end ' . $quelora_e2e_run,
    'post_content' => "<!-- wp:paragraph -->\n<p>A post for the end-to-end scenario.</p>\n<!-- /wp:paragraph -->",
    'post_status' => 'publish',
    'comment_status' => 'open',
    'post_author' => 1,
], true);
if (is_wp_error($quelora_e2e_post)) {
    WP_CLI::error($quelora_e2e_post->get_error_message());
}

WP_CLI::line((string) wp_json_encode([
    'wordpress' => get_bloginfo('version'),
    'post' => ['id' => $quelora_e2e_post, 'url' => get_permalink($quelora_e2e_post)],
    'users' => $quelora_e2e_users,
    'password' => $quelora_e2e_password,
]));
