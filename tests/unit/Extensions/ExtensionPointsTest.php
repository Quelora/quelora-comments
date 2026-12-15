<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Extensions;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Extensions\AdminScreen;
use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionJob;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Extensions\ProfileDecorator;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;
use Quelora\Comments\Tests\Unit\Doubles\RecordingExtension;
use RuntimeException;

/**
 * The extension points (specs/gamification.md §11.1): untouched input without extensions, the extensions' changes
 * in order, and a failing callback logged by class and place and skipped.
 */
final class ExtensionPointsTest extends TestCase
{
    /** @var list<string> */
    private array $log = [];

    private ExtensionPoints $points;

    protected function setUp(): void
    {
        $this->log = [];
        $this->points = new ExtensionPoints(function (string $line): void {
            $this->log[] = $line;
        });
    }

    public function testWithoutExtensionsEveryPointReturnsItsInput(): void
    {
        $body = ['a' => 1, 'configVersion' => 'x'];

        self::assertFalse($this->points->hasListeners(DomainEvent::COMMENT_CREATED));
        self::assertSame($body, $this->points->filterConfig($body));
        self::assertSame($body, $this->points->filterPageConfig($body, false));
        self::assertFalse($this->points->decorates());
        self::assertSame(200, $this->points->commentLimit(200, 7, false));
        self::assertFalse($this->points->checksGifs());
        self::assertNull($this->points->gifRefusal(7));
        self::assertSame([], $this->points->publicControllers());
        self::assertSame([], $this->points->adminControllers());
        self::assertSame([], $this->points->jobs());
        self::assertSame([], $this->points->personalData());
        self::assertSame([], $this->points->screens());
        self::assertSame([], $this->log);
    }

    public function testListenersGetTheirTypeAndTheCatchAllOnce(): void
    {
        $recorder = RecordingExtension::into($this->points);
        $likes = [];
        (new ExtensionHooks($this->points, 'other'))->on(
            DomainEvent::LIKE_ADDED,
            static function (DomainEvent $event) use (&$likes): void {
                $likes[] = $event->id;
            }
        );

        self::assertTrue($this->points->hasListeners(DomainEvent::POST_SHARED));
        $this->points->deliver($this->event('e1', DomainEvent::LIKE_ADDED));
        $this->points->deliver($this->event('e2', DomainEvent::POST_SHARED));

        self::assertSame(['e1', 'e2'], array_map(static fn (DomainEvent $e): string => $e->id, $recorder->events));
        self::assertSame(['e1'], $likes);
    }

    public function testAnUnknownEventTypeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ExtensionHooks($this->points, 'x'))->on('comment.edited', static function (): void {
        });
    }

    public function testAFailingListenerIsLoggedAndTheOthersStillRun(): void
    {
        (new ExtensionHooks($this->points, 'broken'))->on('*', static function (): void {
            throw new RuntimeException('member data that must not be logged');
        });
        $recorder = RecordingExtension::into($this->points);

        $this->points->deliver($this->event('e1', DomainEvent::COMMENT_CREATED));

        self::assertCount(1, $recorder->events);
        self::assertCount(1, $this->log);
        self::assertStringContainsString(
            'extension broken, listener of comment.created failed: RuntimeException',
            $this->log[0]
        );
        self::assertStringNotContainsString('member data', $this->log[0]);
    }

    public function testConfigFiltersRunInOrderAndAFailingOneIsSkipped(): void
    {
        $hooks = new ExtensionHooks($this->points, 'first');
        $hooks->filterConfig(static fn (array $body): array => $body + ['plugins' => ['ui' => ['a']]]);
        (new ExtensionHooks($this->points, 'broken'))->filterConfig(
            static fn (array $body): array => throw new RuntimeException()
        );
        (new ExtensionHooks($this->points, 'third'))->filterConfig(static function (array $body): array {
            $body['plugins']['ui'][] = 'b';

            return $body;
        });

        self::assertSame(['x' => 1, 'plugins' => ['ui' => ['a', 'b']]], $this->points->filterConfig(['x' => 1]));
        self::assertCount(1, $this->log);
    }

    public function testPageConfigFiltersKnowTheMode(): void
    {
        (new ExtensionHooks($this->points, 'x'))->filterPageConfig(
            static fn (array $config, bool $cloud): array => $config + ['assetBaseUrl' => $cloud ? 'cloud' : 'local']
        );

        self::assertSame(['assetBaseUrl' => 'local'], $this->points->filterPageConfig([], false));
        self::assertSame(['assetBaseUrl' => 'cloud'], $this->points->filterPageConfig([], true));
    }

    public function testDecorationsMergeInOrder(): void
    {
        $hooks = new ExtensionHooks($this->points, 'x');
        $hooks->decorateProfiles($this->decorator(['a' => ['level' => 1, 'badge' => 'old']]));
        $hooks->decorateProfiles($this->decorator(['a' => ['badge' => 'new'], 'b' => ['level' => 2]]));

        self::assertTrue($this->points->decorates());
        self::assertSame(
            ['a' => ['level' => 1, 'badge' => 'new'], 'b' => ['level' => 2]],
            $this->points->decorations(['a', 'b'])
        );
    }

    public function testTheCommentLimitIgnoresAnswersBelowOneAndFailures(): void
    {
        $seen = [];
        $hooks = new ExtensionHooks($this->points, 'x');
        $hooks->filterCommentLimit(static function (int $limit, int $userId, bool $isReply) use (&$seen): int {
            $seen[] = [$limit, $userId, $isReply];

            return $limit * 2;
        });
        $hooks->filterCommentLimit(static fn (): int => 0);
        $hooks->filterCommentLimit(static fn (): int => throw new RuntimeException());

        self::assertSame(400, $this->points->commentLimit(200, 7, true));
        self::assertSame([[200, 7, true]], $seen);
    }

    public function testTheFirstGifRefusalWins(): void
    {
        $hooks = new ExtensionHooks($this->points, 'x');
        $hooks->checkGifs(static fn (?int $userId): ?string => null);
        $hooks->checkGifs(static fn (?int $userId): ?string => null === $userId ? 'Sign in first' : null);
        $hooks->checkGifs(static fn (?int $userId): string => 'GIFs are locked');

        self::assertTrue($this->points->checksGifs());
        self::assertSame('Sign in first', $this->points->gifRefusal(null));
        self::assertSame('GIFs are locked', $this->points->gifRefusal(3));
    }

    public function testAFailingGifCheckLetsTheUserThrough(): void
    {
        (new ExtensionHooks($this->points, 'x'))->checkGifs(static fn (): ?string => throw new RuntimeException());

        self::assertNull($this->points->gifRefusal(3));
        self::assertCount(1, $this->log);
    }

    public function testJobsJoinTheQueuesTypes(): void
    {
        $registry = new JobRegistry();
        $points = new ExtensionPoints(static function (): void {
        }, $registry);
        $hooks = new ExtensionHooks($points, 'x');
        $handler = $this->handler();

        $hooks->job('x.tally', $handler, 3, ExtensionJob::HOURLY);

        self::assertSame($handler, $registry->handler('x.tally'));
        self::assertSame(3, $registry->maxAttempts('x.tally'));
        self::assertSame('quelora_comments_job_x.tally', $points->jobs()[0]->hook());
    }

    public function testAJobTypeIsTakenOnce(): void
    {
        $registry = new JobRegistry();
        $registry->register('activity-purge', $this->handler());
        $points = new ExtensionPoints(static function (): void {
        }, $registry);

        $this->expectException(InvalidArgumentException::class);
        (new ExtensionHooks($points, 'x'))->job('activity-purge', $this->handler());
    }

    public function testAnUnknownRecurrenceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ExtensionJob('x.tally', $this->handler(), 3, 'weekly');
    }

    public function testScreensKeepTheirSlugsApartFromThePluginsSections(): void
    {
        $hooks = new ExtensionHooks($this->points, 'x');
        $hooks->adminScreen(new AdminScreen('rewards', 'Rewards', AdminCapability::SETTINGS, 'https://e.test/r.js'));

        self::assertSame('rewards', $this->points->screens()[0]->slug);
        try {
            $hooks->adminScreen(new AdminScreen('rewards', 'Again', AdminCapability::CONTENT, 'https://e.test/a.js'));
            self::fail('A slug is used once.');
        } catch (InvalidArgumentException) {
            self::assertCount(1, $this->points->screens());
        }
        $this->expectException(InvalidArgumentException::class);
        new AdminScreen('settings', 'Mine', AdminCapability::SETTINGS, 'https://e.test/s.js');
    }

    public function testAScreenNeedsAModeratorOrAnAdministratorCapability(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AdminScreen('rewards', 'Rewards', 'edit_posts', 'https://e.test/r.js');
    }

    public function testTheGuardReturnsTheFallbackAndLogsThePlace(): void
    {
        $result = $this->points->guard('x', 'somewhere', static fn (): int => throw new RuntimeException(), 5);

        self::assertSame(5, $result);
        self::assertMatchesRegularExpression(
            '/^Quelora Comments: extension x, somewhere failed: RuntimeException at .+:\d+$/D',
            $this->log[0]
        );
    }

    private function event(string $id, string $type): DomainEvent
    {
        return new DomainEvent($id, $type, '2026-12-09T10:00:00.000Z');
    }

    /**
     * @param array<string, array<string, mixed>> $fields
     */
    private function decorator(array $fields): ProfileDecorator
    {
        return new class ($fields) implements ProfileDecorator {
            /**
             * @param array<string, array<string, mixed>> $fields
             */
            public function __construct(private array $fields)
            {
            }

            public function decorate(array $profileIds): array
            {
                return array_intersect_key($this->fields, array_flip($profileIds));
            }
        };
    }

    private function handler(): JobHandler
    {
        return new class implements JobHandler {
            public function handle(array $payload, Deadline $deadline): void
            {
            }
        };
    }
}
