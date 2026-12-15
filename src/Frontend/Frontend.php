<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Frontend;

use Quelora\Comments\Blocks\SiteBlocks;
use Quelora\Comments\Domain\Identity\TokenMintEndpoint;

/**
 * The front-end hooks: the anchors (on the post, with its latest comments, and on listings) and the replaced comments
 * area, the inline configuration and loader, the logged-in hint cookie, the unsubscribe page of notification e-mails,
 * the WordPress blocks and the site verification file and meta tag (decision D156). Plugin builds it and calls
 * register().
 */
final class Frontend
{
    /**
     * Late, so the replacement template wins over a theme's or another plugin's on posts that show Quelora.
     */
    private const COMMENTS_TEMPLATE_PRIORITY = 99;

    /**
     * After wpautop (10) and shortcodes (11), as the original plugin did, so the anchor is not wrapped in a paragraph.
     * The same for excerpts, which wpautop wraps at 10 too.
     */
    private const CONTENT_PRIORITY = 20;

    /**
     * @param AnchorPlacement  $anchors     The anchor and the comments area.
     * @param WidgetLoader     $loader      The inline configuration and loader.
     * @param LoginHint        $hint        The logged-in hint cookie.
     * @param EmailUnsubscribe $unsubscribe The unsubscribe link of notification e-mails.
     * @param SiteBlocks|null  $blocks      The WordPress blocks; null where they are not registered.
     * @param SiteVerificationProof|null $proof The site verification file and meta tag; null where they are not
     *                                         registered.
     */
    public function __construct(
        private AnchorPlacement $anchors,
        private WidgetLoader $loader,
        private LoginHint $hint,
        private EmailUnsubscribe $unsubscribe,
        private ?SiteBlocks $blocks = null,
        private ?SiteVerificationProof $proof = null
    ) {
    }

    /**
     * Registers the hooks. The hint follows every login and logout, not only on pages that show Quelora.
     */
    public function register(): void
    {
        add_filter('the_content', [$this->anchors, 'onContent'], self::CONTENT_PRIORITY);
        add_filter('the_excerpt', [$this->anchors, 'onExcerpt'], self::CONTENT_PRIORITY);
        add_filter('render_block_core/post-excerpt', [$this->anchors, 'onExcerptBlock'], 10, 3);
        add_filter('comments_template', [$this->anchors, 'onCommentsTemplate'], self::COMMENTS_TEMPLATE_PRIORITY);
        add_action(AnchorPlacement::COMMENTS_AREA_ACTION, [$this->anchors, 'renderCommentsArea']);
        add_filter('render_block_core/comments', [$this->anchors, 'onCommentsBlock'], 10, 3);
        add_filter('render_block_core/post-comments-form', [$this->anchors, 'onCommentsFormBlock'], 10, 3);
        add_action('wp_enqueue_scripts', [$this->anchors, 'onEnqueueScripts']);
        add_action('wp_footer', [$this->loader, 'onFooter']);

        add_action('set_logged_in_cookie', [$this->hint, 'onLoggedInCookie'], 10, 6);
        add_action('clear_auth_cookie', [$this->hint, 'onClearAuthCookie']);
        add_action('template_redirect', [$this->hint, 'onFrontEndRequest']);
        // The mint request too: a page served from a per-user cache skips template_redirect, and the loader reuses a
        // session only while the hint matches the login (D143).
        add_action('wp_ajax_' . TokenMintEndpoint::ACTION, [$this->hint, 'onFrontEndRequest'], 1);
        // First, before canonical redirects: the page answers the link and ends the request.
        add_action('template_redirect', [$this->unsubscribe, 'onRequest'], 1);
        $this->blocks?->register();
        if (null !== $this->proof) {
            // First on parse_request: the file's request is answered before any other plugin acts on it.
            add_action('parse_request', [$this->proof, 'onParseRequest'], 0);
            add_action('wp_head', [$this->proof, 'onHead'], 1);
        }
    }
}
