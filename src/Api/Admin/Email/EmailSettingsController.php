<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Email;

use Closure;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Domain\Notifications\Email\ComposedEmail;
use Quelora\Comments\Domain\Notifications\Email\EmailBranding;
use Quelora\Comments\Domain\Notifications\Email\EmailColors;
use Quelora\Comments\Domain\Notifications\Email\EmailMessages;
use Quelora\Comments\Domain\Notifications\Email\NotificationEmailComposer;
use Quelora\Comments\Domain\Notifications\Email\NotificationEmails;
use Quelora\Comments\Domain\Notifications\Email\UnsubscribeLinks;
use Quelora\Comments\Domain\Notifications\Email\WordPressMail;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Settings → E-mail notifications (specs/services.md §15.8, decision D155): the optional branding of the
 * notification e-mails, a preview of each e-mail in each language, and a test e-mail to the administrator. Only
 * `manage_options` users, with the REST nonce (AdminAccess).
 *
 * - `GET /settings/email`: `{"success": true, "brandColor": string|null, "useSiteLogo": bool, "defaultColor":
 *   string, "siteLogo": bool, "types": [...], "languages": [...], "address": string|null, "cloud": bool}`;
 *   `siteLogo` says whether the site has a logo or an icon to show, `address` is the administrator's own address,
 *   where the test goes.
 * - `PUT /settings/email` `{"brandColor": "#0a7d4f"|""|null, "useSiteLogo": bool}`: saves the branding and answers
 *   the same shape; 400 `invalid_value` for a color that is not `#rgb` or `#rrggbb`, or a switch that is not a
 *   boolean.
 * - `GET /settings/email/preview?type=reply&language=es`: `{"success": true, "subject": string, "html": string}`,
 *   the e-mail of that kind composed by NotificationEmailComposer, as the job composes it, with sample data: a sample
 *   member, the site's home page as the post and a sample comment text. 400 `invalid_type` or `invalid_language`.
 * - `POST /settings/email/test` `{"type": ..., "language": ...}`: sends that preview with `wp_mail()` to the
 *   current administrator's own address, never another: `{"success": true, "sent": true, "to": string}`; 502
 *   `mail_failed` when `wp_mail()` refuses it, 409 `no_address` without a valid address, 429 `rate_limited` (with
 *   `retryAfter`, seconds) after TEST_LIMIT tests in TEST_WINDOW seconds by the same administrator.
 *
 * Every route is local (CloudPolicy::LOCAL). In cloud mode Quelora Cloud sends the notification e-mails (decision
 * D106): the branding and the test answer 409 `cloud_mode`; the state and the preview still read.
 */
final class EmailSettingsController extends AdminController
{
    /**
     * Test e-mails an administrator may send per window.
     */
    public const TEST_LIMIT = 5;

    /**
     * The window of TEST_LIMIT, in seconds.
     */
    public const TEST_WINDOW = 600;

    /**
     * The 12 languages of the notification texts (`languages/quelora/`, specs/services.md §16.3).
     *
     * @var list<string>
     */
    public const LANGUAGES = ['ar', 'de', 'en', 'es', 'fr', 'he', 'hi', 'it', 'ja', 'pt', 'ru', 'zh'];

    /**
     * The administrator's recent test e-mails (Unix times), in their user meta: a count that is not an option
     * (decision D70) and goes away with the account.
     */
    public const TEST_META = 'quelora_comments_email_tests';

    /**
     * The sample member's handle.
     */
    private const SAMPLE_MEMBER = 'sample_member';

    /**
     * The profile id of the preview's unsubscribe link: no member has it, so the link changes nothing.
     */
    private const SAMPLE_PROFILE = '000000000000000000000000';

    /** @var Closure(): int */
    private Closure $currentUser;

    /** @var Closure(): int */
    private Closure $now;

    /**
     * @param EmailBranding             $branding    The brand color and the logo switch.
     * @param NotificationEmailComposer $composer    Composes the e-mails, as the job does.
     * @param EmailMessages             $messages    Which languages have texts.
     * @param WordPressMail             $mail        The administrator's address and locale, the site, the mailer.
     * @param UnsubscribeLinks          $unsubscribe The preview's unsubscribe link.
     * @param CloudMode                 $mode        Whether the site is in cloud mode.
     * @param Closure(): int            $currentUser The WordPress user making the request.
     * @param Closure(): int            $now         The current Unix time.
     */
    public function __construct(
        private EmailBranding $branding,
        private NotificationEmailComposer $composer,
        private EmailMessages $messages,
        private WordPressMail $mail,
        private UnsubscribeLinks $unsubscribe,
        private CloudMode $mode,
        Closure $currentUser,
        Closure $now
    ) {
        $this->currentUser = $currentUser;
        $this->now = $now;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/settings/email',
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->current(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'PUT',
                '/settings/email',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->update($request),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'GET',
                '/settings/email/preview',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->preview(
                    $request->get_param('type'),
                    $request->get_param('language')
                ),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/settings/email/test',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->test($request),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function update(WP_REST_Request $request): WP_REST_Response
    {
        if ($this->cloud()) {
            return $this->cloudMode();
        }
        $body = Input::body($request);
        $color = $body['brandColor'] ?? null;
        $logo = $body['useSiteLogo'] ?? null;
        if ('' === $color) {
            $color = null;
        }
        if ((null !== $color && !EmailColors::isHex($color)) || !is_bool($logo)) {
            return $this->json(
                [
                    'success' => false,
                    'code' => 'invalid_value',
                    'error' => 'brandColor must be a color such as #1fa8f5, and useSiteLogo true or false.',
                ],
                400
            );
        }
        $this->branding->save(null === $color ? null : (string) $color, $logo);

        return $this->current();
    }

    private function preview(mixed $type, mixed $language): WP_REST_Response
    {
        $invalid = $this->invalid($type, $language);
        if (null !== $invalid) {
            return $invalid;
        }
        $email = $this->sample((string) $type, (string) $language);

        return $this->json(['success' => true, 'subject' => $email->subject, 'html' => $email->html]);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function test(WP_REST_Request $request): WP_REST_Response
    {
        if ($this->cloud()) {
            return $this->cloudMode();
        }
        $body = Input::body($request);
        $type = $body['type'] ?? null;
        $language = $body['language'] ?? null;
        $invalid = $this->invalid($type, $language);
        if (null !== $invalid) {
            return $invalid;
        }
        $user = ($this->currentUser)();
        // The administrator's own address, whatever the request says: the route never writes to anyone else.
        $address = $this->mail->address($user);
        if (null === $address) {
            return $this->json(
                ['success' => false, 'code' => 'no_address', 'error' => 'Your account has no valid e-mail address.'],
                409
            );
        }
        $now = ($this->now)();
        $recent = $this->recentTests($user, $now);
        if (count($recent) >= self::TEST_LIMIT) {
            return $this->json(
                [
                    'success' => false,
                    'code' => 'rate_limited',
                    'error' => 'Too many test e-mails. Try again later.',
                    'retryAfter' => max(1, min($recent) + self::TEST_WINDOW - $now),
                ],
                429
            );
        }
        $recent[] = $now;
        update_user_meta($user, self::TEST_META, $recent);

        $email = $this->sample((string) $type, (string) $language);
        if (!$this->mail->send($address, $email->subject, $email->html, $email->headers)) {
            return $this->json(
                [
                    'success' => false,
                    'sent' => false,
                    'code' => 'mail_failed',
                    'error' => 'wp_mail() did not accept the e-mail.',
                ],
                502
            );
        }

        return $this->json(['success' => true, 'sent' => true, 'to' => $address]);
    }

    /**
     * The e-mail of a kind with sample data, composed as the job composes it for a recipient who reads that
     * language and has the administrator's account.
     */
    private function sample(string $type, string $language): ComposedEmail
    {
        $user = ($this->currentUser)();

        return $this->composer->compose(
            kind: $type,
            actorName: self::SAMPLE_MEMBER,
            quoted: NotificationEmails::REPLY === $type
                ? __('Thanks for the article! This is a sample comment.', 'quelora-comments')
                : __('A sample post', 'quelora-comments'),
            actionUrl: $this->mail->homeUrl(),
            language: $language,
            locale: NotificationEmailComposer::locale(
                $language,
                $this->mail->userLocale($user),
                $this->mail->siteLocale()
            ),
            userId: $user,
            unsubscribeUrl: $this->unsubscribe->url(self::SAMPLE_PROFILE)
        );
    }

    /**
     * The 400 answer for a kind or a language the e-mails do not have, or null when both are known.
     */
    private function invalid(mixed $type, mixed $language): ?WP_REST_Response
    {
        if (!is_string($type) || !in_array($type, NotificationEmailComposer::KINDS, true)) {
            return $this->json(
                ['success' => false, 'code' => 'invalid_type', 'error' => 'Unknown notification type.'],
                400
            );
        }
        if (
            !is_string($language) || !in_array($language, self::LANGUAGES, true) || !$this->messages->knows($language)
        ) {
            return $this->json(
                ['success' => false, 'code' => 'invalid_language', 'error' => 'Unknown language.'],
                400
            );
        }

        return null;
    }

    /**
     * The administrator's test e-mails still inside the window.
     *
     * @return list<int>
     */
    private function recentTests(int $user, int $now): array
    {
        $stored = get_user_meta($user, self::TEST_META, true);
        $recent = [];
        foreach (is_array($stored) ? $stored : [] as $time) {
            if (is_int($time) && $time > $now - self::TEST_WINDOW && $time <= $now) {
                $recent[] = $time;
            }
        }

        return $recent;
    }

    private function current(): WP_REST_Response
    {
        return $this->json([
            'success' => true,
            'brandColor' => $this->branding->brandColor(),
            'useSiteLogo' => $this->branding->useSiteLogo(),
            'defaultColor' => strtolower(EmailColors::DEFAULTS['primary']),
            'siteLogo' => null !== $this->mail->logoUrl(),
            'types' => NotificationEmailComposer::KINDS,
            'languages' => self::LANGUAGES,
            'address' => $this->mail->address(($this->currentUser)()),
            'cloud' => $this->cloud(),
        ]);
    }

    private function cloud(): bool
    {
        return CloudMode::CLOUD === $this->mode->current();
    }

    private function cloudMode(): WP_REST_Response
    {
        return $this->json(
            [
                'success' => false,
                'code' => 'cloud_mode',
                'error' => 'Quelora Cloud sends the notification e-mails in cloud mode.',
            ],
            409
        );
    }
}
