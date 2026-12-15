<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Jobs;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Jobs\JobSwitches;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * Covers the jobs' switches: on by default, only the switched-off jobs stored, unreadable values ignored.
 */
final class JobSwitchesTest extends TestCase
{
    public function testAJobIsOnUntilSwitchedOff(): void
    {
        $options = new InMemoryOptionStore();
        $switches = new JobSwitches($options);

        $this->assertTrue($switches->isEnabled('activity-purge'));

        $switches->setEnabled('activity-purge', false);
        $this->assertFalse($switches->isEnabled('activity-purge'));
        $this->assertTrue($switches->isEnabled('posts-backfill'));
        $this->assertSame(['activity-purge' => ['enabled' => false]], $options->values[OptionNames::JOBS]);
        $this->assertTrue($options->autoload[OptionNames::JOBS]);

        $switches->setEnabled('activity-purge', true);
        $this->assertTrue($switches->isEnabled('activity-purge'));
        $this->assertSame([], $options->values[OptionNames::JOBS]);
    }

    public function testUnreadableValuesCountAsOn(): void
    {
        $options = new InMemoryOptionStore();
        $switches = new JobSwitches($options);

        foreach (['broken', ['activity-purge' => 'off'], ['activity-purge' => ['enabled' => 0]]] as $stored) {
            $options->values[OptionNames::JOBS] = $stored;
            $this->assertTrue($switches->isEnabled('activity-purge'));
        }
        $options->values[OptionNames::JOBS] = 'broken';
        $switches->setEnabled('posts-backfill', false);
        $this->assertSame(['posts-backfill' => ['enabled' => false]], $options->values[OptionNames::JOBS]);
    }
}
