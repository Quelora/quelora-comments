<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Editor;

use Quelora\Comments\Admin\App\AdminBootstrap;
use Quelora\Comments\Admin\App\BuildAsset;
use Quelora\Comments\Api\Admin\Settings\JsonObjects;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Settings\Post\EffectivePostConfig;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use WP_Post;

/**
 * A post's comment settings in the post editor (specs/admin-ui-porting.md §4.7, T20; decisions D55, D58): the block
 * editor's document panel (`build/editor-panel.js`) and, in the classic editor, a meta box (`build/editor-metabox.js`).
 * Both show whether the post shows Quelora, a summary of its comment settings and a button that opens the admin
 * app's post form in a dialog, which saves through the admin API at once.
 *
 * Only posts of the types that take comments (decision D40), and only for users who may edit the post (`edit_post`,
 * decision D47, which the admin API checks again on every request) and edit posts at all (`edit_posts`, the routes'
 * capability). The scripts get the admin app's bootstrap object with the post's entity and effective settings
 * (decision D71: the site's post defaults with the post's own settings over them).
 */
final class PostEditor
{
    /** Handle of the block editor panel's script. */
    public const PANEL_HANDLE = 'quelora-comments-editor-panel';

    /** Handle of the classic editor meta box's script. */
    public const METABOX_HANDLE = 'quelora-comments-editor-metabox';

    /** The block editor panel's entry of the build. */
    private const PANEL_ENTRY = 'editor-panel';

    /** The classic editor meta box's entry of the build. */
    private const METABOX_ENTRY = 'editor-metabox';

    /** Id of the classic editor's meta box. */
    public const METABOX_ID = 'quelora-comments';

    /**
     * @param BuildAsset          $build     The admin app's build.
     * @param AdminBootstrap      $bootstrap The data the admin app reads at start.
     * @param EnabledPostTypes    $types     Post types that take comments.
     * @param PostRepository      $posts     Quelora posts.
     * @param SitePostConfigStore $defaults  The site's post defaults.
     */
    public function __construct(
        private BuildAsset $build,
        private AdminBootstrap $bootstrap,
        private EnabledPostTypes $types,
        private PostRepository $posts,
        private SitePostConfigStore $defaults
    ) {
    }

    /**
     * Hooks the integration (admin requests only).
     */
    public function register(): void
    {
        add_action('enqueue_block_editor_assets', [$this, 'enqueueBlockEditor']);
        add_action('add_meta_boxes', [$this, 'addMetaBox'], 10, 2);
        add_action('admin_enqueue_scripts', [$this, 'enqueueClassicEditor']);
    }

    /**
     * The panel's script, in the block editor of a post (`enqueue_block_editor_assets`; the site and widget editors
     * fire it too, and are left out).
     */
    public function enqueueBlockEditor(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $post = get_post();
        if (null === $screen || 'post' !== $screen->base || !$post instanceof WP_Post || !$this->editable($post)) {
            return;
        }
        $this->enqueue(self::PANEL_HANDLE, self::PANEL_ENTRY, $post);
    }

    /**
     * The meta box's script, in the classic editor of a post (`admin_enqueue_scripts`).
     *
     * @param mixed $hook The admin page (`post.php`, `post-new.php`…).
     */
    public function enqueueClassicEditor(mixed $hook): void
    {
        if (!in_array($hook, ['post.php', 'post-new.php'], true)) {
            return;
        }
        $screen = get_current_screen();
        $post = get_post();
        if (null === $screen || $screen->is_block_editor() || !$post instanceof WP_Post || !$this->editable($post)) {
            return;
        }
        $this->enqueue(self::METABOX_HANDLE, self::METABOX_ENTRY, $post);
    }

    /**
     * Adds the classic editor's meta box (`add_meta_boxes`). The block editor has the panel instead, so the box is
     * marked as a classic-only one.
     *
     * @param mixed $postType The edited post's type.
     * @param mixed $post     The edited post.
     */
    public function addMetaBox(mixed $postType, mixed $post): void
    {
        if (
            !is_string($postType)
            || !$post instanceof WP_Post
            || !$this->editable($post)
            || !$this->build->exists(self::METABOX_ENTRY)
        ) {
            return;
        }
        add_meta_box(
            self::METABOX_ID,
            __('Comments', 'quelora-comments'),
            [$this, 'renderMetaBox'],
            $postType,
            'side',
            'default',
            ['__back_compat_meta_box' => true]
        );
    }

    /**
     * The meta box: the switch (shown by the script when the post has WordPress's "Allow comments" checkbox, which
     * it mirrors), the summary (filled by the script) and the button. Nothing here is a form field: the switch
     * changes WordPress's own checkbox, saved with the post, and the dialog saves through the admin API.
     */
    public function renderMetaBox(): void
    {
        echo '<div class="quelora-comments-metabox">';
        printf(
            '<p class="quelora-comments-toggle" hidden><label><input type="checkbox" class="quelora-comments-active"> '
            . '%s</label><br><span class="description">%s</span></p>',
            esc_html__('Show comments', 'quelora-comments'),
            esc_html__('The post’s “Allow comments” setting (Discussion box); saved with the post.', 'quelora-comments')
        );
        echo '<ul class="quelora-comments-summary"></ul>';
        printf(
            '<p><button type="button" class="button quelora-comments-open" aria-haspopup="dialog">%s</button></p>',
            esc_html__('Comment settings…', 'quelora-comments')
        );
        printf('<noscript>%s</noscript>', esc_html__('This box requires JavaScript.', 'quelora-comments'));
        echo '</div>';
    }

    /**
     * Whether the current user gets the integration for this post.
     */
    private function editable(WP_Post $post): bool
    {
        return $this->types->isEnabled($post->post_type)
            && current_user_can('edit_posts')
            && current_user_can('edit_post', $post->ID);
    }

    /**
     * Enqueues an entry of the build with the bootstrap object, the post included, before it.
     */
    private function enqueue(string $handle, string $entry, WP_Post $post): void
    {
        $asset = $this->build->asset($entry);
        if (null === $asset) {
            return;
        }
        wp_enqueue_script($handle, $this->build->url($entry . '.js'), $asset['dependencies'], $asset['version'], true);
        wp_set_script_translations($handle, 'quelora-comments', $this->build->languagesDir());
        $data = $this->bootstrap->data();
        $data['post'] = $this->post($post);
        wp_add_inline_script($handle, AdminBootstrap::script($data), 'before');
    }

    /**
     * The post as the scripts read it: its id and entity, whether it has a Quelora post (`stored`; a draft has none
     * until its settings are first saved, and the dialog then does not ask P2 for it) and its effective comment
     * settings (the site's post defaults alone while it has no Quelora post).
     *
     * @return array{id: int, entity: string, stored: bool, config: object}
     */
    private function post(WP_Post $post): array
    {
        $entity = EntityId::fromPostId($post->ID);
        try {
            $stored = $this->posts->findByEntity($entity);
        } catch (DatabaseError) {
            $stored = null;
        }

        return [
            'id' => $post->ID,
            'entity' => $entity,
            'stored' => null !== $stored && PostRecord::STATUS_ACTIVE === $stored->deletionStatus,
            'config' => JsonObjects::of(EffectivePostConfig::resolve($this->defaults->current(), $stored?->config)),
        ];
    }
}
