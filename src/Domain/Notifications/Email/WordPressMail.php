<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications\Email;

use Closure;
use Quelora\Comments\Infrastructure\Usage\ExternalSpend;
use WP_User;

/**
 * What a notification e-mail needs from WordPress: the recipient's account, the site's name, pages and locales, and
 * `wp_mail()` itself (specs/services.md §15.5: the site's mailer, no SMTP of the plugin's own).
 */
final class WordPressMail
{
    /**
     * Name `wp_mail()` uses as sender when nothing else chose one.
     */
    private const DEFAULT_FROM_NAME = 'WordPress';

    /**
     * The address of an existing account, when WordPress considers it valid.
     */
    public function address(int $userId): ?string
    {
        $user = $userId > 0 ? get_userdata($userId) : false;
        if (!$user instanceof WP_User) {
            return null;
        }
        $email = (string) $user->user_email;

        return false === is_email($email) ? null : $email;
    }

    /**
     * The account's own locale (its profile's "Language" setting), else the site's.
     */
    public function userLocale(int $userId): string
    {
        return get_user_locale($userId);
    }

    /**
     * The site's locale.
     */
    public function siteLocale(): string
    {
        return get_locale();
    }

    /**
     * Runs the callback with WordPress switched to a locale, so gettext strings come out in that language; when the
     * locale is not installed the current one stays.
     *
     * @template T
     * @param Closure(): T $render
     * @return T
     */
    public function inLocale(string $locale, Closure $render): mixed
    {
        $switched = switch_to_locale($locale);
        try {
            return $render();
        } finally {
            if ($switched) {
                restore_previous_locale();
            }
        }
    }

    /**
     * The site's name as plain text.
     */
    public function siteName(): string
    {
        return wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
    }

    /**
     * The site's home page.
     */
    public function homeUrl(): string
    {
        return home_url('/');
    }

    /**
     * The site's privacy policy page, or an empty string when it has none.
     */
    public function privacyUrl(): string
    {
        return get_privacy_policy_url();
    }

    /**
     * The site's logo for the e-mail header (decision D155): the theme's custom logo, else the site icon; null when
     * the site has neither.
     */
    public function logoUrl(): ?string
    {
        $logo = (int) get_theme_mod('custom_logo');
        $url = $logo > 0 ? wp_get_attachment_image_url($logo, 'medium') : false;
        if (!is_string($url) || '' === $url) {
            $url = get_site_icon_url(192);
        }

        return '' !== $url ? $url : null;
    }

    /**
     * The address of a WordPress post, or null when there is none.
     */
    public function permalink(?int $postId): ?string
    {
        $url = null === $postId || $postId <= 0 ? false : get_permalink($postId);

        return is_string($url) && '' !== $url ? $url : null;
    }

    /**
     * Sends an HTML e-mail with `wp_mail()`; returns its answer.
     *
     * The sender's address is WordPress's; its name is the site's (decision D33) unless a plugin or the site already
     * chose one: the filter runs early and only replaces WordPress's default name. An e-mail `wp_mail()` accepted is
     * reported as one send (ExternalSpend, stage 10).
     *
     * @param list<string> $headers Extra headers.
     */
    public function send(string $to, string $subject, string $html, array $headers): bool
    {
        $siteName = $this->siteName();
        $fromName = static fn (mixed $name): mixed => self::DEFAULT_FROM_NAME === $name && '' !== $siteName
            ? $siteName
            : $name;
        add_filter('wp_mail_from_name', $fromName, 1);
        try {
            $sent = wp_mail($to, $subject, $html, array_merge(['Content-Type: text/html; charset=UTF-8'], $headers));
            if ($sent) {
                ExternalSpend::record(ExternalSpend::EMAIL);
            }

            return $sent;
        } finally {
            remove_filter('wp_mail_from_name', $fromName, 1);
        }
    }
}
