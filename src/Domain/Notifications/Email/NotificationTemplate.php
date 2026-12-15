<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications\Email;

/**
 * The HTML of a notification e-mail: the original's notification template (specs/services.md §15.6), with the
 * changes services.md §15.5 asks for and decision D33 settles. The site's name replaces the "Quelora" brand; the
 * Spanish fallback-link sentence and footer become translatable English strings; the footer's dead links become the
 * unsubscribe link and the site's privacy policy page (when it has one); the document carries the recipient's
 * language and direction.
 *
 * Everything inserted is escaped here, except the body, which EmailMessages::html() already escaped. The colors
 * (EmailColors) and the logo are the optional branding of services.md §15.8 (decision D155); with the default colors
 * and no logo the document is the one the plugin always sent.
 */
final class NotificationTemplate
{
    /**
     * Languages written right to left, among those the messages ship.
     */
    private const RTL = ['ar', 'he'];

    /**
     * The button and the link under it; `{url}`, `{label}` and `{fallback}` are replaced with escaped values.
     */
    private const ACTION = '
            <div class="button-container">
                <a href="{url}" class="button" target="_blank">{label}</a>
            </div>
            <div class="fallback-link">
                <p style="margin: 0;">{fallback}</p>
                <a href="{url}">{url}</a>
            </div>';

    /**
     * The site's logo in the header, in place of the site's name, which stays its text alternative; `{src}` and
     * `{alt}` are replaced with escaped values. Inline styles: mail clients drop many style sheets.
     */
    private const LOGO = '<img src="{src}" alt="{alt}" style="display: block; max-width: 200px; max-height: 60px;'
        . ' border: 0; margin: 0 auto;">';

    /**
     * The document; each `{name}` is replaced with an escaped value (or the escaped body), `{color:name}` with a
     * color of EmailColors. Plain strings rather than a heredoc, which the WordPress.org Plugin Check refuses.
     */
    private const DOCUMENT = '<!DOCTYPE html>
<html lang="{lang}" dir="{dir}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{titleHtml}</title>
    <style>
        body {
            margin: 0; padding: 0; line-height: 1.6;
            font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif;
            color: {color:text}; background-color: {color:background};
        }
        .wrapper {
            max-width: 600px; margin: 20px auto; background-color: {color:container}; border-radius: 8px;
            overflow: hidden; box-shadow: 0 2px 8px rgba(0,0,0,0.05);
        }
        .header { background-color: {color:primary}; padding: 20px 40px; text-align: center; }
        .header-logo {
            font-size: 24px; font-weight: bold; color: #FFFFFF; text-decoration: none; display: inline-block;
        }
        .content { padding: 40px; text-align: start; }
        .message-body { font-size: 16px; margin-bottom: 30px; color: {color:text}; }

        /* CTA Button */
        .button-container { text-align: center; margin: 35px 0; }
        .button {
            background-color: {color:primary}; color: #ffffff !important; padding: 12px 30px; border-radius: 6px;
            text-decoration: none; font-weight: bold; font-size: 16px; display: inline-block;
        }

        /* Fallback Link for accessibility/plain-text preference */
        .fallback-link {
            margin-top: 25px; font-size: 12px; color: {color:secondaryText}; text-align: center;
            word-break: break-all;
        }
        .fallback-link a { color: {color:primary}; text-decoration: none; }

        .footer {
            background-color: {color:container}; padding: 30px; text-align: center; font-size: 12px;
            color: {color:secondaryText}; border-top: 1px solid {color:border};
        }
        .footer a { color: {color:secondaryText}; text-decoration: underline; }
    </style>
</head>
<body>
    <div class="wrapper">
        <div class="header">
            <a href="{home}" class="header-logo">{brand}</a>
        </div>

        <div class="content">
            <h2 style="margin-top: 0; font-weight: 600; font-size: 20px;">{titleHtml}</h2>

            <div class="message-body">
                {body}
            </div>
{action}
        </div>

        <div class="footer">
            <p>{copyright}</p>
            <p>
                {links}
            </p>
        </div>
    </div>
</body>
</html>';

    /**
     * Renders the e-mail. Call it in the recipient's locale: the fixed strings are translated with gettext.
     *
     * @param string      $title          The subject, plain text.
     * @param string      $body           The message, escaped HTML.
     * @param string|null $actionUrl      Where the button leads; no button without it.
     * @param string      $actionText     The button's label, plain text.
     * @param string      $language       The two-letter language of the texts.
     * @param string      $siteName       The site's name, plain text.
     * @param string      $homeUrl        The site's home page.
     * @param string      $unsubscribeUrl The recipient's unsubscribe link.
     * @param string      $privacyUrl     The site's privacy policy page, or empty.
     * @param string      $year           The year of the copyright line.
     * @param array<string, string> $colors The colors by name (EmailColors::DEFAULTS); unknown names and values
     *                                      that are not hexadecimal colors are ignored.
     * @param string|null $logoUrl        The site's logo, shown instead of the site's name; none when null.
     */
    public function render(
        string $title,
        string $body,
        ?string $actionUrl,
        string $actionText,
        string $language,
        string $siteName,
        string $homeUrl,
        string $unsubscribeUrl,
        string $privacyUrl,
        string $year,
        array $colors = EmailColors::DEFAULTS,
        ?string $logoUrl = null
    ): string {
        $lang = esc_attr($language);
        $dir = in_array($language, self::RTL, true) ? 'rtl' : 'ltr';
        $titleHtml = esc_html($title);
        $site = esc_html($siteName);
        $logo = null === $logoUrl ? '' : esc_url($logoUrl);
        $brand = '' === $logo ? $site : strtr(self::LOGO, ['{src}' => $logo, '{alt}' => esc_attr($siteName)]);
        $home = esc_url($homeUrl);
        $action = '';
        if (null !== $actionUrl && '' !== $actionUrl) {
            $url = esc_url($actionUrl);
            $label = esc_html($actionText);
            $fallback = esc_html__('If the button does not work, copy this link:', 'quelora-comments');
            $action = strtr(self::ACTION, ['{url}' => $url, '{label}' => $label, '{fallback}' => $fallback]);
        }
        $copyright = esc_html(sprintf(
            /* translators: 1: a year, 2: the site's name. */
            __('© %1$s %2$s. All rights reserved.', 'quelora-comments'),
            $year,
            $siteName
        ));
        $links = '<a href="' . esc_url($unsubscribeUrl) . '">' . esc_html__('Unsubscribe', 'quelora-comments') . '</a>';
        if ('' !== $privacyUrl) {
            $links .= ' | <a href="' . esc_url($privacyUrl) . '">'
                . esc_html__('Privacy Policy', 'quelora-comments') . '</a>';
        }

        $values = [
            '{lang}' => $lang,
            '{dir}' => $dir,
            '{titleHtml}' => $titleHtml,
            '{home}' => $home,
            '{brand}' => $brand,
            '{body}' => $body,
            '{action}' => $action,
            '{copyright}' => $copyright,
            '{links}' => $links,
        ];
        // Only hexadecimal colors reach the style sheet, whoever chose them.
        foreach (EmailColors::merge(EmailColors::DEFAULTS, $colors) as $name => $color) {
            $values['{color:' . $name . '}'] = $color;
        }

        // One pass: a placeholder inside an inserted value stays as written.
        return strtr(self::DOCUMENT, $values);
    }
}
