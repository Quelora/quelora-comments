<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_REST_Response;

/**
 * WordPress's Disallowed Comment Keys (Settings → Discussion, decision D82) through the public API: new comments,
 * replies and edits whose text, author name, account e-mail, client address or user agent matches a line of the
 * list are refused with the original 500 and the content rejection message, by WordPress's own check and its
 * matching rules (a case-insensitive substring, accents as written). Moderators and the post's author skip the list,
 * as in WordPress. The check runs after the banned words and before Akismet.
 */
final class DisallowedKeysTest extends CommentsTestCase
{
    private const BLOCKED = ['message' => 'Your comment has been blocked due to inappropriate content.'];

    private const USER_AGENT = 'Synthetic Browser/1.0';

    /** @var list<list<string>> What `wp_check_comment_disallowed_list` was called with, in order. */
    private array $checks = [];

    /** @var list<string> The hosts of the outgoing requests, in order. */
    private array $hosts = [];

    public function set_up(): void
    {
        parent::set_up();
        add_action('wp_check_comment_disallowed_list', [$this, 'recordCheck'], 10, 6);
        add_filter('pre_http_request', [$this, 'answerAkismet'], 10, 3);
    }

    /**
     * The `wp_check_comment_disallowed_list` action: records the fields WordPress checks.
     */
    public function recordCheck(
        string $author,
        string $email,
        string $url,
        string $text,
        string $ip,
        string $userAgent
    ): void {
        $this->checks[] = [$author, $email, $url, $text, $ip, $userAgent];
    }

    /**
     * The `pre_http_request` filter: records every request and answers Akismet's with "not spam". Requests to other
     * hosts are left to the bootstrap, which fails them.
     *
     * @param false|array<string, mixed>|\WP_Error $preempt
     * @param array<string, mixed>                $args
     * @return false|array<string, mixed>|\WP_Error
     */
    public function answerAkismet(mixed $preempt, array $args, string $url): mixed
    {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        $this->hosts[] = $host;
        if ('rest.akismet.com' !== $host) {
            return $preempt;
        }

        return [
            'headers' => ['content-type' => 'text/plain; charset=utf-8'],
            'body' => 'false',
            'response' => ['code' => 200, 'message' => 'OK'],
            'cookies' => [],
            'filename' => null,
        ];
    }

    public function test_a_listed_word_in_the_text_refuses_a_comment(): void
    {
        update_option('disallowed_keys', "first line\nwatches\n");
        $posts = $this->postComments();

        $response = $this->create('Buy cheap watches now');

        $this->assertSame(500, $response->get_status());
        $this->assertSame(self::BLOCKED, $this->body($response));
        $this->assertSame($posts, $this->postComments());
        $this->assertSame(0, $this->commentsWith('Buy cheap watches now'));
        $user = get_userdata($this->user1['userId']);
        $this->assertNotFalse($user);
        $this->assertSame(
            [['Fixture User', $user->user_email, '', 'Buy cheap watches now', self::IP, self::USER_AGENT]],
            $this->checks,
            'WordPress checks what it checks for a logged-in commenter; Quelora comments carry no URL.'
        );
    }

    public function test_wordpress_matching_rules_apply(): void
    {
        // A line is a case-insensitive substring, unlike the plugin's banned words (whole words).
        update_option('disallowed_keys', "  SPAM  \n");
        $this->assertSame(self::BLOCKED, $this->body($this->create('An antispammy remark')));

        // Accents are matched as written, and blank lines and "0" are skipped, as WordPress does.
        update_option('disallowed_keys', "cafe\n\n0\n");
        $this->assertSame(201, $this->create('Un café con 10 amigos')->get_status());
    }

    public function test_a_listed_word_in_the_author_name_refuses_a_comment(): void
    {
        update_option('disallowed_keys', 'Mallory');
        $this->nameProfile('Mallory');

        $response = $this->create('A perfectly friendly text');

        $this->assertSame(500, $response->get_status());
        $this->assertSame(self::BLOCKED, $this->body($response));
        $this->assertSame('Mallory', $this->checks[0][0]);
    }

    public function test_a_first_comment_names_its_author_from_the_wordpress_account(): void
    {
        update_option('disallowed_keys', 'Mallory');
        $userId = self::factory()->user->create(['first_name' => 'Mallory']);
        $token = $this->mint($userId);
        wp_set_current_user(0);

        $response = $this->create('A perfectly friendly text', $token);

        $this->assertSame(500, $response->get_status());
        $this->assertSame(0, (int) $this->db()->get_var($this->db()->prepare(
            'SELECT COUNT(*) FROM %i WHERE wp_user_id = %d',
            $this->table(TableRegistry::PROFILES),
            $userId
        )), 'A refused first comment creates no profile.');
    }

    public function test_the_account_email_and_the_client_address_are_checked(): void
    {
        $this->assertNotFalse($this->db()->update(
            $this->db()->users,
            ['user_email' => 'writer@blocked.example'],
            ['ID' => $this->user1['userId']]
        ));
        clean_user_cache($this->user1['userId']);
        update_option('disallowed_keys', 'blocked.example');
        $this->assertSame(self::BLOCKED, $this->body($this->create('A perfectly friendly text')));

        update_option('disallowed_keys', self::IP);
        $this->assertSame(self::BLOCKED, $this->body($this->create('A perfectly friendly text')));
    }

    public function test_an_empty_list_refuses_nothing(): void
    {
        update_option('disallowed_keys', '');
        $this->assertSame(201, $this->create('Buy cheap watches now')->get_status());

        update_option('disallowed_keys', "\n   \n");
        $this->assertSame(201, $this->create('Buy cheap watches again')->get_status());
    }

    public function test_a_listed_word_refuses_a_reply(): void
    {
        update_option('disallowed_keys', 'watches');

        $response = $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['COMMENT_ID'] . '/reply',
            ['Authorization' => 'Bearer ' . $this->user1['token'], 'User-Agent' => self::USER_AGENT],
            ['text' => 'Buy cheap watches now']
        );

        $this->assertSame(500, $response->get_status());
        $this->assertSame(self::BLOCKED, $this->body($response));
        $this->assertSame(0, $this->commentsWith('Buy cheap watches now'));
    }

    public function test_a_listed_word_refuses_an_edit(): void
    {
        update_option('disallowed_keys', 'watches');
        $this->fresh('COMMENT_ID');

        $refused = $this->edit('Buy cheap watches now');

        $this->assertSame(500, $refused->get_status());
        $this->assertSame(self::BLOCKED, $this->body($refused));
        $this->assertSame(
            'Contract fixture comment (edited)',
            $this->db()->get_var($this->db()->prepare(
                'SELECT text FROM %i WHERE _id = %s',
                $this->table(TableRegistry::COMMENTS),
                $this->vars['COMMENT_ID']
            ))
        );
        $this->assertSame(['Fixture User', self::IP, self::USER_AGENT], [
            $this->checks[0][0],
            $this->checks[0][4],
            $this->checks[0][5],
        ], 'The editor is the author, from where the edit comes.');

        $this->assertSame(200, $this->edit('A friendly correction')->get_status());
    }

    public function test_moderators_and_the_post_author_skip_the_list(): void
    {
        update_option('disallowed_keys', 'watches');
        $user = get_userdata($this->user1['userId']);
        $this->assertNotFalse($user);

        $user->set_role('editor');
        $this->assertSame(201, $this->create('Buy cheap watches now')->get_status());

        $user->set_role('subscriber');
        $this->assertSame(500, $this->create('Buy cheap watches now')->get_status());

        $this->assertNotNull($this->post->wpPostId);
        wp_update_post(['ID' => $this->post->wpPostId, 'post_author' => $this->user1['userId']]);
        $this->assertSame(201, $this->create('Buy cheap watches now')->get_status());
        $this->assertCount(1, $this->checks, 'WordPress does not check the author and the admins.');
    }

    public function test_banned_words_refuse_first_and_akismet_comes_after(): void
    {
        (new SitePostConfigStore(new WordPressOptionStore()))->save(['moderation' => ['banned_words' => ['oferta']]]);
        $this->newRequest();
        update_option('wordpress_api_key', 'test-akismet-key');
        update_option('disallowed_keys', "oferta\nwatches");

        $this->assertSame(self::BLOCKED, $this->body($this->create('Una oferta increíble')));
        $this->assertSame([], $this->checks, 'The banned words refuse before WordPress is asked.');

        $this->assertSame(self::BLOCKED, $this->body($this->create('Buy cheap watches now')));
        $this->assertCount(1, $this->checks);
        $this->assertSame([], $this->hosts, 'A listed text never reaches Akismet.');

        $this->assertSame(201, $this->create('A perfectly friendly text')->get_status());
        $this->assertSame(['rest.akismet.com'], $this->hosts);
    }

    public function test_a_listed_edit_is_refused_before_the_edit_rules(): void
    {
        update_option('disallowed_keys', 'watches');
        $this->configurePost('{"editing":{"allow_edits":false}}');

        $this->assertSame(self::BLOCKED, $this->body($this->edit('Buy cheap watches now')));
        $this->assertSame(
            ['message' => 'Editing comments is not allowed for this post.'],
            $this->body($this->edit('A friendly correction'))
        );
    }

    /**
     * Names user 1's profile (given name only), the name their comments show.
     */
    private function nameProfile(string $given): void
    {
        $this->assertNotFalse($this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['given_name' => $given, 'family_name' => null],
            ['_id' => $this->user1['profile']->id]
        ));
    }

    /**
     * The stored comments with a text.
     */
    private function commentsWith(string $text): int
    {
        return (int) $this->db()->get_var($this->db()->prepare(
            'SELECT COUNT(*) FROM %i WHERE text = %s',
            $this->table(TableRegistry::COMMENTS),
            $text
        ));
    }

    /**
     * Creates a comment on the scenario's post, as user 1 unless another token is given.
     */
    private function create(string $text, ?string $token = null): WP_REST_Response
    {
        return $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment',
            ['Authorization' => 'Bearer ' . ($token ?? $this->user1['token']), 'User-Agent' => self::USER_AGENT],
            ['text' => $text]
        );
    }

    /**
     * Edits the scenario's COMMENT_ID as its author, user 1.
     */
    private function edit(string $text): WP_REST_Response
    {
        return $this->dispatch(
            'PATCH',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['COMMENT_ID'] . '/edit',
            ['Authorization' => 'Bearer ' . $this->user1['token'], 'User-Agent' => self::USER_AGENT],
            ['text' => $text]
        );
    }
}
