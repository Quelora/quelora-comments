<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Frontend;

/**
 * Adds, at the end of a page that shows Quelora, the inline configuration and the plugin's loader
 * (specs/widget-integration.md §5.3): a post that shows Quelora, or a listing that printed at least one post's anchor
 * (decision D37). The widget itself is not enqueued: the loader adds it when the visitor approaches an anchor, opens
 * a Quelora link or interacts with the page, so a page view costs no widget bytes until then (decision D42). The
 * loader also delivers the session token (decision D3, §7.2).
 *
 * The loader is a script file enqueued in the footer (handle `quelora-comments-loader`, a classic script, not a
 * module), with the configuration as its inline `before` script, so WordPress prints both, a site's Content Security
 * Policy can add its nonce to the inline part (`wp_inline_script_attributes`), browsers cache the file, and site
 * owners and optimisation plugins manage it by its handle. It must not be combined with other scripts or delayed
 * until an interaction (§7.4): `quelora-comments-loader-js` and `quelora-comments-loader-js-before` are the ids to
 * exclude from such options. The loader then loads the plugin's own local widget files itself, when they are needed.
 */
final class WidgetLoader
{
    /** The loader's handle. */
    public const HANDLE = 'quelora-comments-loader';

    /**
     * The loader's source, shipped next to this class.
     */
    private const LOADER_FILE = __DIR__ . '/loader.js';

    /**
     * @param ActivePage      $page       Which post shows Quelora.
     * @param PageConfig      $config     The inline configuration.
     * @param AnchorPlacement $anchors    The anchors printed on the page.
     * @param string          $pluginFile The plugin's main file, for the loader's URL.
     * @param string          $version    The loader's version (`?ver=`): the plugin's.
     */
    public function __construct(
        private ActivePage $page,
        private PageConfig $config,
        private AnchorPlacement $anchors,
        private string $pluginFile,
        private string $version
    ) {
    }

    /**
     * `wp_footer` (before WordPress prints the footer scripts): enqueues the loader with the configuration on a page
     * that shows Quelora. The footer follows the content, so the anchors of a listing are known by then.
     */
    public function onFooter(): void
    {
        if (null === $this->page->post() && !$this->anchors->placedAny()) {
            return;
        }
        if (!is_readable(self::LOADER_FILE)) {
            return;
        }
        wp_enqueue_script(
            self::HANDLE,
            plugins_url('src/Frontend/loader.js', $this->pluginFile),
            [],
            $this->version,
            ['in_footer' => true]
        );
        wp_add_inline_script(self::HANDLE, $this->config->script(), 'before');
    }
}
