<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Integrations\Privacy;

use Quelora\Comments\Domain\Profiles\InterfaceLanguage;
use Quelora\Comments\Domain\Profiles\PicturePolicy;
use Quelora\Comments\Domain\Profiles\ProfileProvisioner;
use Quelora\Comments\Domain\Profiles\Social\SocialAccounts;
use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Domain\Profiles\UniqueNameGenerator;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Domain\Profiles\WordPressUsers;
use Quelora\Comments\Infrastructure\Cache\WordPressObjectCache;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\TranslationRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportSubmission;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Integrations\Privacy\PrivacyTools;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository\RepositoryTestCase;
use WP_Error;

/**
 * Builds the privacy tools as the plugin does (Plugin::privacyTools), inside the test's transaction, and runs the
 * exporters and the eraser the way WordPress's privacy screens call them: page 1, 2, … until `done`.
 */
abstract class PrivacyTestCase extends RepositoryTestCase
{
    /**
     * The member whose data is exported and erased.
     */
    protected const EMAIL = 'zebraquill@example.org';

    /**
     * Words that only the member's personal data contains: none may remain anywhere after the erasure.
     */
    protected const SECRET = 'zebrasecret';

    protected int $memberUser = 0;

    protected ProfileRecord $member;

    protected ProfileRecord $other;

    protected ProfileRecord $third;

    protected ProfileRecord $guest;

    protected PostRecord $post1;

    protected PostRecord $post2;

    /**
     * The member's comments: a top-level comment with a reply by another member, a reply, one deleted by the member
     * and one hidden by a moderator.
     *
     * @var array<string, CommentRecord>
     */
    protected array $mine = [];

    /**
     * Other members' comments: a reply to the member, a top-level comment the member replied to, a guest's comment.
     *
     * @var array<string, CommentRecord>
     */
    protected array $theirs = [];

    /**
     * The exporter groups.
     */
    protected const GROUPS = [
        'profile',
        'comments',
        'likes',
        'bookmarks',
        'shares',
        'blocks',
        'reports',
        'notifications',
        'follows',
        'follow-requests',
        'social-links',
    ];

    /**
     * Every table of the plugin, for the table-by-table checks.
     */
    protected const TABLES = [
        TableRegistry::POSTS,
        TableRegistry::PROFILES,
        TableRegistry::COMMENTS,
        TableRegistry::PROFILE_LIKES,
        TableRegistry::PROFILE_BOOKMARKS,
        TableRegistry::PROFILE_SHARES,
        TableRegistry::PROFILE_BLOCKS,
        TableRegistry::REPORTS,
        TableRegistry::REPORT_ENTRIES,
        TableRegistry::ACTIVITIES,
        TableRegistry::JOBS,
        TableRegistry::COMMENT_TRANSLATES,
        TableRegistry::COMMENT_IMPORTS,
        TableRegistry::RATE_EVENTS,
        TableRegistry::PROFILE_FOLLOWERS,
        TableRegistry::PROFILE_FOLLOW_REQUESTS,
        TableRegistry::USAGE,
        TableRegistry::COMMENT_AUDIOS,
    ];

    /**
     * The tools with the given batch and page sizes.
     */
    protected function tools(int $batch = 100, int $page = 100): PrivacyTools
    {
        return Plugin::privacyTools(
            $this->db(),
            $this->tables,
            $this->clock,
            $this->transaction,
            new WordPressObjectCache(),
            $batch,
            $page
        );
    }

    /**
     * Every page of one exporter group, as WordPress asks for them; returns the items and the number of pages.
     *
     * @return array{list<array<string, mixed>>, int}
     */
    protected function export(string $group, string $email, ?PrivacyTools $tools = null): array
    {
        $exporters = ($tools ?? $this->tools())->addExporters([]);
        $this->assertIsArray($exporters);
        $callback = $exporters['quelora-comments-' . $group]['callback'];
        $items = [];
        for ($page = 1; $page <= 100; $page++) {
            $response = $callback($email, $page);
            $this->assertNotInstanceOf(WP_Error::class, $response);
            $this->assertIsArray($response);
            $this->assertIsBool($response['done']);
            $items = array_merge($items, $response['data']);
            if ($response['done']) {
                return [$items, $page];
            }
        }
        $this->fail('The exporter never finished.');
    }

    /**
     * The values of an export item, by name.
     *
     * @param array<string, mixed> $item
     * @return array<string, string>
     */
    protected static function values(array $item): array
    {
        $values = [];
        foreach ($item['data'] as $datum) {
            $values[$datum['name']] = $datum['value'];
        }

        return $values;
    }

    /**
     * Every page of the eraser, as WordPress asks for them; returns the responses.
     *
     * @return list<array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}>
     */
    protected function erase(string $email, ?PrivacyTools $tools = null): array
    {
        $erasers = ($tools ?? $this->tools())->addErasers([]);
        $this->assertIsArray($erasers);
        $callback = $erasers[PrivacyTools::ERASER]['callback'];
        $responses = [];
        for ($page = 1; $page <= 100; $page++) {
            $response = call_user_func($callback, $email, $page);
            $this->assertNotInstanceOf(WP_Error::class, $response);
            $this->assertIsArray($response);
            $responses[] = $response;
            if ($response['done']) {
                return $responses;
            }
        }
        $this->fail('The eraser never finished.');
    }

    /**
     * A WordPress account.
     */
    protected function userId(string $email, string $first = '', string $last = ''): int
    {
        return self::factory()->user->create([
            'user_email' => $email,
            'first_name' => $first,
            'last_name' => $last,
        ]);
    }

    /**
     * The user's first interaction, which creates the profile as the API does.
     */
    protected function interact(int $userId): ProfileRecord
    {
        $identity = (new WordPressUsers())->identity($userId);
        $this->assertNotNull($identity);
        $profiles = $this->profiles();

        return (new ProfileProvisioner(
            $profiles,
            new UserProfiles($profiles),
            new UniqueNameGenerator(
                static fn (string $name): bool => $profiles->nameExists($name),
                static fn (int $min, int $max): int => random_int($min, $max),
                $this->clock
            ),
            new PicturePolicy(static fn (): string => wp_get_upload_dir()['baseurl']),
            $this->ids,
            $this->clock,
            static fn (): string => InterfaceLanguage::forLocale(get_locale())
        ))->ensure($identity);
    }

    /**
     * Stores a comment with the given text (counting it) and moves the clock.
     */
    protected function commentWithText(
        PostRecord $post,
        ProfileRecord $author,
        string $text,
        ?CommentRecord $parent = null
    ): CommentRecord {
        $base = $this->newComment($post, $author, $parent);
        $comment = new CommentRecord(
            id: $base->id,
            post: $base->post,
            entity: $base->entity,
            profileId: $base->profileId,
            author: $base->author,
            text: $text,
            createdAt: $base->createdAt,
            updatedAt: $base->updatedAt,
            parent: $base->parent,
            root: $base->root,
            toxicityScore: 0.12,
            toxicityScores: ['toxicity' => 0.12]
        );
        $this->comments()->insert($comment);
        $this->clock->advance(1000);

        return $comment;
    }

    /**
     * An activity row, as CommentActivities writes them.
     */
    protected function activity(
        ProfileRecord $actor,
        ProfileRecord $target,
        string $action,
        ?string $preview,
        ?CommentRecord $comment = null
    ): ActivityRecord {
        $activity = new ActivityRecord(
            id: $this->ids->generate(),
            author: $actor->author,
            targetProfileId: $target->id,
            profileId: $actor->id,
            authorUsername: $actor->name,
            actionType: $action,
            createdAt: $this->now(),
            picture: $actor->picture,
            targetType: 'comment',
            targetId: $comment?->id,
            targetPreview: $preview,
            targetAuthor: $target->author,
            referencesCommentId: $comment?->id,
            referencesEntity: $comment?->entity
        );
        $this->activities()->insert($activity);
        $this->clock->advance(1000);

        return $activity;
    }

    protected function translations(): TranslationRepository
    {
        return new TranslationRepository($this->db(), $this->tables, $this->ids, $this->clock);
    }

    /**
     * Every row of a table, as JSON text, for searches of personal data.
     */
    protected function dump(string $base): string
    {
        $wpdb = $this->db();
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY 1', $this->tables->name($base)), ARRAY_A);

        return (string) wp_json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Every row of every table, by table, to compare before and after.
     *
     * @return array<string, string>
     */
    protected function snapshot(): array
    {
        $tables = [];
        foreach (self::TABLES as $base) {
            $tables[$base] = $this->dump($base);
        }

        return $tables;
    }

    /**
     * A site with the member's data of every kind, mixed with other members' data and a guest's comment.
     */
    protected function buildScenario(): void
    {
        $this->memberUser = $this->userId(self::EMAIL, 'Ximena', 'Quorndale');
        $this->member = $this->interact($this->memberUser);
        $this->profiles()->updateIdentity(
            $this->member->id,
            'Ximena',
            'Quorndale',
            self::EMAIL,
            'https://example.org/avatars/zebraquill.png'
        );
        $this->member = $this->reload($this->member);
        (new SocialAccountStore())->save(
            $this->memberUser,
            new SocialAccounts(['x' => 'zebraquillx', 'whatsapp' => '5491155550199'], 'onlyme')
        );
        $this->other = $this->interact($this->userId('otherwren@example.org', 'Olive', 'Wren'));
        $this->third = $this->interact($this->userId('thirdlark@example.org', 'Theo', 'Lark'));
        $this->guest = $this->makeProfile('guest');
        $this->post1 = $this->titledPost('First post', 'https://example.org/first-post/');
        $this->post2 = $this->titledPost('Second post', 'https://example.org/second-post/');

        $this->mine['top'] = $this->commentWithText($this->post1, $this->member, self::SECRET . ' alpha');
        $this->theirs['reply'] = $this->commentWithText(
            $this->post1,
            $this->other,
            'A reply by Olive',
            $this->mine['top']
        );
        $this->theirs['top'] = $this->commentWithText($this->post2, $this->other, 'A comment by Olive');
        $this->mine['reply'] = $this->commentWithText(
            $this->post2,
            $this->member,
            self::SECRET . ' beta',
            $this->theirs['top']
        );
        $this->mine['deleted'] = $this->commentWithText($this->post2, $this->member, self::SECRET . ' gamma');
        $this->comments()->deleteByOwner($this->mine['deleted']->id);
        $this->mine['hidden'] = $this->commentWithText($this->post1, $this->member, self::SECRET . ' delta');
        $this->comments()->hide($this->mine['hidden']->id);
        $this->theirs['guest'] = $this->commentWithText($this->post1, $this->guest, 'A guest comment');

        $this->translations()->store($this->mine['top']->id, 'fr', self::SECRET . ' traduit');
        $this->translations()->store($this->theirs['top']->id, 'fr', 'Un commentaire');

        $this->likes()->toggle($this->member->id, 'post', $this->post1->id);
        $this->likes()->toggle($this->member->id, 'comment', $this->theirs['top']->id);
        $this->likes()->toggle($this->other->id, 'comment', $this->mine['top']->id);
        $this->bookmarks()->toggle($this->member->id, $this->post2->id);
        $this->shares()->share($this->member->id, $this->post1->id);
        $this->shares()->share($this->other->id, $this->post1->id);
        $this->blocks()->block($this->member->id, $this->third->id, $this->third->author);
        $this->blocks()->block($this->other->id, $this->member->id, $this->member->author);
        $this->blocks()->block($this->third->id, $this->other->id, $this->other->author);

        // The member and Olive follow each other; Theo follows Olive. The member's request to Theo waits, and Theo's
        // request to the member was rejected.
        $follows = $this->follows();
        $follows->follow($this->member->id, $this->other->id);
        $this->clock->advance(1000);
        $follows->follow($this->other->id, $this->member->id);
        $follows->follow($this->third->id, $this->other->id);
        $follows->request($this->member->id, $this->third->id);
        $this->clock->advance(1000);
        $follows->request($this->third->id, $this->member->id);
        $follows->answer($this->third->id, $this->member->id, false);

        $reports = $this->reports();
        $reports->submit(new ReportSubmission(
            $this->theirs['top']->id,
            'comment',
            $this->other->id,
            $this->post2->id,
            $this->member->id,
            'spam',
            self::SECRET . ' report'
        ));
        $reports->submit(new ReportSubmission(
            $this->theirs['top']->id,
            'comment',
            $this->other->id,
            $this->post2->id,
            $this->third->id,
            'abuse'
        ));
        $reports->submit(new ReportSubmission($this->other->id, 'profile', $this->other->id, null, $this->member->id));
        $reports->submit(new ReportSubmission(
            $this->mine['top']->id,
            'comment',
            $this->member->id,
            $this->post1->id,
            $this->other->id,
            'offensive',
            'Reported by Olive'
        ));

        $this->activity($this->other, $this->member, 'reply', self::SECRET . ' alpha', $this->mine['top']);
        $this->activity($this->member, $this->other, 'reply', 'A comment by Olive', $this->theirs['top']);
        $this->activity($this->member, $this->other, 'like', 'A comment by Olive', $this->theirs['top']);
        $this->activity($this->third, $this->other, 'like', 'A comment by Olive', $this->theirs['top']);

        $this->member = $this->reload($this->member);
        $this->other = $this->reload($this->other);
        $this->third = $this->reload($this->third);
        $this->guest = $this->reload($this->guest);
    }

    /**
     * The words of the member's personal data, which no table may hold after the erasure.
     *
     * @return list<string>
     */
    protected function personalData(): array
    {
        return [
            self::SECRET,
            'zebraquill',
            'Ximena',
            'Quorndale',
            $this->member->author,
        ];
    }

    /**
     * The ids of every row the counters of the scenario cover.
     *
     * @return array{list<string>, list<string>, list<string>}
     */
    protected function counted(): array
    {
        return [
            [$this->post1->id, $this->post2->id],
            [$this->member->id, $this->other->id, $this->third->id, $this->guest->id],
            array_map(
                static fn (CommentRecord $comment): string => $comment->id,
                array_merge(array_values($this->mine), array_values($this->theirs))
            ),
        ];
    }

    protected function reload(ProfileRecord $profile): ProfileRecord
    {
        $reloaded = $this->profiles()->findById($profile->id);
        $this->assertNotNull($reloaded);

        return $reloaded;
    }

    private function titledPost(string $title, string $link): PostRecord
    {
        $post = new PostRecord(
            id: $this->ids->generate(),
            entity: substr(hash('sha256', 'post-' . $title), 0, 24),
            config: [],
            createdAt: $this->now(),
            updatedAt: $this->now(),
            title: $title,
            link: $link
        );
        $this->posts()->insert($post);

        return $post;
    }
}
