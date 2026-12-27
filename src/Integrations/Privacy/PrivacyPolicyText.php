<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Privacy;

use Quelora\Comments\Cloud\Legal\CloudLegal;

/**
 * The text the plugin suggests for the site's privacy policy (Settings → Privacy → Policy Guide).
 *
 * It says what the plugin stores and which outside services can receive members' data, listing only the services
 * the plugin calls or shows itself, each "when enabled": the administrator keeps the paragraphs of the services the
 * site uses. Quelora Cloud's paragraph links its privacy policy at the address in `CloudLegal` (D128, D149).
 * Paragraphs marked `privacy-policy-tutorial` are notes for the administrator, the others are the suggested text.
 * Each sentence is its own translatable string.
 */
final class PrivacyPolicyText
{
    /**
     * The policy text as HTML.
     */
    public static function html(): string
    {
        return self::note([
            __('Quelora Comments keeps comments and community activity in the site\'s database.', 'quelora-comments'),
            __('Outside services receive data only when an administrator turns them on.', 'quelora-comments'),
            __('Keep the paragraphs of the services this site uses.', 'quelora-comments'),
        ])
            . '<strong class="privacy-policy-tutorial">'
            . esc_html__('Suggested text:', 'quelora-comments')
            . '</strong> '
            . self::paragraph([
                __('When you comment while logged in, we store your comments and replies.', 'quelora-comments'),
                __('We also store your likes, bookmarks and shares and the members you block.', 'quelora-comments'),
                __(
                    'We store the members you follow, the members who follow you and your follow requests.',
                    'quelora-comments'
                ),
                __('We store the reports you send and the notifications addressed to you.', 'quelora-comments'),
                __('All of it is linked to a comment profile created from your account.', 'quelora-comments'),
                __(
                    'The profile holds a public handle, your name, your email address and your avatar.',
                    'quelora-comments'
                ),
                __(
                    'It also holds any image you upload, your language and your notification settings.',
                    'quelora-comments'
                ),
                __('Your handle, name and picture are shown with your comments.', 'quelora-comments'),
                __(
                    'Social accounts, a website or a WhatsApp number you add are shown in your profile only.',
                    'quelora-comments'
                ),
                __('Your privacy settings decide which members see them.', 'quelora-comments'),
            ])
            . self::paragraph([
                __('Replies, mentions and comments on your posts are notified by email.', 'quelora-comments'),
                __('So are new followers, follow requests and approved requests.', 'quelora-comments'),
                __('You can turn email notifications off in the comment area.', 'quelora-comments'),
                __('Every email has an unsubscribe link.', 'quelora-comments'),
            ])
            . self::note([
                __(
                    'Keep the next paragraph only if push notifications are on in Quelora → Settings.',
                    'quelora-comments'
                ),
            ])
            . self::paragraph([
                __(
                    'Push notifications: if you turn them on in the comment area, your browser subscribes to them.',
                    'quelora-comments'
                ),
                __(
                    'We store the subscription: the address of your browser\'s push service and its keys.',
                    'quelora-comments'
                ),
                __(
                    'The same notifications as the emails are then sent, encrypted, through that push service.',
                    'quelora-comments'
                ),
                __(
                    'It is run by your browser\'s vendor, such as Google, Mozilla, Apple or Microsoft.',
                    'quelora-comments'
                ),
                __('It cannot read the notifications, but it learns when they are sent.', 'quelora-comments'),
                __('Turning push off in the comment area deletes the subscription.', 'quelora-comments'),
            ])
            . self::note([
                __(
                    'Keep the next paragraph only if audio comments are on in Quelora → Settings → Audio.',
                    'quelora-comments'
                ),
            ])
            . self::paragraph([
                __(
                    'Audio comments: if you record a voice comment, we store the recording with its text.',
                    'quelora-comments'
                ),
                __(
                    'A moderator listens to every audio comment before it is published, then everyone can play it.',
                    'quelora-comments'
                ),
                __('Deleting the comment deletes the recording.', 'quelora-comments'),
            ])
            . self::note([
                __(
                    'Keep the next paragraph only if transcription is on in Quelora → Settings → Audio.',
                    'quelora-comments'
                ),
            ])
            . self::paragraph([
                __(
                    'Your browser turns the recording into text with its own speech recognition service.',
                    'quelora-comments'
                ),
                __(
                    'That service receives your voice: it is run by your browser\'s vendor, such as Google for Chrome.',
                    'quelora-comments'
                ),
                __('This site sends it nothing.', 'quelora-comments'),
            ])
            . self::paragraph([
                __('You can ask for an export or the erasure of this data.', 'quelora-comments'),
                __('On erasure, the text of your comments is replaced by a removal notice.', 'quelora-comments'),
                __('Their recordings are deleted.', 'quelora-comments'),
                __('Replies to your comments stay readable.', 'quelora-comments'),
                __('The rest of your activity is deleted and your comment profile is anonymized.', 'quelora-comments'),
                __(
                    'If you are banned from commenting, the anonymized profile stays linked to your account.',
                    'quelora-comments'
                ),
                __('This keeps the ban in force.', 'quelora-comments'),
            ])
            . self::paragraph([
                __(
                    'We count the comment pages each IP address reads, to stop automated copying of the comments.',
                    'quelora-comments'
                ),
                __(
                    'These counts are kept for 24 hours and are then deleted; they are not linked to your profile.',
                    'quelora-comments'
                ),
            ])
            . self::service([
                __('Avatars: the picture shown with your comments is the avatar of your account.', 'quelora-comments'),
                __(
                    'Browsers may load it from Gravatar, whose address for it holds a hash of your email address.',
                    'quelora-comments'
                ),
            ], ['https://automattic.com/privacy/'])
            . self::note([
                __('Keep the next paragraph only if this site is connected to Quelora Cloud.', 'quelora-comments'),
            ])
            . self::service([
                __(
                    'Quelora Cloud: this site keeps its comments and community data in Quelora Cloud.',
                    'quelora-comments'
                ),
                __(
                    'Your browser sends your comments and other actions there directly, with your IP address.',
                    'quelora-comments'
                ),
                __(
                    'This site sends it the profile of every account on this site, whether or not it comments.',
                    'quelora-comments'
                ),
                __(
                    'A profile holds the account\'s identifier, name, email address, avatar and language.',
                    'quelora-comments'
                ),
                __('It also sends the title, excerpt and address of each post.', 'quelora-comments'),
                __('Quelora Cloud checks new comments and sends the notification emails.', 'quelora-comments'),
                __('Your export and erasure requests are passed on to Quelora Cloud.', 'quelora-comments'),
                __(
                    'The captcha, moderation, translation and GIF services below then work through Quelora Cloud.',
                    'quelora-comments'
                ),
            ], [CloudLegal::PRIVACY_URL])
            . self::service([
                __(
                    'Spam checks: if this site uses the Akismet plugin, new comments go to Akismet.',
                    'quelora-comments'
                ),
                __('Akismet receives the text, your display name and your IP address.', 'quelora-comments'),
                __('It also receives your browser\'s user agent and the page address.', 'quelora-comments'),
            ], ['https://automattic.com/privacy/'])
            . self::service([
                __('Captcha: your browser may load Cloudflare Turnstile or Google reCAPTCHA.', 'quelora-comments'),
                __('When you comment, your captcha answer and IP address go to that service.', 'quelora-comments'),
                // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- A link in text, not an asset.
            ], ['https://www.cloudflare.com/privacypolicy/', 'https://policies.google.com/privacy'])
            . self::service([
                __('Toxicity scoring: when it is on, new and edited comments are scored.', 'quelora-comments'),
                __(
                    'Their text goes to Google\'s Perspective API or to this site\'s Detoxifi service.',
                    'quelora-comments'
                ),
            ], ['https://policies.google.com/privacy'])
            . self::service([
                __('AI moderation: when it is on, new and edited comments are checked.', 'quelora-comments'),
                __(
                    'Their text goes to the AI provider this site set up in Settings → Connectors.',
                    'quelora-comments'
                ),
            ], [])
            . self::note([
                __('Name the language model service this site uses and link its privacy policy.', 'quelora-comments'),
            ])
            . self::service([
                __(
                    'Translation: a comment someone asks to translate goes to Google Cloud Translation.',
                    'quelora-comments'
                ),
                __(
                    'Language detection: on posts with automatic translation, new comments are checked.',
                    'quelora-comments'
                ),
                __('Their text goes to Detect Language or Google Cloud Translation.', 'quelora-comments'),
            ], ['https://policies.google.com/privacy', 'https://detectlanguage.com/privacy_policy'])
            . self::service([
                __('GIFs: when they are on, what you type in the GIF search goes to Giphy.', 'quelora-comments'),
                __('Your browser loads the GIF images from Giphy\'s servers.', 'quelora-comments'),
            ], ['https://giphy.com/privacy'])
            . self::note([
                __('Keep only the services turned on in Quelora → Settings → Embeds and code.', 'quelora-comments'),
            ])
            . self::service([
                __(
                    'Comments may embed videos and tracks from YouTube, Vimeo, Spotify, SoundCloud or TikTok.',
                    'quelora-comments'
                ),
                __('Nothing is loaded from these services until you click to load it.', 'quelora-comments'),
                __(
                    'Your browser then loads the service\'s player, which receives your IP address and browser data.',
                    'quelora-comments'
                ),
                __(
                    'The service may set cookies and record what you play under its own privacy policy.',
                    'quelora-comments'
                ),
                __(
                    'YouTube videos load in privacy-enhanced mode and Vimeo videos with Do Not Track.',
                    'quelora-comments'
                ),
            ], [
                'https://policies.google.com/privacy',
                'https://vimeo.com/privacy',
                'https://www.spotify.com/legal/privacy-policy/',
                'https://soundcloud.com/pages/privacy',
                'https://www.tiktok.com/legal/page/row/privacy-policy/en',
            ]);
    }

    /**
     * A note for the administrator, not part of the suggested text.
     *
     * @param list<string> $sentences
     */
    private static function note(array $sentences): string
    {
        return '<p class="privacy-policy-tutorial">' . esc_html(implode(' ', $sentences)) . '</p>';
    }

    /**
     * @param list<string> $sentences
     */
    private static function paragraph(array $sentences): string
    {
        return '<p>' . esc_html(implode(' ', $sentences)) . '</p>';
    }

    /**
     * A paragraph about an outside service, followed by the addresses of the services' privacy policies.
     *
     * @param list<string> $sentences
     * @param list<string> $urls
     */
    private static function service(array $sentences, array $urls): string
    {
        if ([] === $urls) {
            return self::paragraph($sentences);
        }
        $links = implode(', ', array_map(
            static fn (string $url): string => '<a href="' . esc_url($url) . '">' . esc_html($url) . '</a>',
            $urls
        ));

        return '<p>' . esc_html(implode(' ', $sentences)) . ' ' . sprintf(
            /* translators: %s: addresses of the services' privacy policies, separated by commas. */
            esc_html__('Privacy policies: %s.', 'quelora-comments'),
            $links
        ) . '</p>';
    }
}
