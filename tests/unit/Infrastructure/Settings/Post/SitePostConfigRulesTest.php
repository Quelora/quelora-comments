<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Settings\Post;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\Post\PostConfig;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigRules;

/**
 * Covers the save-time validator of the site's post defaults and its original messages.
 */
final class SitePostConfigRulesTest extends TestCase
{
    public function testAcceptsTheDefaults(): void
    {
        SitePostConfigRules::check(PostConfig::DEFAULTS);
        SitePostConfigRules::check([]);

        $this->addToAssertionCount(2);
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function invalid(): iterable
    {
        yield 'unknown keys' => [
            ['location' => [], 'visibility' => 'public', 'audio2' => []],
            'Invalid postConfig keys: location, audio2',
        ];
        yield 'visibility' => [['visibility' => 'secret'], 'Invalid value for visibility: secret'];
        yield 'visibility not a string' => [['visibility' => ['a', 'b']], 'Invalid value for visibility: a,b'];
        yield 'category' => [['category' => str_repeat('c', 51)], 'Category must be a string with max length 50'];
        yield 'tags not a list' => [['tags' => 'a'], 'Tags must be an array of strings with max length 30'];
        yield 'long tag' => [
            ['tags' => [str_repeat('t', 31)]],
            'Tags must be an array of strings with max length 30',
        ];
        yield 'eleven tags' => [['tags' => array_fill(0, 11, 't')], 'Maximum 10 tags allowed'];
        yield 'comment_status' => [['comment_status' => false], "'comment_status' must be a string"];
        yield 'block not an object' => [['limits' => 5], "Configuration for 'limits' must be an object"];
        yield 'block given as a list' => [['limits' => [200]], "Configuration for 'limits' must be an object"];
        yield 'unknown sub-key' => [
            ['interaction' => ['allow_view_comments' => true]],
            'Invalid sub-key in interaction: allow_view_comments',
        ];
        yield 'boolean' => [['comments' => ['allowGif' => 'yes']], "'allowGif' in comments must be a boolean"];
        yield 'negative number' => [
            ['limits' => ['comment_text' => -1]],
            "'comment_text' in limits must be a non-negative number",
        ];
        yield 'number as a string' => [
            ['editing' => ['edit_time_limit' => '5']],
            "'edit_time_limit' in editing must be a non-negative number",
        ];
        yield 'post language' => [
            ['language' => ['post_language' => 'english-uk-x']],
            "'post_language' must be a string with max length 10",
        ];
        yield 'moderation prompt' => [
            ['moderation' => ['moderation_prompt' => str_repeat('p', 201)]],
            "'moderation_prompt' must be a string with max length 200",
        ];
        yield 'schedule' => [
            ['publish_schedule' => ['scheduled_time' => 'soon']],
            "'scheduled_time' must be a valid date string",
        ];
        yield 'expiry' => [['expiration' => ['expire_at' => 0]], "'expire_at' must be a valid date string"];
        yield 'banned words' => [
            ['moderation' => ['banned_words' => ['ok', 5]]],
            'Banned words must be an array of strings with max length 50',
        ];
    }

    /**
     * @dataProvider invalid
     *
     * @param array<mixed> $postConfig
     */
    public function testRejectsWithTheOriginalMessage(array $postConfig, string $message): void
    {
        $this->expectException(InvalidSettings::class);
        $this->expectExceptionMessage($message);
        SitePostConfigRules::check($postConfig);
    }

    public function testDoesNotCheckTheLiveStartTime(): void
    {
        SitePostConfigRules::check(['liveMode' => ['startTime' => 'whenever']]);

        $this->addToAssertionCount(1);
    }
}
