<?php

/**
 * Plugin Name: Quelora Comments end-to-end site
 * Description: Copied into the site's mu-plugins folder by the end-to-end suite (tests/e2e/site/setup.php).
 *
 * The suite allows no request to a host other than the site's own. WordPress core loads its emoji images from
 * s.w.org; that is not the plugin's doing, so it is turned off here rather than allowed in the suite. Avatars
 * (Gravatar) are turned off through the "Show Avatars" option, which the plugin follows.
 *
 * The archive of the `quelora-e2e-many` category lists 50 posts per page, so the suite can check that a listing page
 * prints no more anchors than one stats request accepts (tests/e2e/listing.spec.mjs).
 *
 * A post opened with `quelora-e2e-classic` in its address gets the classic editor, so the suite can check the meta
 * box (tests/e2e/admin-editor.spec.mjs) without installing the Classic Editor plugin.
 *
 * Every outside service the plugin can call is answered here, never reached: the suite has no keys and must not use
 * the network. The answers are the recorded ones of the PHPUnit suites (tests/fixtures/), picked by the request:
 *
 * - Perspective scores a text holding `e2e-toxic` as toxic, any other text as polite.
 * - The language model is asked through WordPress's AI Client, on a WordPress that has it (7.0 or later): its
 *   provider is the one that lives in the PHPUnit suites (tests/integration/Integrations/AiClient/FakeAiProvider.php),
 *   set up in every request, which rejects a text holding `e2e-insult` and approves the rest. On an older WordPress
 *   nothing can answer and the AI moderation lets every text pass.
 * - Turnstile's `siteverify` answers as Cloudflare documents for its test secret keys: `1x…AA` accepts any token,
 *   `2x…AA` refuses it, `3x…AA` reports a spent token; any other secret is refused as invalid. The recorded answers
 *   name the synthetic host `example.test`, which the `quelora_comments_captcha_hostnames` filter accepts here.
 * - Google Translate's `translate` answers the text it was sent as `[<target>] <text>`, so a test knows which language
 *   was asked for (tests/e2e/gamification-translations.spec.mjs).
 * - Every other request to a service the plugin knows fails as a transport error.
 *
 * Each answered request is listed in the `quelora_e2e_outbound` option (the service and the text or token it carried;
 * no key), and every e-mail is caught before it is sent and kept in `quelora_e2e_mails` (`pre_wp_mail`), with whether
 * the job queue sent it, so the scenario reads both through WP-CLI (tests/e2e/scenario.spec.mjs).
 *
 * With the `quelora_e2e_cloud` option set as well, the PHPUnit suites' mock cloud (tests/unit/Doubles/MockCloud.php,
 * serving the site's own `cid`) answers the Quelora Cloud dashboard API in each request, so the site connects and
 * switches to cloud mode without a network (tests/e2e/cloud-mode.spec.mjs). Its public API is the browser's, which the
 * spec answers itself. `quelora_e2e_cloud_suspended` (`1`) suspends the mock's tenant, and `quelora_e2e_cloud_plan`
 * (JSON) adds the plan's `modules` and `limits` to its integration config (tests/e2e/cloud-suspended.spec.mjs);
 * `quelora_e2e_cloud_read_only` (`1`) makes the mock's tenant read-only (tests/e2e/cloud-read-only.spec.mjs). The
 * mock's migration routes (uploads and exports, decision D158) keep their state in `quelora_e2e_cloud_migration`.
 *
 * Quelora Cloud's availability switch (decision D165, `https://comments.quelora.org/cloud.json`) answers open, or
 * closed while `quelora_e2e_cloud_closed` is `1` (tests/e2e/admin-cloud.spec.mjs), and never reaches the network. The
 * plugin reads it only when an administrator asks; the site's setup keeps an open answer (tests/e2e/site/setup.php).
 *
 * Inert unless the `quelora_e2e` option is set: the PHPUnit suites run in the same environment, with their own
 * tables, and must not see it.
 *
 * @package Quelora\Comments
 */

declare(strict_types=1);

if ('1' !== get_option('quelora_e2e')) {
    return;
}

// The recorded captcha answers name the synthetic host `example.test` (finding S-18).
add_filter(
    'quelora_comments_captcha_hostnames',
    /**
     * @param list<string> $hosts
     * @return list<string>
     */
    static fn (array $hosts): array => [...$hosts, 'example.test']
);

remove_action('wp_head', 'print_emoji_detection_script', 7);
remove_action('admin_print_scripts', 'print_emoji_detection_script');
add_filter('emoji_svg_url', '__return_false');

// Performance measurement (tests/perf/web-vitals.spec.mjs). A request with the `quelora_e2e_off` cookie runs without
// the plugin, as if it were deactivated, so one page is measured with and without it and the site's settings stay
// as they are. A request with the `quelora_e2e_queries` cookie gets, after its HTML, a comment with the number of
// database queries it made since the must-use plugins loaded and how many of them used the plugin's own tables.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only switch of the test site's measurement.
if (isset($_COOKIE['quelora_e2e_off'])) {
    add_filter(
        'option_active_plugins',
        /**
         * @param mixed $plugins
         * @return mixed
         */
        static fn ($plugins) => is_array($plugins)
            ? array_values(array_filter(
                $plugins,
                static fn ($plugin): bool => 'quelora-comments.php' !== basename((string) $plugin)
            ))
            : $plugins
    );
}
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only switch of the test site's measurement.
if (isset($_COOKIE['quelora_e2e_queries'])) {
    // The value `list` adds each query, shortened, after the counts.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
    $quelora_e2e_list = 'list' === $_COOKIE['quelora_e2e_queries'];
    $quelora_e2e_queries = ['total' => 0, 'plugin' => 0, 'list' => []];
    add_filter('query', static function (string $query) use (&$quelora_e2e_queries, $quelora_e2e_list): string {
        ++$quelora_e2e_queries['total'];
        if (str_contains($query, $GLOBALS['wpdb']->prefix . 'quelora_')) {
            ++$quelora_e2e_queries['plugin'];
        }
        if ($quelora_e2e_list) {
            $quelora_e2e_queries['list'][] = substr((string) preg_replace('/\s+/', ' ', $query), 0, 160);
        }

        return $query;
    });
    add_action('shutdown', static function () use (&$quelora_e2e_queries): void {
        if (!wp_doing_ajax() && !wp_is_json_request() && !defined('REST_REQUEST')) {
            echo '<!-- quelora-e2e-queries total=' . (int) $quelora_e2e_queries['total']
                . ' plugin=' . (int) $quelora_e2e_queries['plugin'] . ' -->';
            foreach ($quelora_e2e_queries['list'] as $quelora_e2e_query) {
                echo "\n<!-- " . esc_html(str_replace('--', '- -', $quelora_e2e_query)) . ' -->';
            }
        }
    }, 0);
}

// Site language (tests/e2e/widget-rtl.spec.mjs). A request with the `quelora_e2e_locale` cookie runs as if the site's
// language were that locale, so one browser context sees the site in Hebrew while the others keep it in English.
// WordPress refuses to set a site language whose files are not installed, and the suite does not download them; the
// text direction, which those files would give, is set here for the right-to-left languages.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
$quelora_e2e_locale = isset($_COOKIE['quelora_e2e_locale']) ? (string) $_COOKIE['quelora_e2e_locale'] : '';
if (1 === preg_match('/^[a-z]{2,3}(_[A-Z]{2})?$/', $quelora_e2e_locale)) {
    add_filter('locale', static fn (): string => $quelora_e2e_locale);
    if (in_array(substr($quelora_e2e_locale, 0, 2), ['ar', 'he', 'fa', 'ur'], true)) {
        add_filter(
            'gettext_with_context',
            static fn (string $translation, string $text, string $context): string =>
                'text direction' === $context && 'ltr' === $text ? 'rtl' : $translation,
            10,
            3
        );
    }
}

// A smaller host (tests/e2e/admin-gamification-packs.spec.mjs). With the `quelora_e2e_upload_limit` option set (bytes),
// the site behaves as a host whose upload limit is that size: WordPress reports it as the largest upload, and a
// request whose body is larger is refused with 413 before WordPress reads it, as the web server would.
$quelora_e2e_upload_limit = (int) get_option('quelora_e2e_upload_limit', 0);
if ($quelora_e2e_upload_limit > 0) {
    add_filter('upload_size_limit', static fn (int $size): int => min($size, $quelora_e2e_upload_limit));
    if (absint(wp_unslash($_SERVER['CONTENT_LENGTH'] ?? '0')) > $quelora_e2e_upload_limit) {
        status_header(413);
        exit;
    }
}

add_action('pre_get_posts', static function (WP_Query $query): void {
    if ($query->is_main_query() && 'quelora-e2e-many' === $query->get('category_name')) {
        $query->set('posts_per_page', 50);
    }
});

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only switch of the test site's editor.
$quelora_e2e_classic = isset($_GET['quelora-e2e-classic']);
add_filter('use_block_editor_for_post', static fn (bool $use): bool => $quelora_e2e_classic ? false : $use);

// A comment text holding the first word is scored as toxic; one holding the second is rejected by the language model.
$quelora_e2e_toxic = 'e2e-toxic';
$quelora_e2e_insult = 'e2e-insult';

/**
 * Appends an entry to one of the suite's lists (an option that is not autoloaded), keeping the latest 50.
 *
 * @param array<string, mixed> $entry
 */
$quelora_e2e_log = static function (string $option, array $entry): void {
    $entries = get_option($option, []);
    $entries = is_array($entries) ? $entries : [];
    $entries[] = $entry;
    update_option($option, array_slice($entries, -50), false);
};

/**
 * A recorded answer of tests/fixtures/, as the HTTP API returns one.
 *
 * @return array<string, mixed>
 */
$quelora_e2e_answer = static function (string $fixture): array {
    return [
        'headers' => ['content-type' => 'application/json; charset=UTF-8'],
        // The setup records where tests/fixtures/ is: a site that installed the plugin from the release zip has it
        // outside the plugin's folder (tests/release/run.sh).
        'body' => (string) file_get_contents(
            (string) get_option('quelora_e2e_fixtures', QUELORA_COMMENTS_DIR . 'tests/fixtures/') . $fixture
        ),
        'response' => ['code' => 200, 'message' => 'OK'],
        'cookies' => [],
        'filename' => null,
    ];
};

add_filter(
    'pre_http_request',
    /**
     * @param false|array<string, mixed>|WP_Error $preempt
     * @param array<string, mixed>                $args
     * @return false|array<string, mixed>|WP_Error
     */
    static function (
        $preempt,
        array $args,
        string $url
    ) use (
        $quelora_e2e_toxic,
        $quelora_e2e_log,
        $quelora_e2e_answer
    ) {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $body = is_string($args['body'] ?? null) ? $args['body'] : '';
        $json = json_decode($body, true);
        $json = is_array($json) ? $json : [];

        if ('commentanalyzer.googleapis.com' === $host) {
            $text = (string) ($json['comment']['text'] ?? '');
            $quelora_e2e_log('quelora_e2e_outbound', ['service' => 'perspective', 'text' => $text]);

            return $quelora_e2e_answer(
                'toxicity/perspective-' . (str_contains($text, $quelora_e2e_toxic) ? 'toxic' : 'polite') . '.json'
            );
        }
        if ('translation.googleapis.com' === $host && '/language/translate/v2' === $path) {
            $text = is_string($json['q'] ?? null) ? $json['q'] : '';
            $target = is_string($json['target'] ?? null) ? $json['target'] : '';
            $quelora_e2e_log(
                'quelora_e2e_outbound',
                ['service' => 'google-translate', 'text' => $text, 'target' => $target]
            );

            return [
                'headers' => ['content-type' => 'application/json; charset=UTF-8'],
                'body' => (string) wp_json_encode(
                    ['data' => ['translations' => [['translatedText' => '[' . $target . '] ' . $text]]]]
                ),
                'response' => ['code' => 200, 'message' => 'OK'],
                'cookies' => [],
                'filename' => null,
            ];
        }
        if ('challenges.cloudflare.com' === $host && '/turnstile/v0/siteverify' === $path) {
            parse_str($body, $fields);
            $token = is_string($fields['response'] ?? null) ? $fields['response'] : '';
            $quelora_e2e_log('quelora_e2e_outbound', ['service' => 'turnstile', 'token' => $token]);
            $answers = [
                '1x0000000000000000000000000000000AA' => 'turnstile-success.json',
                '2x0000000000000000000000000000000AA' => 'turnstile-invalid.json',
                '3x0000000000000000000000000000000AA' => 'turnstile-duplicate.json',
            ];

            return $quelora_e2e_answer('captcha/' . ($answers[$fields['secret'] ?? ''] ?? 'turnstile-bad-secret.json'));
        }
        $services = [
            'rest.akismet.com',
            'challenges.cloudflare.com',
            'www.google.com',
            'translation.googleapis.com',
            'ws.detectlanguage.com',
            'api.giphy.com',
        ];
        if (in_array($host, $services, true)) {
            return new WP_Error('http_request_failed', 'End-to-end site: provider requests are not sent.');
        }

        return $preempt;
    },
    10,
    3
);

// Web Push (decision D141): the push service of the test browsers, `push.example.test`, answered here. Each request is
// kept in `quelora_e2e_push` (URL, headers, body in base64) for the test to decrypt, and answered with the status
// `quelora_e2e_push_status` holds, 201 by default. The host is added to the browsers' push services the plugin calls.
add_filter(
    'quelora_comments_push_services',
    static fn (array $hosts): array => array_merge($hosts, ['push.example.test'])
);
add_filter(
    'pre_http_request',
    /**
     * @param false|array<string, mixed>|WP_Error $preempt
     * @param array<string, mixed>                $args
     * @return false|array<string, mixed>|WP_Error
     */
    static function ($preempt, array $args, string $url) use ($quelora_e2e_log) {
        if ('push.example.test' !== (string) wp_parse_url($url, PHP_URL_HOST)) {
            return $preempt;
        }
        $quelora_e2e_log('quelora_e2e_push', [
            'url' => $url,
            'headers' => is_array($args['headers'] ?? null) ? $args['headers'] : [],
            'body' => base64_encode(is_string($args['body'] ?? null) ? $args['body'] : ''),
        ]);
        $status = (int) get_option('quelora_e2e_push_status', 201);

        return [
            'headers' => [],
            'body' => '',
            'response' => ['code' => $status, 'message' => ''],
            'cookies' => [],
            'filename' => null,
        ];
    },
    10,
    3
);

add_filter(
    'pre_http_request',
    /**
     * @param false|array<string, mixed>|WP_Error $preempt
     * @param array<string, mixed>                $args
     * @return false|array<string, mixed>|WP_Error
     */
    static function ($preempt, array $args, string $url) {
        if ('https://comments.quelora.org/cloud.json' !== $url) {
            return $preempt;
        }
        $open = '1' !== get_option('quelora_e2e_cloud_closed');

        return [
            'headers' => ['content-type' => 'application/json'],
            'body' => (string) wp_json_encode([
                'schema' => 1,
                'cloud' => ['available' => $open, 'signup_url' => 'https://comments.quelora.org/en/sign-up'],
            ]),
            'response' => ['code' => 200, 'message' => 'OK'],
            'cookies' => [],
            'filename' => null,
        ];
    },
    10,
    3
);

// The test doubles (the mock cloud of the PHPUnit suites): the checkout's Composer autoloader knows them, but a site
// installed from the release zip has the zip's classmap only, and the suite's tests/ mounted in wp-content/quelora-e2e
// (tests/release/run.sh). Loaded from whichever of the two folders holds them, as composer.json's autoload-dev maps
// them.
spl_autoload_register(static function (string $class): void {
    $namespaces = [
        'Quelora\\Comments\\Tests\\Unit\\' => 'unit/',
        'Quelora\\Comments\\Tests\\Integration\\' => 'integration/',
    ];
    foreach ($namespaces as $prefix => $folder) {
        if (0 !== strpos($class, $prefix)) {
            continue;
        }
        $relative = $folder . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        foreach ([WP_PLUGIN_DIR . '/quelora-comments/tests/', WP_CONTENT_DIR . '/quelora-e2e/tests/'] as $tests) {
            if (is_readable($tests . $relative)) {
                require_once $tests . $relative;

                return;
            }
        }
    }
});

// The language model: the AI provider of the PHPUnit suites, registered in WordPress's AI Client and set up, as a
// provider plugin and its connector would be (after core listed the site's connectors: the stand-in is none of
// them). Each request it answers is listed with the prompt it carried.
add_action('init', static function () use ($quelora_e2e_insult, $quelora_e2e_log): void {
    if (!function_exists('wp_ai_client_prompt')) {
        return;
    }
    \Quelora\Comments\Tests\Integration\Integrations\AiClient\FakeAiProvider::answers(
        static function (string $prompt) use ($quelora_e2e_insult, $quelora_e2e_log): string {
            $quelora_e2e_log('quelora_e2e_outbound', ['service' => 'ai-client', 'text' => $prompt]);

            return str_contains($prompt, $quelora_e2e_insult)
                ? '{"verdict":"Comment Rejected","reason":"The comment insults another reader."}'
                : '{"verdict":"Comment Approved","reason":""}';
        },
        [208, 12, 220]
    );
}, 16);

if ('1' === get_option('quelora_e2e_cloud')) {
    add_action('plugins_loaded', static function (): void {
        $cloud = (new \Quelora\Comments\Tests\Unit\Doubles\MockCloud(time()))->complete()
            ->forSite((string) get_option('quelora_client_id'));
        // A suspended or read-only tenant (cloud-suspended and cloud-read-only specs) and the plan its config reports.
        $cloud->suspended = '1' === get_option('quelora_e2e_cloud_suspended');
        $cloud->readOnly = '1' === get_option('quelora_e2e_cloud_read_only');
        $plan = json_decode((string) get_option('quelora_e2e_cloud_plan', ''), true);
        $cloud->capabilityExtras = is_array($plan) ? $plan : [];
        // The migration routes keep their imports and exports between requests (`quelora_e2e_cloud_migration`).
        $saved = get_option('quelora_e2e_cloud_migration');
        if (is_array($saved)) {
            $cloud->migration->fromArray($saved);
        }
        $before = $cloud->migration->toArray();
        add_action('shutdown', static function () use ($cloud, $before): void {
            $after = $cloud->migration->toArray();
            if ($after !== $before) {
                update_option('quelora_e2e_cloud_migration', $after, false);
            }
        });
        (new \Quelora\Comments\Tests\Integration\Cloud\MockCloudHttp($cloud))->register();
    }, 0);
}

add_filter(
    'pre_wp_mail',
    /**
     * @param null|bool            $short
     * @param array<string, mixed> $atts
     */
    static function ($short, array $atts) use ($quelora_e2e_log): bool {
        $to = $atts['to'] ?? [];
        $quelora_e2e_log('quelora_e2e_mails', [
            'to' => is_array($to) ? array_values($to) : [(string) $to],
            'subject' => (string) ($atts['subject'] ?? ''),
            'message' => (string) ($atts['message'] ?? ''),
            'headers' => $atts['headers'] ?? [],
            'queue' => doing_action('quelora_comments_run_jobs'),
        ]);

        return true;
    },
    10,
    2
);
