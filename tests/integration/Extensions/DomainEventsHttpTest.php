<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions;

use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Tests\Integration\Api\Admin\Moderation\ModerationTestCase;
use Quelora\Comments\Tests\Unit\Doubles\RecordingExtension;
use RuntimeException;

/**
 * The domain events of specs/gamification.md §11.1 item 2, through the real routes (public and moderation) as Plugin
 * builds them, with a test extension listening to every type: each write that happened is delivered once, after
 * its transaction, with a unique id; writes that changed nothing, edits and failures deliver nothing.
 */
final class DomainEventsHttpTest extends ModerationTestCase
{
    private RecordingExtension $recorder;

    /**
     * Whether the public routes' transaction was still open at each delivery.
     *
     * @var list<bool>
     */
    private array $openAtDelivery = [];

    public function set_up(): void
    {
        $this->extensions = new ExtensionPoints(function (string $line): void {
            $this->reports[] = $line;
        });
        $this->recorder = RecordingExtension::into($this->extensions);
        $this->recorder->onEvent = function (): void {
            $this->openAtDelivery[] = (bool) $this->transaction?->active();
        };
        parent::set_up();
    }

    public function test_a_comment_is_delivered_once_after_its_commit_with_its_mentions(): void
    {
        $response = $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment',
            ['Authorization' => 'Bearer ' . $this->user1['token']],
            ['text' => 'Hola @fixturetwo y @fixturetwo, @nadie y @fixtureone']
        );
        $this->assertSame(201, $response->get_status());
        $id = (string) $this->body($response)['comment']['_id'];

        $this->assertSame([DomainEvent::COMMENT_CREATED], $this->recorder->types());
        $event = $this->recorder->events[0];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{24}$/D', $event->id);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{3}$/D', $event->occurredAt);
        $this->assertSame($this->user1['profile']->id, $event->actor?->profileId);
        $this->assertSame($this->user1['userId'], $event->actor?->wpUserId);
        $this->assertFalse((bool) $event->actor?->banned);
        $this->assertNull($event->target);
        $this->assertSame($id, $event->commentId);
        $this->assertNull($event->parentId);
        $this->assertSame($this->post->id, $event->postId);
        $this->assertSame($this->post->entity, $event->entity);
        // The author mentioning themselves and an unknown name are left out; a member mentioned twice counts once.
        $this->assertSame([$this->user2['profile']->id], $event->mentionedProfileIds);
        $this->assertSame([false], $this->openAtDelivery);
        $this->assertSame([], $this->reports);
    }

    public function test_a_reply_names_the_parents_author_as_target(): void
    {
        $response = $this->send('comments/reply-by-second-user');
        $id = (string) $response->body->comment->_id;

        $event = $this->single(DomainEvent::COMMENT_CREATED);
        $this->assertSame($this->user2['profile']->id, $event->actor?->profileId);
        $this->assertSame($this->user1['profile']->id, $event->target?->profileId);
        $this->assertSame($id, $event->commentId);
        $this->assertSame($this->vars['COMMENT_ID'], $event->parentId);
        $this->assertSame([], $event->mentionedProfileIds);
    }

    public function test_an_edit_delivers_nothing(): void
    {
        $this->fresh('COMMENT_ID');
        $this->send('comments/edit');

        $this->assertSame([], $this->recorder->events);
    }

    public function test_a_refused_comment_delivers_nothing(): void
    {
        $this->send('comments/create-too-long');
        $this->send('comments/create-empty-text');

        $this->assertSame([], $this->recorder->events);
    }

    public function test_the_owners_delete_is_delivered_once(): void
    {
        $this->undeleted();

        $this->assertSame(200, $this->send('comments/delete')->status);
        $this->newRequest();
        $this->send('comments/delete');

        $event = $this->single(DomainEvent::COMMENT_REMOVED);
        $this->assertSame($this->user1['profile']->id, $event->actor?->profileId);
        $this->assertSame($this->vars['DELETE_ID'], $event->commentId);
        $this->assertSame($this->post->id, $event->postId);
        $this->assertSame([false], $this->openAtDelivery);
    }

    public function test_a_comment_like_and_its_removal_carry_the_like_rows_id(): void
    {
        $path = '/comments/' . $this->post->entity . '/comment/' . $this->vars['REPLY_ID'] . '/like';
        $user2 = ['Authorization' => 'Bearer ' . $this->user2['token']];

        $this->dispatch('PUT', $path, $user2);
        $likeId = (string) $this->db()->get_var($this->db()->prepare(
            'SELECT _id FROM %i WHERE profile_id = %s AND fk_id = %s',
            $this->table(TableRegistry::PROFILE_LIKES),
            $this->user2['profile']->id,
            $this->vars['REPLY_ID']
        ));
        $this->newRequest();
        $this->dispatch('PUT', $path, $user2);

        $this->assertSame([DomainEvent::LIKE_ADDED, DomainEvent::LIKE_REMOVED], $this->recorder->types());
        foreach ($this->recorder->events as $event) {
            $this->assertSame($likeId, $event->likeId);
            $this->assertSame('comment', $event->likeTargetType);
            $this->assertSame($this->vars['REPLY_ID'], $event->likeTargetId);
            $this->assertSame($this->vars['REPLY_ID'], $event->commentId);
            $this->assertSame($this->vars['COMMENT_ID'], $event->parentId);
            $this->assertSame($this->user2['profile']->id, $event->actor?->profileId);
            $this->assertSame($this->user1['profile']->id, $event->target?->profileId);
        }
        $this->assertNotSame($this->recorder->events[0]->id, $this->recorder->events[1]->id);
        $this->assertSame([false, false], $this->openAtDelivery);
    }

    public function test_a_post_like_a_share_and_a_bookmark_are_delivered(): void
    {
        $this->send('posts/like');
        $this->newRequest();
        $this->send('posts/share');
        $this->newRequest();
        $this->send('profile/bookmark');
        $this->newRequest();
        // Removing a bookmark is not an event; adding it again is.
        $this->send('profile/bookmark-removed');
        $this->newRequest();
        $this->send('profile/bookmark-again');

        $this->assertSame(
            [
                DomainEvent::LIKE_ADDED,
                DomainEvent::POST_SHARED,
                DomainEvent::POST_BOOKMARKED,
                DomainEvent::POST_BOOKMARKED,
            ],
            $this->recorder->types()
        );
        $like = $this->recorder->events[0];
        $this->assertSame('post', $like->likeTargetType);
        $this->assertSame($this->post->id, $like->likeTargetId);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{24}$/D', (string) $like->likeId);
        foreach ($this->recorder->events as $event) {
            $this->assertSame($this->user1['profile']->id, $event->actor?->profileId);
            $this->assertSame($this->post->id, $event->postId);
            $this->assertSame($this->post->entity, $event->entity);
        }
        $ids = array_map(static fn (DomainEvent $event): string => $event->id, $this->recorder->events);
        $this->assertSame($ids, array_values(array_unique($ids)));
    }

    public function test_a_moderators_hide_and_unhide_are_delivered_when_they_change_the_comment(): void
    {
        $this->assertSame(200, $this->moderate('COMMENT_ID_2', 'hide')->get_status());
        $this->moderate('COMMENT_ID_2', 'hide');
        $this->assertSame(200, $this->moderate('COMMENT_ID_2', 'unhide')->get_status());

        $this->assertSame([DomainEvent::COMMENT_HIDDEN, DomainEvent::COMMENT_UNHIDDEN], $this->recorder->types());
        foreach ($this->recorder->events as $event) {
            $this->assertNull($event->actor);
            $this->assertSame($this->user2['profile']->id, $event->target?->profileId);
            $this->assertSame($this->vars['COMMENT_ID_2'], $event->commentId);
            $this->assertSame($this->post->id, $event->postId);
        }
    }

    public function test_a_failing_listener_is_logged_and_the_member_gets_the_answer(): void
    {
        (new ExtensionHooks($this->extensions ?? $this->fail(), 'broken'))->on(
            DomainEvent::POST_SHARED,
            static function (): void {
                throw new RuntimeException('secret');
            }
        );

        $this->assertSame(200, $this->send('posts/share')->status);

        $this->assertSame([DomainEvent::POST_SHARED], $this->recorder->types());
        $this->assertCount(1, $this->reports);
        $this->assertStringContainsString('extension broken, listener of post.shared failed', $this->reports[0]);
    }

    private function single(string $type): DomainEvent
    {
        $this->assertSame([$type], $this->recorder->types());

        return $this->recorder->events[0];
    }

    private function moderate(string $name, string $action): \WP_REST_Response
    {
        return $this->admin('PATCH', '/client/comments/' . $this->vars[$name] . '/' . $action, ['cid' => self::CID]);
    }
}
