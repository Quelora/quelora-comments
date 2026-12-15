<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Database\Repository\Profiles;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\SettingsChange;

/**
 * Covers the key resolution and value coercion of the original `Profile.updateSettings`.
 */
final class SettingsChangeTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function keys(): iterable
    {
        yield 'plain key' => ['notifications.web', 'settings_notifications_web'];
        yield 'settings prefix' => ['settings.notifications.email', 'settings_notifications_email'];
        yield 'alias activityVisibility' => ['activityVisibility', 'settings_privacy_showActivity'];
        yield 'alias with prefix' => ['settings.privacy.activityVisibility', 'settings_privacy_showActivity'];
        yield 'alias followerApproval' => ['followerApproval', 'settings_privacy_followerApproval'];
        yield 'alias replies' => ['notifications.types.replies', 'settings_notifications_comments'];
        yield 'alias likes' => ['notifications.types.likes', 'settings_notifications_postLikes'];
        yield 'alias newFollowers' => ['notifications.types.newFollowers', 'settings_notifications_newFollowers'];
        yield 'alias newPosts' => ['notifications.types.newPosts', 'settings_notifications_newPost'];
        yield 'alias newPost' => ['notifications.types.newPost', 'settings_notifications_newPost'];
        yield 'session' => ['session.rememberSession', 'settings_session_rememberSession'];
    }

    /**
     * @dataProvider keys
     */
    public function testResolvesKeysAndAliases(string $key, string $column): void
    {
        $value = str_contains($column, 'showActivity') ? 'followers' : true;

        self::assertSame($column, SettingsChange::resolve($key, $value)->column());
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function booleans(): iterable
    {
        yield 'false' => [false, false];
        yield 'string false' => ['false', false];
        yield 'zero' => [0, false];
        yield 'string zero' => ['0', false];
        yield 'true' => [true, true];
        yield 'null is true' => [null, true];
        yield 'empty string is true' => ['', true];
        yield 'float zero is true (strict comparison in the original)' => [0.0, true];
        yield 'string FALSE is true' => ['FALSE', true];
    }

    /**
     * @dataProvider booleans
     */
    public function testCoercesBooleansLikeTheOriginal(mixed $value, bool $expected): void
    {
        self::assertSame($expected, SettingsChange::resolve('notifications.push', $value)->value);
    }

    public function testStringsAreConvertedLikeJavaScriptString(): void
    {
        self::assertSame('en', SettingsChange::resolve('interface.defaultLanguage', 'en')->value);
        self::assertSame('12', SettingsChange::resolve('interface.defaultLanguage', 12)->value);
        self::assertSame('null', SettingsChange::resolve('interface.defaultLanguage', null)->value);
        self::assertSame('true', SettingsChange::resolve('interface.defaultLanguage', true)->value);
        self::assertSame('1.5', SettingsChange::resolve('interface.defaultLanguage', 1.5)->value);
        self::assertSame('2', SettingsChange::resolve('interface.defaultLanguage', 2.0)->value);
        self::assertSame('a,,b', SettingsChange::resolve('interface.defaultLanguage', ['a', null, 'b'])->value);
        self::assertSame('[object Object]', SettingsChange::resolve('interface.defaultLanguage', ['a' => 1])->value);
    }

    public function testOnlyTheLanguageAlsoSetsTheLocale(): void
    {
        self::assertTrue(SettingsChange::resolve('settings.interface.defaultLanguage', 'en')->setsLocale());
        self::assertFalse(SettingsChange::resolve('interface.defaultTheme', 'dark')->setsLocale());
    }

    public function testUnknownKeysAreRejectedWithTheOriginalKeyInTheMessage(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid settings key: settings.notifications.sms');

        SettingsChange::resolve('settings.notifications.sms', true);
    }

    public function testOnlyTheFirstPrefixIsStripped(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid settings key: settings.settings.notifications.web');

        SettingsChange::resolve('settings.settings.notifications.web', true);
    }

    public function testShowActivityAcceptsOnlyItsValues(): void
    {
        self::assertSame('onlyme', SettingsChange::resolve('privacy.showActivity', 'onlyme')->value);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid showActivity value: nobody. must be one of everyone, followers, onlyme');
        SettingsChange::resolve('privacy.showActivity', 'nobody');
    }

    public function testThemeIsEnumValidated(): void
    {
        self::assertSame('dark', SettingsChange::resolve('interface.defaultTheme', 'dark')->value);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('`dim` is not a valid enum value for path `settings.interface.defaultTheme`');
        SettingsChange::resolve('interface.defaultTheme', 'dim');
    }
}
