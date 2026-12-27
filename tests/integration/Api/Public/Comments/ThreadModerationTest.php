<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Domain\Profiles\Social\SocialAccounts;
use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Api\Admin\Moderation\ModerationTestCase;
use Quelora\Comments\Tests\Integration\Integrations\AiClient\FakeAiProvider;
use Quelora\Comments\Tests\Unit\Doubles\RecordingExtension;
use WP_REST_Response;
use WP_User;

/**
 * Moderation from the thread (plan specs/frontend-moderation.md): the routes of §6 with a moderator's member token,
 * next to the admin routes on the fixtures' scenario, so each action is checked against the admin app's effects
 * (§8); who may act (§2, §3, §7); and what each reader gets in the thread, replies and nested trees (§5).
 *
 * The moderator is a subscriber given `moderate_comments` alone, as a role editor would make one.
 */
final class ThreadModerationTest extends ModerationTestCase
{
    private RecordingExtension $recorder;

    /** @var array{userId: int, token: string, profile: ProfileRecord} */
    private array $moderator;

    public function set_up(): void
    {
        $this->extensions = new ExtensionPoints(function (string $line): void {
            $this->reports[] = $line;
        });
        $this->recorder = RecordingExtension::into($this->extensions);
        parent::set_up();
        $this->moderator = $this->user('fixturemod', 'Fixture', 'Moderator', 0);
        (new WP_User($this->moderator['userId']))->add_cap('moderate_comments');
        // A comment held for approval (task 11.3 will be the first to hold them): invisible and uncounted.
        $this->comment('PENDING_ID', $this->user2, 'A comment waiting for approval', -10 * 60000, ['visible' => false]);
        $this->updateComment('PENDING_ID', ['hidden_by' => 'pending']);
        // A pending reply under COMMENT_ID, for the replies and nested reads.
        $this->comment('PENDING_REPLY_ID', $this->user2, 'A reply waiting for approval', -9 * 60000, [
            'parent' => 'COMMENT_ID',
            'visible' => false,
        ]);
        $this->updateComment('PENDING_REPLY_ID', ['hidden_by' => 'pending']);
    }

    public function test_a_moderator_hides_and_shows_a_comment_with_the_admin_apps_effects(): void
    {
        $hidden = $this->act('COMMENT_ID_2', 'hide');
        $this->assertSame(200, $hidden->get_status());
        $this->assertSame([
            'success' => true,
            'message' => 'Comment hidden',
            'comment' => ['_id' => $this->vars['COMMENT_ID_2'], 'state' => 'hidden'],
        ], $this->body($hidden));
        $row = $this->rowById($this->vars['COMMENT_ID_2']);
        $this->assertSame(['0', 'moderator'], [(string) $row['visible'], $row['hidden_by']]);
        $this->assertSame($this->rows['COMMENT_ID_2']['updated_at'], $row['updated_at'], 'D52');
        $this->assertSame(4, $this->postComments());
        $this->assertNull($this->guestItem('COMMENT_ID_2'), 'Readers no longer see it (D70).');

        $this->assertSame(200, $this->act('COMMENT_ID_2', 'hide')->get_status(), 'Idempotent.');
        $shown = $this->act('COMMENT_ID_2', 'show');
        $this->assertSame(200, $shown->get_status());
        $this->assertSame('Comment restored', $this->body($shown)['message']);
        $this->assertSame('visible', $this->body($shown)['comment']['state']);
        $this->assertSame(5, $this->postComments());
        $this->assertNotNull($this->guestItem('COMMENT_ID_2'));

        // The admin app's events, once per change (DomainEventsHttpTest for M3/M4).
        $this->assertSame([DomainEvent::COMMENT_HIDDEN, DomainEvent::COMMENT_UNHIDDEN], $this->recorder->types());
        foreach ($this->recorder->events as $event) {
            $this->assertNull($event->actor);
            $this->assertSame($this->user2['profile']->id, $event->target?->profileId);
            $this->assertSame($this->vars['COMMENT_ID_2'], $event->commentId);
        }
    }

    public function test_a_moderator_approves_a_pending_comment(): void
    {
        $this->assertNull($this->guestItem('PENDING_ID'));

        $approved = $this->act('PENDING_ID', 'approve');

        $this->assertSame(200, $approved->get_status());
        $this->assertSame([
            'success' => true,
            'message' => 'Comment approved',
            'comment' => ['_id' => $this->vars['PENDING_ID'], 'state' => 'visible'],
        ], $this->body($approved));
        $row = $this->rowById($this->vars['PENDING_ID']);
        $this->assertSame(['1', null], [(string) $row['visible'], $row['hidden_by']]);
        $this->assertSame($this->rows['PENDING_ID']['updated_at'], $row['updated_at'], 'D52');
        $this->assertSame(6, $this->postComments());
        $this->assertSame('A comment waiting for approval', $this->guestItem('PENDING_ID')?->text);
        // Approval publishes the comment as if it had just been posted (plan specs/audio-comments.md §6.2).
        $this->assertSame([DomainEvent::COMMENT_CREATED], $this->recorder->types());

        $this->assertSame(200, $this->act('PENDING_ID', 'approve')->get_status(), 'A double click changes nothing.');
        $this->assertSame(6, $this->postComments());
        $this->assertCount(1, $this->recorder->events);
    }

    public function test_hiding_a_pending_comment_rejects_it(): void
    {
        $rejected = $this->act('PENDING_ID', 'hide');

        $this->assertSame(200, $rejected->get_status());
        $this->assertSame('hidden', $this->body($rejected)['comment']['state']);
        $row = $this->rowById($this->vars['PENDING_ID']);
        $this->assertSame(['0', 'moderator'], [(string) $row['visible'], $row['hidden_by']]);
        $this->assertSame(5, $this->postComments(), 'Never counted.');
        $this->assertSame([], $this->recorder->types(), 'It never was public.');
        $this->assertSame(200, $this->act('PENDING_ID', 'show')->get_status(), 'Shown later like any hidden one.');
        $this->assertSame(6, $this->postComments());
    }

    public function test_each_action_refuses_the_states_it_does_not_apply_to(): void
    {
        $this->assertRefused(409, 'Comment is pending approval.', $this->act('PENDING_ID', 'show'));
        $this->act('COMMENT_ID_2', 'hide');
        $this->assertRefused(409, 'Comment is not pending approval.', $this->act('COMMENT_ID_2', 'approve'));
        foreach (['hide', 'show', 'approve'] as $action) {
            $this->assertRefused(409, 'Comment deleted by its author.', $this->act('DELETE_ID', $action), $action);
        }
        $deleted = $this->rowById($this->vars['DELETE_ID']);
        // The seed's deleted row predates D77 (`hidden_by` NULL, which counts as `author`): it must stay as it was.
        $this->assertSame(['0', null], [(string) $deleted['visible'], $deleted['hidden_by']], 'D77');
        $this->assertSame('pending', $this->rowById($this->vars['PENDING_ID'])['hidden_by']);
    }

    public function test_the_admin_app_keeps_approval_apart_from_showing(): void
    {
        $path = '/client/comments/' . $this->vars['PENDING_ID'];
        $shown = $this->admin('PATCH', $path . '/unhide', ['cid' => self::CID]);
        $this->assertSame(409, $shown->get_status());
        $this->assertSame(['success' => false, 'error' => 'Comment is pending approval'], $shown->get_data());

        $hidden = $this->admin('PATCH', $path . '/hide', ['cid' => self::CID]);
        $this->assertSame(200, $hidden->get_status());
        $this->assertSame('moderator', $this->rowById($this->vars['PENDING_ID'])['hidden_by'], 'M3 rejects it.');
    }

    public function test_a_moderator_bans_the_comments_author_and_lifts_the_ban(): void
    {
        $banned = $this->author('COMMENT_ID_2', 'ban');

        $this->assertSame(200, $banned->get_status());
        $this->assertSame([
            'success' => true,
            'message' => 'User banned',
            'author' => $this->user2['profile']->author,
            'banned' => true,
        ], $this->body($banned));
        $this->assertTrue($this->isBanned($this->user2['profile']->id));
        $this->assertTrue($this->moderatorItem('COMMENT_ID_2')['moderation']['authorBanned']);
        $this->newRequest();
        $write = $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment',
            ['Authorization' => 'Bearer ' . $this->user2['token']],
            ['text' => 'Nuevo']
        );
        $this->assertSame(403, $write->get_status(), 'D27, as after M5.');
        $this->assertNotNull($this->guestItem('COMMENT_ID_2'), 'A ban hides nothing already written.');

        $lifted = $this->author('COMMENT_ID_2', 'unban');
        $this->assertSame(200, $lifted->get_status());
        $this->assertSame(['User unbanned', false], [$this->body($lifted)['message'], $this->body($lifted)['banned']]);
        $this->assertFalse($this->isBanned($this->user2['profile']->id));
    }

    public function test_a_moderator_clears_the_authors_profile_links(): void
    {
        $store = new SocialAccountStore();
        $store->save($this->user2['userId'], new SocialAccounts(['x' => 'qlspamlinks'], 'everyone'));

        $this->assertForbidden($this->author('COMMENT_ID_2', 'clearLinks', $this->user1['token']), 'a member');
        $this->assertFalse($store->read($this->user2['userId'])->isEmpty());

        $cleared = $this->author('COMMENT_ID_2', 'clearLinks');
        $this->assertSame(200, $cleared->get_status());
        $this->assertSame([
            'success' => true,
            'message' => 'Profile links cleared',
            'author' => $this->user2['profile']->author,
        ], $this->body($cleared));
        $this->assertFalse(get_user_option(SocialAccountStore::OPTION, $this->user2['userId']));
        $this->assertFalse($this->isBanned($this->user2['profile']->id), 'Clearing does not ban.');
        $this->assertSame(200, $this->author('COMMENT_ID_2', 'clearLinks')->get_status(), 'Idempotent.');
    }

    public function test_a_moderator_cannot_ban_themselves(): void
    {
        $this->comment('OWN_ID', $this->moderator, 'A moderator writes too', -5 * 60000);

        $this->assertRefused(409, 'You cannot ban yourself.', $this->author('OWN_ID', 'ban'));
        $this->assertFalse($this->isBanned($this->moderator['profile']->id));
    }

    public function test_a_member_forging_any_action_gets_403_and_nothing_changes(): void
    {
        $before = [
            $this->rowById($this->vars['COMMENT_ID_2']),
            $this->rowById($this->vars['PENDING_ID']),
            $this->postComments(),
        ];
        $member = $this->user1['token'];

        foreach (['hide', 'show', 'approve'] as $action) {
            foreach (['COMMENT_ID_2', 'PENDING_ID'] as $name) {
                $this->assertForbidden($this->act($name, $action, $member), $action . ' ' . $name);
            }
        }
        foreach (['ban', 'unban'] as $action) {
            $this->assertForbidden($this->author('COMMENT_ID_2', $action, $member), $action);
        }

        $this->assertSame($before, [
            $this->rowById($this->vars['COMMENT_ID_2']),
            $this->rowById($this->vars['PENDING_ID']),
            $this->postComments(),
        ]);
        $this->assertFalse($this->isBanned($this->user2['profile']->id));
        $this->assertSame([], $this->recorder->types());
    }

    public function test_a_guest_is_asked_for_a_token(): void
    {
        $this->assertSame(401, $this->act('COMMENT_ID_2', 'hide', null)->get_status());
        $this->assertSame(401, $this->author('COMMENT_ID_2', 'ban', null)->get_status());
        $this->assertSame('1', (string) $this->rowById($this->vars['COMMENT_ID_2'])['visible']);
    }

    public function test_with_ai_moderation_on_only_the_administrators_setting_keeps_it(): void
    {
        $this->saveModeration(false);
        if (!FakeAiProvider::available()) {
            // A WordPress without the AI Client (before 7.0): the AI moderates nothing and takes nothing from the
            // thread, whatever the setting.
            $this->assertSame(200, $this->act('COMMENT_ID_2', 'hide')->get_status());
            $this->assertTrue($this->thread($this->moderator['token'])['moderator']);

            return;
        }

        $this->assertForbidden($this->act('COMMENT_ID_2', 'hide'), 'the switch off');
        $this->assertForbidden($this->author('COMMENT_ID_2', 'ban'), 'the switch off');
        $this->assertArrayNotHasKey('moderator', $this->thread($this->moderator['token']));
        $this->assertNull($this->item($this->thread($this->moderator['token']), 'PENDING_ID'));

        $this->saveModeration(true);

        $this->assertSame(200, $this->act('COMMENT_ID_2', 'hide')->get_status());
        $this->assertTrue($this->thread($this->moderator['token'])['moderator']);
    }

    public function test_a_demoted_moderator_is_refused_at_once_and_loses_the_moderators_view(): void
    {
        $this->assertSame(200, $this->act('COMMENT_ID_2', 'hide')->get_status());
        $this->assertTrue($this->thread($this->moderator['token'])['moderator']);

        (new WP_User($this->moderator['userId']))->remove_cap('moderate_comments');

        $this->assertForbidden($this->act('COMMENT_ID_2', 'show'), 'demoted');
        $this->assertNonModeratorView($this->moderator['token']);
        $this->assertSame('0', (string) $this->rowById($this->vars['COMMENT_ID_2'])['visible']);
    }

    public function test_a_banned_moderator_is_refused_at_once_and_loses_the_moderators_view(): void
    {
        $this->ban($this->moderator['profile']->id);

        $this->assertForbidden($this->act('COMMENT_ID_2', 'hide'), 'banned');
        $this->assertForbidden($this->author('COMMENT_ID_2', 'ban'), 'banned');
        $this->assertNonModeratorView($this->moderator['token']);
    }

    public function test_guests_and_members_never_receive_hidden_or_pending_comments(): void
    {
        $this->act('COMMENT_ID_2', 'hide');

        $this->assertNonModeratorView(null);
        $this->assertNonModeratorView($this->user1['token']);
        // The pending comment's own author does not see it in the thread either.
        $this->assertNonModeratorView($this->user2['token']);
    }

    public function test_a_moderator_reads_hidden_and_pending_comments_in_place(): void
    {
        $this->act('COMMENT_ID_2', 'hide');

        $thread = $this->thread($this->moderator['token']);
        $this->assertTrue($thread['moderator']);
        $pending = $this->item($thread, 'PENDING_ID');
        $this->assertSame('A comment waiting for approval', $pending['text'] ?? null);
        $this->assertFalse($pending['visible']);
        $this->assertSame($this->user2['profile']->author, $pending['author']);
        $this->assertSame(['state' => 'pending', 'authorBanned' => false], $pending['moderation']);
        $hidden = $this->item($thread, 'COMMENT_ID_2');
        $this->assertSame('Contract fixture comment from the second user', $hidden['text'] ?? null);
        $this->assertSame('hidden', $hidden['moderation']['state']);
        $this->assertSame('visible', $this->item($thread, 'COMMENT_ID')['moderation']['state']);
        $this->assertNull($this->item($thread, 'DELETE_ID'), 'An author deletion is not the moderators\' (D77).');

        $replies = $this->read('/replies/' . $this->vars['COMMENT_ID'], $this->moderator['token']);
        $this->assertTrue($replies['moderator']);
        $this->assertSame('pending', $this->item($replies, 'PENDING_REPLY_ID')['moderation']['state']);
        $nested = $this->read('/nested?commentId=' . $this->vars['COMMENT_ID'], $this->moderator['token']);
        $this->assertTrue($nested['moderator']);
        $this->assertContains($this->vars['PENDING_REPLY_ID'], array_column($nested['list'], '_id'));

        // The guest body, cached meanwhile, is unchanged (§5.2).
        $this->assertNonModeratorView(null);
    }

    public function test_the_input_is_checked_after_the_moderator(): void
    {
        $this->assertRefused(400, 'Invalid moderation action.', $this->act('COMMENT_ID_2', 'delete'));
        $this->assertRefused(400, 'Invalid moderation action.', $this->author('COMMENT_ID_2', 'hide'));
        $this->assertRefused(400, 'Invalid entity or comment ID.', $this->actOnId('nope', 'hide'));
        $this->assertRefused(404, 'Comment not found.', $this->actOnId(self::UNKNOWN_ID, 'hide'));
        $this->newRequest();
        $this->clock->advance(3000);
        $other = $this->dispatch(
            'POST',
            '/comments/' . $this->post2->entity . '/comment/' . $this->vars['COMMENT_ID_2'] . '/moderation',
            ['Authorization' => 'Bearer ' . $this->moderator['token']],
            ['action' => 'hide']
        );
        $this->assertRefused(404, 'Comment not found.', $other, 'another post');
        $this->assertSame('1', (string) $this->rowById($this->vars['COMMENT_ID_2'])['visible']);
    }

    /**
     * Sends a comment action from the thread as the moderator, or with another token (null: none).
     */
    private function act(string $name, string $action, ?string $token = 'moderator'): WP_REST_Response
    {
        return $this->moderation($this->vars[$name], '', $action, $token);
    }

    /**
     * Sends an author action from the thread as the moderator, or with another token (null: none).
     */
    private function author(string $name, string $action, ?string $token = 'moderator'): WP_REST_Response
    {
        return $this->moderation($this->vars[$name], '/author', $action, $token);
    }

    /**
     * A comment action on a raw comment id, as the moderator.
     */
    private function actOnId(string $id, string $action): WP_REST_Response
    {
        return $this->moderation($id, '', $action, 'moderator');
    }

    private function moderation(string $id, string $suffix, string $action, ?string $token): WP_REST_Response
    {
        $this->newRequest();
        // Past the strict limiter's 2 s window (10 requests), so a test of many actions is not limited.
        $this->clock->advance(3000);
        $token = 'moderator' === $token ? $this->moderator['token'] : $token;

        return $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment/' . $id . '/moderation' . $suffix,
            null === $token ? [] : ['Authorization' => 'Bearer ' . $token],
            ['action' => $action]
        );
    }

    /**
     * The thread's first page (newest first) as a reader with this token reads it (null: a guest).
     *
     * @return array<string, mixed>
     */
    private function thread(?string $token): array
    {
        return $this->read('/thread?sort=newest', $token);
    }

    /**
     * A read of the post (`/thread`, `/replies/...`, `/nested`) as a reader with this token; `list` holds the
     * comments.
     *
     * @return array<string, mixed>
     */
    private function read(string $path, ?string $token): array
    {
        $this->newRequest();
        $this->clock->advance(3000);
        $response = $this->dispatch(
            'GET',
            '/posts/' . $this->post->entity . $path,
            null === $token ? [] : ['Authorization' => 'Bearer ' . $token]
        );
        $this->assertSame(200, $response->get_status(), $path);
        $body = $this->body($response);
        if (isset($body['comments']['list'])) {
            $body['list'] = $body['comments']['list'];
        }

        return $body;
    }

    /**
     * A scenario comment of a read's list, or null.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>|null
     */
    private function item(array $body, string $name): ?array
    {
        foreach ($body['list'] as $item) {
            if ($item['_id'] === $this->vars[$name]) {
                return $item;
            }
        }

        return null;
    }

    /**
     * A scenario comment as the guest thread lists it, or null.
     */
    private function guestItem(string $name): ?object
    {
        $item = $this->item($this->thread(null), $name);

        return null === $item ? null : (object) $item;
    }

    /**
     * A scenario comment as the moderator's thread lists it.
     *
     * @return array<string, mixed>
     */
    private function moderatorItem(string $name): array
    {
        $item = $this->item($this->thread($this->moderator['token']), $name);
        $this->assertNotNull($item, $name);

        return $item;
    }

    /**
     * The thread, the replies of COMMENT_ID and its nested tree carry no pending or hidden comment, no `moderator`
     * and no `moderation`, for this reader (null: a guest).
     */
    private function assertNonModeratorView(?string $token): void
    {
        $reads = [
            $this->thread($token),
            $this->read('/replies/' . $this->vars['COMMENT_ID'], $token),
            $this->read('/nested?commentId=' . $this->vars['COMMENT_ID'], $token),
        ];
        $hidden = [$this->vars['PENDING_ID'], $this->vars['PENDING_REPLY_ID']];
        if ('0' === (string) $this->rowById($this->vars['COMMENT_ID_2'])['visible']) {
            $hidden[] = $this->vars['COMMENT_ID_2'];
        }
        foreach ($reads as $body) {
            $this->assertArrayNotHasKey('moderator', $body);
            foreach ($body['list'] as $item) {
                $this->assertNotContains($item['_id'], $hidden, 'A hidden or pending comment leaked.');
                $this->assertArrayNotHasKey('moderation', $item);
            }
        }
    }

    private function assertForbidden(WP_REST_Response $response, string $case): void
    {
        $this->assertRefused(403, 'You are not allowed to moderate comments.', $response, $case);
    }

    private function assertRefused(int $status, string $message, WP_REST_Response $response, string $case = ''): void
    {
        $this->assertSame($status, $response->get_status(), $case);
        $this->assertSame(['message' => $message], $this->body($response), $case);
    }

    /**
     * Turns AI moderation on and sets "Moderators can also moderate from the comment thread".
     */
    private function saveModeration(bool $keep): void
    {
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))->save([
            'moderation' => [
                'enabled' => true,
                'threadModeration' => $keep,
            ],
        ]);
    }
}
