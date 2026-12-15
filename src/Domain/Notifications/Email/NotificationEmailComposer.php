<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications\Email;

use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Database\Clock;

/**
 * Composes a notification e-mail: its texts in the recipient's language, the template with the site's branding, and
 * the developer filters (specs/services.md §15.8, decision D155). The job that sends the e-mails
 * (NotificationEmailJob) and the preview and test e-mail of Settings → E-mail notifications (EmailSettingsController)
 * both call compose(), so what the administrator sees is what members receive.
 *
 * | Kind    | Subject / body              | Variables                            | Button                      |
 * |---------|-----------------------------|--------------------------------------|-----------------------------|
 * | reply   | `comment.title` / `.message` | `name`, `comment` = the parent's text | `email.action_view_reply`   |
 * | comment | `comment.title` / `.message` | `name`, `comment` = the post's title  | `email.action_view_comment` |
 * | mention | `post_mentioned.*`          | `name`                               | `email.action_view_comment` |
 * | follower, follow_request, follow_approved | `{kind}.*` | `name`                  | none                        |
 *
 * The filters run after the branding, in this order, each with the same context (no address, no secret):
 *
 * - `quelora_comments_email_colors` (`array $colors, array $context`): the template's colors by name (`primary`,
 *   `text`, `background`, `container`, `secondaryText`, `border`). Only hexadecimal colors (`#rgb`, `#rrggbb`) of
 *   known names are taken; anything else keeps its color.
 * - `quelora_comments_email_html` (`string $html, array $context`): the finished document. A value that is not a
 *   non-empty string is ignored; what a callback adds is its own to escape.
 * - `quelora_comments_email_subject` (`string $subject, array $context`): the subject line only (the heading in the
 *   document keeps the message's title). Line breaks become spaces; an empty value is ignored.
 * - `quelora_comments_email_headers` (`list<string> $headers, array $context`): the extra headers, `Name: value`.
 *   `List-Unsubscribe`, `List-Unsubscribe-Post` and `Content-Type` stay the plugin's: callbacks cannot remove or
 *   replace them. Entries that are not one `Name: value` line are dropped.
 *
 * `$context` is `['type' => kind, 'language' => two letters, 'locale' => WordPress locale, 'user_id' => the
 * recipient's WordPress user]`.
 */
final class NotificationEmailComposer
{
    public const COLORS_FILTER = 'quelora_comments_email_colors';

    public const HTML_FILTER = 'quelora_comments_email_html';

    public const SUBJECT_FILTER = 'quelora_comments_email_subject';

    public const HEADERS_FILTER = 'quelora_comments_email_headers';

    /**
     * Every kind the plugin sends by e-mail, in the order the settings list them.
     *
     * @var list<string>
     */
    public const KINDS = [...NotificationEmails::KINDS, ...NotificationEmails::FOLLOW_KINDS];

    /**
     * Headers the plugin sets itself (lowercased names): a filter's entries with these names are dropped.
     */
    private const OWN_HEADERS = ['content-type', 'list-unsubscribe', 'list-unsubscribe-post'];

    /**
     * @param EmailMessages        $messages The localized texts.
     * @param NotificationTemplate $template The HTML.
     * @param WordPressMail        $mail     The site: its name, pages, logo and locales.
     * @param EmailBranding        $branding The brand color and the logo switch.
     * @param Clock                $clock    The copyright year.
     */
    public function __construct(
        private EmailMessages $messages,
        private NotificationTemplate $template,
        private WordPressMail $mail,
        private EmailBranding $branding,
        private Clock $clock
    ) {
    }

    /**
     * Composes the e-mail of one notification.
     *
     * @param string      $kind           One of KINDS.
     * @param string      $actorName      The actor's handle.
     * @param string      $quoted         The parent's text for a reply, the post's title for a comment; unused by the
     *                                    other kinds.
     * @param string|null $actionUrl      Where the button leads, for the comment kinds; no button without it.
     * @param string      $language       The two-letter language of the texts.
     * @param string      $locale         The WordPress locale of the template's fixed strings (locale()).
     * @param int         $userId         The recipient's WordPress user.
     * @param string      $unsubscribeUrl The recipient's unsubscribe link.
     * @throws InvalidArgumentException When the kind is unknown (a programming error).
     */
    public function compose(
        string $kind,
        string $actorName,
        string $quoted,
        ?string $actionUrl,
        string $language,
        string $locale,
        int $userId,
        string $unsubscribeUrl
    ): ComposedEmail {
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('Unknown notification e-mail kind.');
        }
        [$titleKey, $messageKey, $actionKey] = match ($kind) {
            NotificationEmails::REPLY => ['comment.title', 'comment.message', 'email.action_view_reply'],
            NotificationEmails::COMMENT => ['comment.title', 'comment.message', 'email.action_view_comment'],
            NotificationEmails::MENTION => [
                'post_mentioned.title',
                'post_mentioned.message',
                'email.action_view_comment',
            ],
            default => [$kind . '.title', $kind . '.message', 'email.default_action'],
        };
        $vars = ['name' => $actorName];
        if (NotificationEmails::REPLY === $kind || NotificationEmails::COMMENT === $kind) {
            $vars['comment'] = $quoted;
        }
        if (in_array($kind, NotificationEmails::FOLLOW_KINDS, true)) {
            // The follow e-mails have no button (decision D89).
            $actionUrl = null;
        }
        $context = ['type' => $kind, 'language' => $language, 'locale' => $locale, 'user_id' => $userId];

        $title = $this->messages->text($titleKey, $language, $vars);
        $colors = $this->branding->colors();
        $colors = EmailColors::merge($colors, apply_filters(self::COLORS_FILTER, $colors, $context));
        $logo = $this->branding->useSiteLogo() ? $this->mail->logoUrl() : null;
        $html = $this->mail->inLocale($locale, fn (): string => $this->template->render(
            title: $title,
            body: $this->messages->html($messageKey, $language, $vars),
            actionUrl: $actionUrl,
            actionText: $this->messages->text($actionKey, $language),
            language: $language,
            siteName: $this->mail->siteName(),
            homeUrl: $this->mail->homeUrl(),
            unsubscribeUrl: $unsubscribeUrl,
            privacyUrl: $this->mail->privacyUrl(),
            year: gmdate('Y', intdiv($this->clock->milliseconds(), 1000)),
            colors: $colors,
            logoUrl: $logo
        ));
        $filteredHtml = apply_filters(self::HTML_FILTER, $html, $context);
        $subject = apply_filters(self::SUBJECT_FILTER, $title, $context);
        $subject = is_string($subject) ? trim((string) preg_replace('/[\r\n\t]+/', ' ', $subject)) : '';
        $own = [
            // RFC 2369 and RFC 8058: mail clients offer the link, and may use it with one POST.
            'List-Unsubscribe: <' . $unsubscribeUrl . '>',
            'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
        ];

        return new ComposedEmail(
            '' === $subject ? $title : $subject,
            is_string($filteredHtml) && '' !== $filteredHtml ? $filteredHtml : $html,
            [...$own, ...self::extraHeaders(apply_filters(self::HEADERS_FILTER, $own, $context))]
        );
    }

    /**
     * The WordPress locale of the template's fixed strings: the account's or the site's when it is in the texts'
     * language, else English.
     */
    public static function locale(string $language, string $userLocale, string $siteLocale): string
    {
        foreach ([$userLocale, $siteLocale] as $locale) {
            if (EmailMessages::language($locale) === $language) {
                return $locale;
            }
        }

        return 'en_US';
    }

    /**
     * The headers a filter returned that the plugin does not set itself: one `Name: value` line each.
     *
     * @return list<string>
     */
    private static function extraHeaders(mixed $headers): array
    {
        $extra = [];
        foreach (is_array($headers) ? $headers : [] as $header) {
            if (
                !is_string($header)
                || 1 !== preg_match('/^([A-Za-z0-9][A-Za-z0-9-]*)[ \t]*:[^\r\n]*$/D', $header, $match)
                || in_array(strtolower($match[1]), self::OWN_HEADERS, true)
            ) {
                continue;
            }
            $extra[] = $header;
        }

        return $extra;
    }
}
