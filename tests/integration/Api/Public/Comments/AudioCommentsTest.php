<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Domain\Comments\Audio\AudioCheck;
use Quelora\Comments\Domain\Comments\Audio\AudioSettings;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Api\Admin\Moderation\ModerationTestCase;
use Quelora\Comments\Tests\Unit\Domain\Comments\Audio\AudioCheckTest;
use WP_REST_Response;
use WP_User;

/**
 * Audio comments (stage 11.3, plan specs/audio-comments.md): the maintainer's rule that every audio comment waits for
 * a human whoever posts it, the checks and their answers, where the recording is kept and who may hear it, approval
 * from the admin app and from the thread, and what removes a recording.
 */
final class AudioCommentsTest extends ModerationTestCase
{
    /** @var array{userId: int, token: string, profile: ProfileRecord} */
    private array $moderator;

    /** @var array{userId: int, token: string, profile: ProfileRecord} */
    private array $administrator;

    public function set_up(): void
    {
        parent::set_up();
        $this->moderator = $this->user('audiomod', 'Audio', 'Moderator', 0);
        (new WP_User($this->moderator['userId']))->add_cap('moderate_comments');
        $this->administrator = $this->user('audioadmin', 'Audio', 'Admin', 0);
        (new WP_User($this->administrator['userId']))->set_role('administrator');
    }

    public function test_audio_comments_are_off_by_default(): void
    {
        $answer = $this->post($this->user1['token'], 'Hello', AudioCheckTest::webm());

        $this->assertSame(403, $answer->get_status());
        $this->assertSame(['message' => AudioCheck::NOT_ALLOWED], $this->body($answer));
        $this->assertSame(0, $this->recordings());
        $this->newRequest();
        $config = $this->body($this->dispatch('GET', '/config'));
        $this->assertSame([
            'save_comment_audio' => false,
            'enable_mic_transcription' => false,
            'max_recording_seconds' => 60,
            'bitrate' => 16000,
            'show_mic_button' => false,
        ], $config['audio']);
    }

    public function test_every_audio_comment_is_held_whoever_posts_it(): void
    {
        $this->allow();
        $counted = $this->postComments();
        $this->newRequest();
        $config = $this->body($this->dispatch('GET', '/config'));
        $this->assertSame(true, $config['audio']['show_mic_button']);
        $this->assertSame(true, $config['audio']['enable_mic_transcription']);

        $posters = ['member' => $this->user1, 'moderator' => $this->moderator, 'admin' => $this->administrator];
        foreach ($posters as $who => $user) {
            $audio = AudioCheckTest::webm();
            $answer = $this->post($user['token'], 'Spoken by the ' . $who, $audio);
            $this->assertSame(201, $answer->get_status(), $who);
            $body = $this->body($answer);
            $this->assertSame('Comment held for moderation.', $body['message'], $who);
            $this->assertTrue($body['pending'], $who);
            $this->assertFalse($body['comment']['visible'], $who);
            $this->assertTrue($body['comment']['hasAudio'], $who);
            $row = $this->rowById($body['comment']['_id']);
            $this->assertSame(['0', 'pending', '1'], self::state($row));
            $this->assertSame($audio, $this->recording($body['comment']['_id'])['audioData'] ?? null, $who);
            $seal = $this->recording($body['comment']['_id'])['audioHash'] ?? null;
            $this->assertSame(sha1($audio . 'Spoken by the ' . $who), $seal);
            $this->assertNull($this->guestItem($body['comment']['_id']), $who . ': never published before approval.');
        }

        $this->assertSame($counted, $this->postComments(), 'Held comments are not counted.');
        $this->assertSame([], $this->activities(), 'Nobody is notified of a held comment.');
        // A text comment is unchanged: published at once.
        $this->clock->advance(61000);
        $text = $this->post($this->user1['token'], 'Plain text', null);
        $this->assertSame('Comment added successfully.', $this->body($text)['message']);
    }

    public function test_a_member_has_at_most_the_held_limit_of_audio_comments_waiting(): void
    {
        $this->allow();
        $held = [];
        for ($i = 1; $i <= AudioSettings::HELD_LIMIT; ++$i) {
            $answer = $this->post($this->user1['token'], 'Spoken ' . $i, AudioCheckTest::webm());
            $this->assertSame(201, $answer->get_status(), (string) $i);
            $held[] = $this->body($answer)['comment']['_id'];
        }

        $refused = $this->post($this->user1['token'], 'One too many', AudioCheckTest::webm());
        $this->assertSame(429, $refused->get_status());
        $this->assertSame(['message' => AudioCheck::TOO_MANY_HELD], $this->body($refused));
        $this->assertSame(AudioSettings::HELD_LIMIT, $this->recordings(), 'Nothing is stored past the limit.');
        // Text comments and other members are not affected.
        $this->assertSame(201, $this->post($this->user1['token'], 'Plain text', null)->get_status());
        $other = $this->post($this->user2['token'], 'Spoken by another', AudioCheckTest::webm());
        $this->assertSame(201, $other->get_status());

        // A decision frees a place: approved and rejected comments no longer wait.
        $this->assertSame(200, $this->moderate($held[0], 'approve')->get_status());
        $again = $this->post($this->user1['token'], 'Spoken again', AudioCheckTest::webm());
        $this->assertSame(201, $again->get_status());
        $this->assertSame(429, $this->post($this->user1['token'], 'And again', AudioCheckTest::webm())->get_status());

        add_filter('quelora_comments_audio_held_limit', static fn (): int => 10);
        $larger = $this->post($this->user1['token'], 'A larger limit', AudioCheckTest::webm());
        $this->assertSame(201, $larger->get_status());
        add_filter('quelora_comments_audio_held_limit', static fn (): string => 'none', 20);
        $invalid = $this->post($this->user1['token'], 'Not a number', AudioCheckTest::webm());
        $this->assertSame(429, $invalid->get_status());
    }

    public function test_a_held_reply_notifies_only_once_approved_from_the_admin_app(): void
    {
        $this->allow();
        $parent = $this->vars['COMMENT_ID'];
        $answer = $this->post($this->user2['token'], 'A spoken reply', AudioCheckTest::webm(), $parent);
        $this->assertSame('Reply held for moderation.', $this->body($answer)['message']);
        $id = $this->body($answer)['comment']['_id'];
        $this->assertSame([], $this->activities());

        $queue = $this->admin('GET', '/client/comments/pending', [], null, 'moderator');
        $this->assertSame(200, $queue->get_status());
        $listed = $this->body($queue);
        $this->assertFalse($listed['hasMore']);
        $this->assertSame([$id], array_column($listed['comments'], '_id'));
        $this->assertSame('A spoken reply', $listed['comments'][0]['text']);
        $this->assertSame($this->post->id, $listed['comments'][0]['post']['_id']);

        $recording = $this->admin('GET', '/client/comments/' . $id . '/audio', [], null, 'moderator');
        $this->assertSame(['audio' => $this->recording($id)['audioData'], 'commentId' => $id], $this->body($recording));

        $replies = $this->commentCounter($this->vars['COMMENT_ID'], 'repliesCount');
        $approved = $this->moderate($id, 'approve');
        $this->assertSame(['success' => true, 'message' => 'Comment approved'], $this->body($approved));
        $row = $this->rowById($id);
        $this->assertSame(['1', null, '1'], [(string) $row['visible'], $row['hidden_by'], (string) $row['hasAudio']]);
        $this->assertSame($replies + 1, $this->commentCounter($this->vars['COMMENT_ID'], 'repliesCount'));
        $this->assertSame(['reply'], array_column($this->activities(), 'action_type'), 'Announced once approved.');
        $this->assertSame($this->user1['profile']->id, $this->activities()[0]['target_profile_id']);
        $this->assertNotNull($this->recording($id), 'Approval keeps the recording.');

        $again = $this->moderate($id, 'approve');
        $this->assertSame(409, $again->get_status());
        $queue = $this->admin('GET', '/client/comments/pending', [], null, 'moderator');
        $this->assertSame([], $this->body($queue)['comments']);
        $this->assertSame(1, count($this->activities()));
    }

    public function test_a_moderator_approves_from_the_thread_and_then_anyone_signed_in_can_play_it(): void
    {
        $this->allow();
        $id = $this->body($this->post($this->user1['token'], 'Hear me', AudioCheckTest::webm()))['comment']['_id'];

        // Held: only a moderator hears it; not even its author.
        $this->assertSame(404, $this->audio($id, $this->user1['token'])->get_status());
        $this->assertSame(404, $this->audio($id, $this->user2['token'])->get_status());
        $this->assertSame(200, $this->audio($id, $this->moderator['token'])->get_status());
        $this->assertSame(401, $this->audio($id, null)->get_status());

        $this->newRequest();
        $this->clock->advance(3000);
        $approved = $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment/' . $id . '/moderation',
            ['Authorization' => 'Bearer ' . $this->moderator['token']],
            ['action' => 'approve']
        );
        $this->assertSame(200, $approved->get_status());
        $this->assertSame('1', (string) $this->rowById($id)['visible']);
        $this->assertNotNull($this->guestItem($id));
        $played = $this->audio($id, $this->user2['token']);
        $this->assertSame(['audio' => $this->recording($id)['audioData'], 'commentId' => $id], $this->body($played));

        // A moderator's hide keeps the recording (reversible, D77), but only moderators hear it.
        $this->moderate($id, 'hide');
        $this->assertNotNull($this->recording($id));
        $this->assertSame(404, $this->audio($id, $this->user2['token'])->get_status());
        $this->assertSame(200, $this->audio($id, $this->moderator['token'])->get_status());
    }

    public function test_the_seal_the_format_and_the_length_are_checked_before_anything_is_stored(): void
    {
        $this->allow(['max_recording_seconds' => 5]);
        $audio = AudioCheckTest::webm(8000);
        $cases = [
            // The transcript edited after recording.
            [500, AudioCheck::SEAL_MISMATCH, [
                'text' => 'Edited',
                'audio' => $audio,
                'hash' => sha1($audio . 'Original'),
            ]],
            // A hash that is no SHA-1 at all.
            [500, AudioCheck::SEAL_MISMATCH, ['text' => 'Forged', 'audio' => $audio, 'hash' => str_repeat('z', 40)]],
            [500, AudioCheck::REQUIRED, ['text' => 'No hash', 'audio' => $audio]],
            [400, AudioCheck::INVALID, [
                'text' => 'Html',
                'audio' => base64_encode('<script>x</script>'),
                'hash' => sha1('x'),
            ]],
            // 48000 bytes at 16 kbit/s are 24 s, over 5 s × 1.2.
            [500, 'Audio duration (24.0s) exceeds maximum allowed.', [
                'text' => 'Long',
                'audio' => AudioCheckTest::webm(48000),
                'hash' => sha1(AudioCheckTest::webm(48000) . 'Long'),
            ]],
        ];
        foreach ($cases as [$status, $message, $body]) {
            $this->newRequest();
            $this->clock->advance(61000);
            $answer = $this->dispatch(
                'POST',
                '/comments/' . $this->post->entity . '/comment',
                ['Authorization' => 'Bearer ' . $this->user1['token']],
                $body
            );
            $this->assertSame($status, $answer->get_status(), $message);
            $this->assertSame(['message' => $message], $this->body($answer));
        }
        $this->assertSame(0, $this->recordings());
        $this->assertSame(0, (int) $this->db()->get_var($this->db()->prepare(
            'SELECT COUNT(*) FROM %i WHERE hasAudio = 1',
            $this->table(TableRegistry::COMMENTS)
        )));

        // A post can turn audio off while the site allows it.
        $this->configurePost('{"audio":{"save_comment_audio":false}}');
        $this->clock->advance(61000);
        $this->assertSame(403, $this->post($this->user1['token'], 'Off here', $audio)->get_status());
    }

    public function test_rejection_and_the_authors_delete_remove_the_recording_and_edits_are_refused(): void
    {
        $this->allow();
        $first = $this->post($this->user1['token'], 'Rejected', AudioCheckTest::webm());
        $rejected = $this->body($first)['comment']['_id'];
        $this->clock->advance(61000);
        $kept = $this->body($this->post($this->user1['token'], 'Kept', AudioCheckTest::webm()))['comment']['_id'];

        $hide = $this->moderate($rejected, 'hide');
        $this->assertSame(200, $hide->get_status());
        $this->assertNull($this->recording($rejected));
        $row = $this->rowById($rejected);
        $this->assertSame(['0', 'moderator', '0'], self::state($row));

        $this->moderate($kept, 'approve');
        $this->newRequest();
        $this->clock->advance(61000);
        $edit = $this->dispatch(
            'PATCH',
            '/comments/' . $this->post->entity . '/comment/' . $kept . '/edit',
            ['Authorization' => 'Bearer ' . $this->user1['token']],
            ['text' => 'Changed']
        );
        $this->assertSame(403, $edit->get_status());
        $this->assertSame('Kept', $this->rowById($kept)['text']);

        $this->newRequest();
        $this->clock->advance(61000);
        $delete = $this->dispatch(
            'DELETE',
            '/comments/' . $this->post->entity . '/comment/' . $kept . '/delete',
            ['Authorization' => 'Bearer ' . $this->user1['token']]
        );
        $this->assertSame(200, $delete->get_status());
        $this->assertNull($this->recording($kept));
        $row = $this->rowById($kept);
        $this->assertSame(['0', 'author', '0'], self::state($row));
        $this->assertSame(0, $this->recordings());
    }

    public function test_the_stats_carry_each_posts_effective_audio_settings(): void
    {
        $this->allow(['bitrate' => 24000]);
        $this->configurePost((string) wp_json_encode(['audio' => [
            'save_comment_audio' => true,
            'enable_mic_transcription' => false,
            'max_recording_seconds' => 20,
            'bitrate' => 32000,
        ]]));
        $this->newRequest();
        $entities = rawurlencode((string) wp_json_encode([$this->post->entity]));
        $stats = $this->body($this->dispatch('GET', '/posts/stats?entities=' . $entities));

        $this->assertSame([
            'save_comment_audio' => true,
            'enable_mic_transcription' => false,
            'max_recording_seconds' => 20,
            'bitrate' => 32000,
        ], $stats['posts'][0]['config']['audio']);
    }

    /**
     * Turns audio comments on for the site, with transcription, and these values over the defaults.
     *
     * @param array<string, mixed> $values
     */
    private function allow(array $values = []): void
    {
        (new SitePostConfigStore(new WordPressOptionStore()))->save(['audio' => $values + [
            'save_comment_audio' => true,
            'enable_mic_transcription' => true,
            'max_recording_seconds' => 60,
            'bitrate' => 16000,
        ]]);
        // The fixture post carries no audio block of its own: it follows the site.
        $this->configurePost('{}');
    }

    /**
     * Posts a comment (or a reply) with a recording sealed over the text, or a text comment without one.
     */
    private function post(string $token, string $text, ?string $audio, ?string $parent = null): WP_REST_Response
    {
        $this->newRequest();
        $this->clock->advance(61000);
        $path = '/comments/' . $this->post->entity . '/comment' . (null === $parent ? '' : '/' . $parent . '/reply');

        return $this->dispatch(
            'POST',
            $path,
            ['Authorization' => 'Bearer ' . $token],
            null === $audio ? ['text' => $text] : ['text' => $text, 'audio' => $audio, 'hash' => sha1($audio . $text)]
        );
    }

    /**
     * An admin moderation action on a comment (M3, M7), as a moderator.
     */
    private function moderate(string $id, string $action): WP_REST_Response
    {
        $path = '/client/comments/' . $id . '/' . $action;

        return $this->admin('PATCH', $path, ['cid' => self::CID], null, 'moderator');
    }

    /**
     * `visible`, `hidden_by` and `hasAudio` of a comment row.
     *
     * @param array<string, mixed> $row
     * @return array{string, mixed, string}
     */
    private static function state(array $row): array
    {
        return [(string) $row['visible'], $row['hidden_by'], (string) $row['hasAudio']];
    }

    private function audio(string $id, ?string $token): WP_REST_Response
    {
        $this->newRequest();
        $this->clock->advance(3000);

        $headers = null === $token ? [] : ['Authorization' => 'Bearer ' . $token];

        return $this->dispatch('GET', '/comments/audio/' . $id, $headers);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function recording(string $commentId): ?array
    {
        $row = $this->db()->get_row(
            $this->db()->prepare(
                'SELECT * FROM %i WHERE comment_id = %s',
                $this->table(TableRegistry::COMMENT_AUDIOS),
                $commentId
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    private function recordings(): int
    {
        return (int) $this->db()->get_var(
            $this->db()->prepare('SELECT COUNT(*) FROM %i', $this->table(TableRegistry::COMMENT_AUDIOS))
        );
    }

    /**
     * A comment as the guest thread lists it, or null.
     *
     * @return array<string, mixed>|null
     */
    private function guestItem(string $id): ?array
    {
        $this->newRequest();
        $this->clock->advance(3000);
        $body = $this->body($this->dispatch('GET', '/posts/' . $this->post->entity . '/thread?sort=newest'));
        foreach ($body['comments']['list'] ?? [] as $item) {
            if ($item['_id'] === $id) {
                return $item;
            }
        }

        return null;
    }
}
