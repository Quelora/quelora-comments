<?php

/**
 * A stand-in for the Akismet plugin's `Akismet` class in the integration tests, with the two public methods the
 * plugin's spam filter calls and the behavior of Akismet's own: the key comes from the `wordpress_api_key` option
 * (or the `WPCOM_API_KEY` constant) through the `akismet_get_api_key` filter, and `http_post()` posts to
 * rest.akismet.com with `wp_remote_post()`, answering `[headers, body]`, or two empty strings when the request
 * fails. Tests answer the requests with `pre_http_request`; the bootstrap fails any request they do not answer.
 *
 * Akismet is not installed in the tests site: with this class it is "active", and "configured" once a test saves a
 * key. Without a key nothing is asked, so the other tests are unaffected.
 */

declare(strict_types=1);

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace -- Akismet's class is global.
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the names of Akismet's methods.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps

/**
 * The Akismet plugin's public API, as far as the spam filter uses it.
 */
final class Akismet
{
    public const API_HOST = 'rest.akismet.com';

    /**
     * The site's Akismet key, as Akismet reads it.
     *
     * @return mixed
     */
    public static function get_api_key()
    {
        return apply_filters(
            'akismet_get_api_key',
            defined('WPCOM_API_KEY') ? constant('WPCOM_API_KEY') : get_option('wordpress_api_key')
        );
    }

    /**
     * Posts a request to Akismet's REST API with the site's key.
     *
     * @param string $request The URL-encoded parameters.
     * @param string $path    The API method, such as `comment-check`.
     * @return array{0: mixed, 1: string}
     */
    public static function http_post($request, $path)
    {
        $response = wp_remote_post(
            'https://' . self::API_HOST . '/1.1/' . $path,
            [
                'body' => $request . '&api_key=' . rawurlencode((string) self::get_api_key()),
                'headers' => [
                    'Content-Type' => 'application/x-www-form-urlencoded; charset=' . get_option('blog_charset'),
                    'Host' => self::API_HOST,
                ],
                'httpversion' => '1.0',
                'timeout' => 15,
            ]
        );
        if (is_wp_error($response)) {
            return ['', ''];
        }

        return [wp_remote_retrieve_headers($response), wp_remote_retrieve_body($response)];
    }
}
