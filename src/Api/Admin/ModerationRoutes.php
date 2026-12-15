<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin;

use Quelora\Comments\Api\Admin\Moderation\CommentVisibilityController;
use Quelora\Comments\Api\Admin\Moderation\HeldCommentsController;
use Quelora\Comments\Api\Admin\Moderation\ReportsController;
use Quelora\Comments\Api\Admin\Posts\PostCommentsController;
use Quelora\Comments\Api\Admin\Users\ProfileBanController;
use Quelora\Comments\Api\Admin\Users\ProfileSocialLinksController;
use Quelora\Comments\Api\Admin\Users\UserCommentsController;
use Quelora\Comments\Api\Admin\Users\UsersController;
use Quelora\Comments\Api\Public\PublicRoutes;
use Quelora\Comments\Domain\Moderation\CommentModeration;
use Quelora\Comments\Domain\Moderation\MemberBans;
use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Extensions\Events\DomainEvents;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Cache\ObjectCache;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\Repository\Audio\AudioRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\AuthorCommentsQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\PostCommentsQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Counters;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileListQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\PendingReports;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportRepository;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use wpdb;

/**
 * The admin controllers that act on what members wrote and on members (specs/admin-api.md P6, M1–M6, U1–U3): the post
 * comments view, the reports queue, hiding comments, approving held ones (plan specs/audio-comments.md §8.2), banning
 * members, and the users list with each member's statistics and comments. They write through the same repositories and
 * domain services as the public API, on the same object cache, so a moderator's change reaches readers at once
 * (decision D70).
 */
final class ModerationRoutes
{
    /**
     * @param wpdb              $db          WordPress database access.
     * @param TableRegistry     $tables      Table names of the current site.
     * @param OptionStore       $options     The site's options.
     * @param Clock             $clock       Time source.
     * @param ObjectCache       $cache       The object cache behind the versioned cache.
     * @param Transaction       $transaction Transaction around each write and its counters.
     * @param ObjectIdGenerator $ids         Ids of new rows (the report repository needs one; resolving adds none).
     * @param ExtensionPoints|null $extensions The enabled extensions' listeners of hides and unhides; null for
     *                                         none.
     * @param PublicRoutes|null    $public     The public API's writes, on this same transaction, which publish an
     *                                         approved held comment and remove recordings (plan
     *                                         specs/audio-comments.md §6); null leaves audio comments out.
     */
    public function __construct(
        private wpdb $db,
        private TableRegistry $tables,
        private OptionStore $options,
        private Clock $clock,
        private ObjectCache $cache,
        private Transaction $transaction,
        private ObjectIdGenerator $ids,
        private ?ExtensionPoints $extensions = null,
        private ?PublicRoutes $public = null
    ) {
    }

    /**
     * The controllers.
     *
     * @return list<AdminController>
     */
    public function controllers(): array
    {
        $counters = new Counters($this->db, $this->tables);
        $posts = new PostRepository($this->db, $this->tables, $counters, $this->clock);
        $comments = new CommentRepository($this->db, $this->tables, $counters, $this->transaction, $this->clock);
        $profiles = new ProfileRepository($this->db, $this->tables, $this->clock);
        $cache = new CacheService($this->cache);
        $events = $this->events($profiles);
        $moderation = new CommentModeration(
            $comments,
            $cache,
            $events,
            $this->public?->heldComments($posts, $comments, $profiles, $cache, $events),
            $this->public?->commentAudios($comments)
        );

        $controllers = [
            new PostCommentsController(
                $posts,
                new PostCommentsQuery($this->db, $this->tables),
                $comments,
                $profiles,
                new SitePostConfigStore($this->options)
            ),
            new CommentVisibilityController($comments, $posts, $moderation),
            new ProfileBanController($profiles, new MemberBans($profiles, $cache)),
            new ProfileSocialLinksController($profiles, new SocialAccountStore()),
            new UsersController(new ProfileListQuery($this->db, $this->tables)),
            new UserCommentsController(new AuthorCommentsQuery($this->db, $this->tables), $profiles, $posts),
            new ReportsController(
                new PendingReports($this->db, $this->tables),
                new ReportRepository($this->db, $this->tables, $this->transaction, $this->clock, $this->ids),
                $posts,
                $profiles,
                $comments
            ),
        ];
        if (null !== $this->public) {
            $controllers[] = new HeldCommentsController(
                $comments,
                $posts,
                $profiles,
                new AudioRepository($this->db, $this->tables, $this->ids, $this->clock),
                $moderation
            );
        }

        return $controllers;
    }

    /**
     * The domain events of the moderators' writes, on this transaction, when extensions are wired in.
     */
    private function events(ProfileRepository $profiles): ?DomainEvents
    {
        if (null === $this->extensions) {
            return null;
        }

        return DomainEvents::withProfiles($this->extensions, $this->transaction, $this->ids, $this->clock, $profiles);
    }
}
