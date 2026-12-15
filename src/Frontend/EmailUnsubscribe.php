<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Frontend;

use Quelora\Comments\Domain\Notifications\Email\UnsubscribeLinks;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\RowNotFound;

/**
 * The page behind the unsubscribe link of notification e-mails (UnsubscribeLinks): on the site's home URL, without
 * login, it turns the member's `notifications.email` setting off.
 *
 * Opening the link (GET) only asks for confirmation: mail scanners that follow links must not unsubscribe anyone.
 * The confirmation button, and mail clients that offer one-click unsubscribe (RFC 8058), POST to the same link,
 * which turns the setting off. The signature stands for the nonce a form would carry: only the link's recipient has
 * it.
 *
 * The answers never tell whether a member exists: a link with a wrong signature is refused before any lookup, and a
 * correctly signed link answers the same whether its profile still exists, still had e-mails on, or neither.
 */
final class EmailUnsubscribe
{
    /**
     * @param UnsubscribeLinks  $links    Signs and checks the links.
     * @param ProfileRepository $profiles The setting.
     * @param CacheService      $cache    The profile's cached reads.
     */
    public function __construct(
        private UnsubscribeLinks $links,
        private ProfileRepository $profiles,
        private CacheService $cache
    ) {
    }

    /**
     * `template_redirect`: answers a request that carries the link's arguments, and ends it.
     */
    public function onRequest(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- The link's signature replaces the nonce.
        if (!isset($_GET[UnsubscribeLinks::PROFILE_ARG]) || !is_string($_GET[UnsubscribeLinks::PROFILE_ARG])) {
            return;
        }
        $profileId = sanitize_text_field(wp_unslash($_GET[UnsubscribeLinks::PROFILE_ARG]));
        $signature = isset($_GET[UnsubscribeLinks::SIGNATURE_ARG]) && is_string($_GET[UnsubscribeLinks::SIGNATURE_ARG])
            ? sanitize_text_field(wp_unslash($_GET[UnsubscribeLinks::SIGNATURE_ARG]))
            : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])
            ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))
            : 'GET';

        $answer = $this->answer($profileId, $signature, 'POST' === strtoupper($method));
        nocache_headers();
        if (!headers_sent()) {
            header('X-Robots-Tag: noindex, nofollow');
        }
        // The answer is built escaped; kses keeps its paragraphs, form and button.
        wp_die(wp_kses_post($answer['html']), esc_html($answer['title']), ['response' => (int) $answer['status']]);
    }

    /**
     * The answer to a link: refused, a confirmation form (`$confirmed` false) or done.
     *
     * @return array{status: int, title: string, html: string}
     */
    public function answer(string $profileId, string $signature, bool $confirmed): array
    {
        $title = __('Unsubscribe', 'quelora-comments');
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        if (!$this->links->verify($profileId, $signature)) {
            return [
                'status' => 400,
                'title' => $title,
                'html' => '<p>' . esc_html__('This unsubscribe link is not valid.', 'quelora-comments') . '</p><p>'
                    . esc_html__(
                        'Open the whole link from the e-mail, or turn notifications off in your profile settings.',
                        'quelora-comments'
                    ) . '</p>',
            ];
        }
        if (!$confirmed) {
            return [
                'status' => 200,
                'title' => $title,
                'html' => '<p>' . esc_html(sprintf(
                    /* translators: %s: the site's name. */
                    __('Stop receiving notification e-mails from %s?', 'quelora-comments'),
                    $site
                )) . '</p><form method="post" action="' . esc_url($this->links->url($profileId)) . '">'
                    . '<p><button type="submit" class="button">' . esc_html__('Unsubscribe', 'quelora-comments')
                    . '</button></p></form>',
            ];
        }
        try {
            $this->turnOff($profileId);
        } catch (DatabaseError) {
            return [
                'status' => 500,
                'title' => $title,
                'html' => '<p>' . esc_html__(
                    'Your choice could not be saved. Please try again later.',
                    'quelora-comments'
                ) . '</p>',
            ];
        }

        return [
            'status' => 200,
            'title' => $title,
            'html' => '<p>' . esc_html(sprintf(
                /* translators: %s: the site's name. */
                __('You will no longer receive notification e-mails from %s.', 'quelora-comments'),
                $site
            )) . '</p><p>' . esc_html__(
                'You can turn them back on in the notification settings of your profile.',
                'quelora-comments'
            ) . '</p>',
        ];
    }

    /**
     * Turns the profile's e-mail notifications off, when it exists and they are on.
     *
     * @throws DatabaseError
     */
    private function turnOff(string $profileId): void
    {
        $profile = $this->profiles->findById($profileId);
        if (null === $profile || !$profile->settings->notificationsEmail) {
            return;
        }
        try {
            $this->profiles->updateSettings($profile->author, 'notifications.email', false);
        } catch (RowNotFound) {
            // Deleted meanwhile: nothing left to send to.
            return;
        }
        $this->cache->bump(CacheService::profile($profile->id));
    }
}
