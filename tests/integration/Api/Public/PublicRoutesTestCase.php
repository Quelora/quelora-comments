<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public;

use Quelora\Comments\Api\Public\PublicRoutes;
use Quelora\Comments\Domain\Notifications\Email\NotificationEmailJob;
use Quelora\Comments\Domain\Notifications\Push\PushNotificationJob;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobRunner;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Contract\Harness\Fixture;
use Quelora\Comments\Tests\Integration\Infrastructure\Http\HttpTestCase;

/**
 * Serves the plugin's real public controllers, built by PublicRoutes as Plugin builds them, on the test clock and
 * the chosen object cache. Jobs they queue land in the real queue table, with the job types Plugin registers for
 * them; runJobs() runs them as the cron runner would.
 */
abstract class PublicRoutesTestCase extends HttpTestCase
{
    protected const VERSION = '9.9.9-test';

    private ?JobRegistry $jobTypes = null;

    /**
     * What extensions a test registered (specs/gamification.md §11.1); null builds the routes without any, as a site
     * with none enabled.
     */
    protected ?ExtensionPoints $extensions = null;

    /**
     * The transaction of the last request's routes, which a test's listener checks is no longer open.
     */
    protected ?Transaction $transaction = null;

    /**
     * {@inheritDoc}
     */
    protected function controllers(TableRegistry $tables): array
    {
        // The test suite runs each test in a transaction it rolls back: never commit it.
        $this->transaction = new Transaction($this->db(), true);
        $routes = $this->publicRoutes($tables, $this->transaction)->controllers();

        // As Plugin adds them: after the core's.
        return null === $this->extensions ? $routes : [...$routes, ...$this->extensions->publicControllers()];
    }

    /**
     * The public routes as Plugin builds them, on a transaction; the admin moderation routes borrow them on theirs
     * (ModerationTestCase).
     */
    protected function publicRoutes(TableRegistry $tables, Transaction $transaction): PublicRoutes
    {
        return new PublicRoutes(
            $this->db(),
            $tables,
            new WordPressOptionStore(),
            $this->clock,
            $this->backend,
            $transaction,
            ObjectIdGenerator::fromSystem(),
            new JobQueue(
                new JobRepository($this->db(), $tables),
                $this->jobTypes(),
                ObjectIdGenerator::fromSystem(),
                $this->clock
            ),
            self::VERSION,
            // Uploads in tests are files on disk, not PHP uploads: WordPress's own test action accepts them.
            'wp_handle_mock_upload',
            $this->extensions
        );
    }

    /**
     * Runs the queued jobs that are due on the test clock; returns how many ran.
     */
    protected function runJobs(): int
    {
        $tables = new TableRegistry($this->db()->prefix);

        return (new JobRunner(new JobRepository($this->db(), $tables), $this->jobTypes(), $this->clock))->run();
    }

    /**
     * The job types the public routes queue, with the handlers Plugin registers.
     */
    private function jobTypes(): JobRegistry
    {
        if (null === $this->jobTypes) {
            $this->jobTypes = new JobRegistry();
            $tables = new TableRegistry($this->db()->prefix);
            $this->jobTypes->register(
                NotificationEmailJob::TYPE,
                Plugin::notificationEmailJob($this->db(), $tables, $this->clock),
                NotificationEmailJob::MAX_ATTEMPTS
            );
            $this->jobTypes->register(
                PushNotificationJob::TYPE,
                Plugin::pushNotificationJob(
                    $this->db(),
                    $tables,
                    $this->clock,
                    new JobQueue(
                        new JobRepository($this->db(), $tables),
                        $this->jobTypes,
                        ObjectIdGenerator::fromSystem(),
                        $this->clock
                    )
                )
            );
        }

        return $this->jobTypes;
    }

    /**
     * A golden fixture of the public API, by case name (`config/ok`).
     */
    protected function fixture(string $case): Fixture
    {
        return Fixture::fromFile(dirname(__DIR__, 3) . '/contract/fixtures/public/' . $case . '.json');
    }
}
