<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Domain\Comments\CommentPipeline;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_REST_Response;

/**
 * The rules of the comment writes that the fixtures do not show: bans (D27), the UTF-16 length limit (D20), closed
 * posts (D30), the post's switches and banned words (D19, D22), the site's language (D13) and GIFs while they are
 * off (D132).
 */
final class CommentRulesTest extends CommentsTestCase
{
    public function test_a_banned_user_cannot_write(): void
    {
        $this->ban($this->user1['profile']->id);
        $this->fresh('COMMENT_ID');
        $posts = $this->postComments();

        foreach (['create', 'reply', 'edit', 'like', 'report'] as $case) {
            $response = $this->send('comments/' . $case);
            $this->assertSame(403, $response->status, $case);
            $this->assertEquals((object) ['message' => 'Your account has been suspended.'], $response->body, $case);
        }

        $this->assertSame($posts, $this->postComments());
        $this->assertSame('Contract fixture comment (edited)', $this->rowById($this->vars['COMMENT_ID'])['text']);
        $this->assertSame(1, $this->likesOf($this->vars['COMMENT_ID']), 'Only user 2\'s like.');
    }

    public function test_a_banned_user_may_still_delete_their_comment(): void
    {
        $this->ban($this->user1['profile']->id);
        $this->undeleted();

        $this->assertSame(200, $this->send('comments/delete')->status);
    }

    public function test_the_limit_counts_utf16_units(): void
    {
        // 198 letters and a key emoji (two UTF-16 units) are 200 units, the default limit: accepted. One letter more
        // is 201 units, though PHP counts 200 characters: refused, as the widget's counter would (decision D20).
        $atLimit = str_repeat('a', 198) . '🔑';
        $overLimit = 'a' . $atLimit;

        $accepted = $this->create($atLimit);
        $refused = $this->create($overLimit);

        $this->assertSame(201, $accepted->get_status());
        $this->assertSame($atLimit, $this->body($accepted)['comment']['text']);
        $this->assertSame(500, $refused->get_status());
        $this->assertSame(['message' => 'Text must not exceed 200 characters.'], $this->body($refused));
    }

    public function test_the_post_sets_its_own_limits(): void
    {
        $this->configurePost('{"limits":{"comment_text":10,"reply_text":5}}');

        $this->assertSame(201, $this->create(str_repeat('a', 10))->get_status());
        $this->assertSame(
            ['message' => 'Text must not exceed 10 characters.'],
            $this->body($this->create(str_repeat('a', 11)))
        );
        $reply = $this->send('comments/reply');
        $this->assertEquals((object) ['message' => 'Text must not exceed 5 characters.'], $reply->body);
    }

    public function test_a_closed_post_takes_no_new_comments_or_replies(): void
    {
        // Decision D30: the original closed it in the widget only. Edits and likes go on.
        $this->configurePost('{"comment_status":"closed"}');
        $this->fresh('COMMENT_ID');

        foreach (['create', 'reply'] as $case) {
            $response = $this->send('comments/' . $case);
            $this->assertSame(403, $response->status, $case);
            $this->assertEquals((object) ['message' => 'Comments are closed for this post.'], $response->body, $case);
        }
        $this->assertSame(200, $this->send('comments/edit')->status);
        $this->assertSame(200, $this->send('comments/like')->status);
    }

    public function test_the_post_may_switch_comments_and_replies_off(): void
    {
        $this->configurePost('{"interaction":{"allow_comments":false,"allow_replies":false}}');

        $this->assertEquals(
            (object) ['message' => 'Comments are not allowed for this post.'],
            $this->send('comments/create')->body
        );
        $this->assertEquals(
            (object) ['message' => 'Replies are not allowed for this post.'],
            $this->send('comments/reply')->body
        );
    }

    public function test_a_post_that_is_not_public_takes_no_comments(): void
    {
        $this->configurePost('{"visibility":"private"}');

        $response = $this->send('comments/create');

        $this->assertSame(500, $response->status);
        $this->assertEquals((object) ['message' => 'This post is not public.'], $response->body);
    }

    public function test_banned_words_of_the_site_and_the_post_both_apply(): void
    {
        // Decision D22, with D19: the post's list adds to the site's instead of replacing it.
        (new SitePostConfigStore(new WordPressOptionStore()))->save(['moderation' => ['banned_words' => ['spam']]]);
        $this->newRequest();
        $this->configurePost('{"moderation":{"banned_words":["Oferta"]}}');
        $blocked = ['message' => 'Your comment has been blocked due to inappropriate content.'];

        $this->assertSame($blocked, $this->body($this->create('Esto es SPAM')));
        $this->assertSame($blocked, $this->body($this->create('Una ofertá increíble')));
        // Whole words only: longer words that contain a banned one pass.
        $this->assertSame(201, $this->create('Un spammer no molesta')->get_status());
        $this->assertSame(201, $this->create('Nada que ver con ofertas')->get_status());
    }

    public function test_html_is_removed_and_a_less_than_sign_kept(): void
    {
        // Decision D21: the original's tag regex cut `a < b ...` at the `<`.
        $response = $this->create('<b>Hola</b> a < b y c > d');

        $this->assertSame('Hola a < b y c > d', $this->body($response)['comment']['text']);
    }

    public function test_a_comment_carries_the_sites_language(): void
    {
        // Decision D13: the site's language, not the original's fixed `es`.
        remove_all_filters('locale');

        $this->assertSame('en', $this->body($this->create('An English site'))['comment']['language']);
    }

    public function test_a_gif_is_refused_while_gifs_are_off(): void
    {
        // Decision D132: the widget renders a GIF from any of these forms, so none is stored while GIFs are off.
        $this->fresh('COMMENT_ID');
        $refused = ['message' => CommentPipeline::GIFS_OFF];
        $forms = [
            'Mira ![GIF](giphy|abc123)',
            'Mira https://media.giphy.com/media/abc123/giphy.gif',
            'Mira https://giphy.com/gifs/funny-cat-abc123',
            'Mira https://giphy.com/stickers/abc123',
        ];

        foreach ($forms as $text) {
            $response = $this->create($text);
            $this->assertSame([403, $refused], [$response->get_status(), $this->body($response)], $text);
        }
        $reply = $this->reply('Mira ![GIF](giphy|abc123)');
        $edit = $this->edit('Mira ![GIF](giphy|abc123)');

        $this->assertSame([403, $refused], [$reply->get_status(), $this->body($reply)]);
        $this->assertSame([403, $refused], [$edit->get_status(), $this->body($edit)]);
        $this->assertSame(201, $this->create('Sin GIF')->get_status());
    }

    public function test_a_gif_needs_the_switch_and_a_key(): void
    {
        $text = 'Mira ![GIF](giphy|abc123)';

        $this->offerGifs(true, '');
        $this->assertSame(403, $this->create($text)->get_status(), 'The switch without a key.');
        $this->offerGifs(false, 'synthetic-giphy-key-0003');
        $this->assertSame(403, $this->create($text)->get_status(), 'A key without the switch.');
        $this->offerGifs(true, 'synthetic-giphy-key-0003');
        $this->assertSame(201, $this->create($text)->get_status());
        $this->fresh('COMMENT_ID');
        $this->assertSame(201, $this->reply($text)->get_status());
        $this->assertSame(200, $this->edit($text)->get_status());
    }

    public function test_a_post_with_gifs_off_refuses_them_while_the_site_offers_them(): void
    {
        $this->offerGifs(true, 'synthetic-giphy-key-0003');
        $this->configurePost('{"comments":{"allowGif":false}}');

        $response = $this->create('Mira ![GIF](giphy|abc123)');

        $this->assertSame(
            [403, ['message' => CommentPipeline::GIFS_OFF]],
            [$response->get_status(), $this->body($response)]
        );
    }

    /**
     * Sets the site's GIF switch and Giphy key.
     */
    private function offerGifs(bool $switch, string $key): void
    {
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))
            ->save(['giphy' => ['apiKey' => $key, 'searchUrl' => '', 'trendingUrl' => '']]);
        (new SitePostConfigStore(new WordPressOptionStore()))->save(['comments' => ['allowGif' => $switch]]);
        $this->newRequest();
    }

    private function reply(string $text): WP_REST_Response
    {
        return $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['COMMENT_ID'] . '/reply',
            ['Authorization' => 'Bearer ' . $this->user1['token']],
            ['text' => $text]
        );
    }

    private function edit(string $text): WP_REST_Response
    {
        return $this->dispatch(
            'PATCH',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['COMMENT_ID'] . '/edit',
            ['Authorization' => 'Bearer ' . $this->user1['token']],
            ['text' => $text]
        );
    }

    /**
     * Creates a comment as user 1 on the scenario's post.
     */
    private function create(string $text): WP_REST_Response
    {
        return $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment',
            ['Authorization' => 'Bearer ' . $this->user1['token']],
            ['text' => $text]
        );
    }
}
