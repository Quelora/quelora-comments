<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin;

use Quelora\Comments\Api\Admin\Stats\ModerationAnalyticsController;
use Quelora\Comments\Api\Admin\Stats\PostStatsController;
use Quelora\Comments\Api\Admin\Stats\SiteStatsController;
use Quelora\Comments\Domain\Moderation\TokenUsage;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\Repository\Counters;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileListQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Stats\HourlyActivityQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Stats\PostStatsQuery;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use wpdb;

/**
 * The admin controllers of the statistics (specs/admin-api.md T1–T4): the dashboard, the post analytics and the
 * language models' token consumption. They only read.
 */
final class StatsRoutes
{
    /**
     * @param wpdb          $db      WordPress database access.
     * @param TableRegistry $tables  Table names of the current site.
     * @param OptionStore   $options The site's options (the token usage).
     * @param Clock         $clock   Time source.
     */
    public function __construct(
        private wpdb $db,
        private TableRegistry $tables,
        private OptionStore $options,
        private Clock $clock
    ) {
    }

    /**
     * The controllers.
     *
     * @return list<AdminController>
     */
    public function controllers(): array
    {
        $stats = new PostStatsQuery($this->db, $this->tables);
        $hours = new HourlyActivityQuery($this->db, $this->tables);
        $posts = new PostRepository($this->db, $this->tables, new Counters($this->db, $this->tables), $this->clock);

        return [
            new SiteStatsController($stats, $hours, new ProfileListQuery($this->db, $this->tables), $this->clock),
            new PostStatsController($stats, $posts, $hours, $this->clock),
            new ModerationAnalyticsController(new TokenUsage($this->options, $this->clock), $this->clock),
        ];
    }
}
