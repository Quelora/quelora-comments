<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Posts;

use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_REST_Request;

/**
 * A post's comment settings from the form to the widget (decisions D19, D55, D71): P3 stores the post's overrides,
 * P2 shows the effective configuration, and the widget's stats route answers it for the post.
 */
final class PostFormRoundTripTest extends PostRoutesTestCase
{
    public function test_a_saved_override_reaches_the_widgets_configuration_of_the_post(): void
    {
        $author = $this->logIn('author');
        [, $entity] = $this->publishedPost($author);
        [, $neighbour] = $this->publishedPost($author);
        $form = $this->load($entity)['config'];
        $form['interaction']['allow_likes'] = false;
        $form['limits']['comment_text'] = 500;
        $form['comment_status'] = 'closed';

        $saved = $this->call('PUT', '/client/upsert-post', ['cid' => 'local', 'entity' => $entity, 'config' => $form]);

        $this->assertSame(200, $saved->get_status());
        wp_set_current_user(0);
        $widget = $this->widgetConfigs([$entity, $neighbour]);
        $this->assertFalse($widget[$entity]['interaction']['allow_likes']);
        $this->assertSame(500, $widget[$entity]['limits']['comment_text']);
        $this->assertSame('closed', $widget[$entity]['comment_status']);
        $this->assertTrue($widget[$neighbour]['interaction']['allow_likes'], 'Other posts keep the site defaults.');
        $this->assertSame(200, $widget[$neighbour]['limits']['comment_text']);
    }

    public function test_fields_the_post_does_not_override_follow_later_site_defaults(): void
    {
        $this->logIn('administrator');
        [, $entity] = $this->publishedPost(get_current_user_id());
        $form = $this->load($entity)['config'];
        $form['limits']['comment_text'] = 500;
        $this->call('PUT', '/client/upsert-post', ['cid' => 'local', 'entity' => $entity, 'config' => $form]);

        (new SitePostConfigStore(new WordPressOptionStore()))->save([
            'limits' => ['comment_text' => 300, 'reply_text' => 400],
        ]);

        $config = $this->load($entity)['config'];
        $this->assertSame(500, $config['limits']['comment_text'], 'The override stays.');
        $this->assertSame(400, $config['limits']['reply_text'], 'The site default reaches the post.');
    }

    public function test_setting_a_field_back_to_the_sites_value_follows_the_site_again(): void
    {
        $this->logIn('administrator');
        [, $entity] = $this->publishedPost(get_current_user_id());
        $form = $this->load($entity)['config'];
        $form['editing']['edit_time_limit'] = 60;
        $this->call('PUT', '/client/upsert-post', ['cid' => 'local', 'entity' => $entity, 'config' => $form]);
        $form['editing']['edit_time_limit'] = 5;

        $this->call('PUT', '/client/upsert-post', ['cid' => 'local', 'entity' => $entity, 'config' => $form]);

        $post = $this->posts()->findByEntity($entity);
        $this->assertNotNull($post);
        $this->assertSame([], $post->config);
    }

    public function test_the_form_shows_the_wordpress_posts_content_and_counters(): void
    {
        $this->logIn('administrator');
        [$postId, $entity] = $this->publishedPost(get_current_user_id());

        $detail = $this->load($entity);

        $this->assertSame($entity, $detail['entity']);
        $this->assertSame('A post with comments', $detail['title']);
        $this->assertSame(get_permalink($postId), $detail['link']);
        $this->assertSame(['likesCount' => 0, 'sharesCount' => 0, 'commentsCount' => 0], $detail['stats']);
        $this->assertSame('local', $detail['cid']);
    }

    /**
     * P2's `data` for the entity, as the browser receives it.
     *
     * @return array<string, mixed>
     */
    private function load(string $entity): array
    {
        $response = $this->call('GET', '/client/post/local/' . $entity . '/');
        $this->assertSame(200, $response->get_status());

        return $this->body($response)['data'];
    }

    /**
     * The `config` the widget receives for each entity from `GET /posts/stats`, as an anonymous visitor.
     *
     * @param list<string> $entities
     * @return array<string, array<string, mixed>>
     */
    private function widgetConfigs(array $entities): array
    {
        $request = new WP_REST_Request('GET', '/quelora/v1/posts/stats');
        $request->set_header('X-Client-Id', ClientId::LOCAL);
        $request->set_query_params(['entities' => (string) wp_json_encode($entities)]);
        $response = rest_do_request($request);
        $this->assertSame(200, $response->get_status());

        $configs = [];
        foreach ($this->body($response)['posts'] as $item) {
            $configs[$item['entity']] = $item['config'];
        }

        return $configs;
    }
}
