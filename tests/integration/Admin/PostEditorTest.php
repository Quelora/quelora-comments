<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Admin;

use Quelora\Comments\Admin\App\AdminBootstrap;
use Quelora\Comments\Admin\App\BuildAsset;
use Quelora\Comments\Admin\Editor\PostEditor;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Infrastructure\Database\Repository\Counters;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\SystemClock;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\SetupState;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_Post;
use WP_Screen;
use WP_UnitTestCase;

/**
 * A post's comment settings in the post editors (specs/admin-ui-porting.md §4.7, T20; decisions D40, D47, D58): which
 * script each editor gets, for whom and for which posts, and what the scripts read at start.
 */
final class PostEditorTest extends WP_UnitTestCase
{
    private string $pluginDir = '';

    public function set_up(): void
    {
        parent::set_up();
        require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
        require_once ABSPATH . 'wp-admin/includes/screen.php';
        require_once ABSPATH . 'wp-admin/includes/template.php';
        $GLOBALS['wp_scripts'] = null;
        $GLOBALS['wp_meta_boxes'] = [];
        $this->pluginDir = sys_get_temp_dir() . '/quelora-editor-' . wp_generate_password(8, false) . '/';
        mkdir($this->pluginDir . 'build', 0777, true);
        foreach (['editor-panel', 'editor-metabox'] as $entry) {
            file_put_contents(
                $this->pluginDir . 'build/' . $entry . '.asset.php',
                "<?php return array('dependencies' => array('react-jsx-runtime', 'wp-element'), 'version' => 'v1');"
            );
        }
    }

    public function tear_down(): void
    {
        foreach (glob($this->pluginDir . 'build/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->pluginDir . 'build');
        rmdir($this->pluginDir);
        $GLOBALS['wp_scripts'] = null;
        $GLOBALS['wp_meta_boxes'] = [];
        $GLOBALS['post'] = null;
        $GLOBALS['current_screen'] = null;
        parent::tear_down();
    }

    public function test_the_block_editor_gets_the_panel_with_the_posts_effective_settings(): void
    {
        $author = self::factory()->user->create(['role' => 'author']);
        wp_set_current_user($author);
        $post = $this->edit(['post_status' => 'draft', 'post_author' => $author], true);

        $this->editor()->enqueueBlockEditor();

        $script = wp_scripts()->query(PostEditor::PANEL_HANDLE);
        $this->assertNotFalse($script);
        $this->assertSame('https://example.test/plugin/build/editor-panel.js', $script->src);
        $this->assertSame(['react-jsx-runtime', 'wp-element', 'wp-i18n'], $script->deps);
        $this->assertSame('quelora-comments', $script->textdomain);
        $data = $this->bootstrapOf(PostEditor::PANEL_HANDLE);
        $this->assertSame($post->ID, $data['post']['id']);
        $this->assertSame(EntityId::fromPostId($post->ID), $data['post']['entity']);
        $this->assertSame(200, $data['post']['config']['limits']['comment_text'], 'The site defaults, for a draft.');
        $this->assertFalse($data['post']['stored'], 'A draft has no Quelora post until its settings are saved.');
        $this->assertSame(1, wp_verify_nonce($data['nonce'], 'wp_rest'));
        $this->assertFalse(wp_script_is(PostEditor::METABOX_HANDLE, 'enqueued'));
    }

    public function test_the_panel_shows_the_posts_own_settings(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $post = $this->edit(['post_status' => 'publish'], true);
        $stored = $this->posts()->findByEntity(EntityId::fromPostId($post->ID));
        $this->assertNotNull($stored, 'Publishing created the Quelora post (decision D73).');
        $this->posts()->updateFromForm($stored->id, ['limits' => ['comment_text' => 640]], []);

        $this->editor()->enqueueBlockEditor();

        $data = $this->bootstrapOf(PostEditor::PANEL_HANDLE)['post'];
        $this->assertTrue($data['stored']);
        $this->assertSame(640, $data['config']['limits']['comment_text']);
    }

    public function test_nothing_for_users_who_may_not_edit_the_post(): void
    {
        $other = self::factory()->user->create(['role' => 'author']);
        wp_set_current_user(self::factory()->user->create(['role' => 'contributor']));
        $post = $this->edit(['post_status' => 'draft', 'post_author' => $other], true);

        $this->editor()->enqueueBlockEditor();
        $this->editor()->addMetaBox($post->post_type, $post);

        $this->assertFalse(wp_script_is(PostEditor::PANEL_HANDLE, 'enqueued'));
        $this->assertEmpty($GLOBALS['wp_meta_boxes']);
    }

    public function test_nothing_for_post_types_without_comments(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        register_post_type('quelora_note', ['public' => true, 'show_in_rest' => true]);
        $post = $this->edit(['post_type' => 'quelora_note'], true);

        $this->editor()->enqueueBlockEditor();
        $this->editor()->addMetaBox('quelora_note', $post);

        $this->assertFalse(wp_script_is(PostEditor::PANEL_HANDLE, 'enqueued'));
        $this->assertEmpty($GLOBALS['wp_meta_boxes']);
        unregister_post_type('quelora_note');
    }

    public function test_nothing_in_the_site_editor(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->edit([], true);
        set_current_screen('site-editor');

        $this->editor()->enqueueBlockEditor();

        $this->assertFalse(wp_script_is(PostEditor::PANEL_HANDLE, 'enqueued'));
    }

    public function test_the_classic_editor_gets_the_meta_box(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $post = $this->edit(['post_type' => 'page'], false);

        $this->editor()->addMetaBox('page', $post);
        $this->editor()->enqueueClassicEditor('post.php');
        $this->editor()->enqueueBlockEditor();

        $box = $GLOBALS['wp_meta_boxes']['page']['side']['default'][PostEditor::METABOX_ID] ?? null;
        $this->assertIsArray($box);
        $this->assertSame('Comments', $box['title'], 'Never the plugin\'s name (task 3.15).');
        $this->assertTrue($box['args']['__back_compat_meta_box'], 'The block editor has the panel instead.');
        $this->assertTrue(wp_script_is(PostEditor::METABOX_HANDLE, 'enqueued'));
        $data = $this->bootstrapOf(PostEditor::METABOX_HANDLE);
        $this->assertSame(EntityId::fromPostId($post->ID), $data['post']['entity']);
        ob_start();
        $this->editor()->renderMetaBox();
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('class="button quelora-comments-open"', $html);
        $this->assertStringContainsString('class="quelora-comments-active"', $html);
        $this->assertStringContainsString(
            '<input type="checkbox" class="quelora-comments-active"> Show comments</label>',
            $html
        );
    }

    public function test_the_classic_editor_gets_nothing_on_other_screens_or_in_the_block_editor(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->edit([], true);

        $this->editor()->enqueueClassicEditor('post.php');
        $this->editor()->enqueueClassicEditor('edit.php');

        $this->assertFalse(wp_script_is(PostEditor::METABOX_HANDLE, 'enqueued'));
    }

    public function test_nothing_without_a_build(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $post = $this->edit([], true);
        unlink($this->pluginDir . 'build/editor-panel.asset.php');

        $this->editor()->enqueueBlockEditor();

        $this->assertFalse(wp_script_is(PostEditor::PANEL_HANDLE, 'enqueued'));
    }

    /**
     * A post opened in the editor: the global post and the edit screen of its type.
     *
     * @param array<string, mixed> $args
     */
    private function edit(array $args, bool $blockEditor): WP_Post
    {
        $post = get_post(self::factory()->post->create($args));
        $this->assertInstanceOf(WP_Post::class, $post);
        $GLOBALS['post'] = $post;
        $screen = WP_Screen::get($post->post_type);
        $screen->is_block_editor($blockEditor);
        $screen->set_current_screen();

        return $post;
    }

    /**
     * The bootstrap object printed before a script.
     *
     * @return array<string, mixed>
     */
    private function bootstrapOf(string $handle): array
    {
        $inline = implode("\n", (array) wp_scripts()->get_data($handle, 'before'));
        $this->assertSame(1, preg_match('/window\.QueloraCommentsAdmin = (\{.*\});/', $inline, $match));
        $data = json_decode($match[1], true);
        $this->assertIsArray($data);

        return $data;
    }

    private function posts(): PostRepository
    {
        global $wpdb;
        $tables = new TableRegistry($wpdb->prefix);

        return new PostRepository($wpdb, $tables, new Counters($wpdb, $tables), new SystemClock());
    }

    private function editor(): PostEditor
    {
        $options = new WordPressOptionStore();

        return new PostEditor(
            new BuildAsset($this->pluginDir, 'https://example.test/plugin/'),
            new AdminBootstrap('1.2.3', new SetupState($options)),
            EnabledPostTypes::ofSite($options),
            $this->posts(),
            new SitePostConfigStore($options)
        );
    }
}
