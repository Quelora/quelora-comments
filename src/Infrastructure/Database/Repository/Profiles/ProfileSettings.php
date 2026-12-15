<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Profiles;

use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Row;

/**
 * The `settings_*` columns of a profile (specs/data-model.md §4.1), with the Mongo defaults, except `push`: Web Push
 * is opt-in in the plugin (decision D141), so a new member has it off until they turn it on in the widget.
 *
 * @immutable
 */
final class ProfileSettings
{
    /** @var list<string> */
    public const SHOW_ACTIVITY = ['everyone', 'followers', 'onlyme'];

    /** @var list<string> */
    public const THEMES = ['light', 'dark', 'system'];

    public function __construct(
        public bool $notificationsWeb = true,
        public bool $notificationsEmail = true,
        public bool $notificationsPush = false,
        public bool $notificationsNewFollowers = true,
        public bool $notificationsPostLikes = true,
        public bool $notificationsComments = true,
        public bool $notificationsNewPost = true,
        public bool $privacyFollowerApproval = true,
        public string $privacyShowActivity = 'everyone',
        public string $interfaceDefaultLanguage = 'es',
        public string $interfaceDefaultTheme = 'system',
        public bool $sessionRememberSession = true
    ) {
        Guard::oneOf('settings_privacy_showActivity', $privacyShowActivity, self::SHOW_ACTIVITY);
        Guard::oneOf('settings_interface_defaultTheme', $interfaceDefaultTheme, self::THEMES);
    }

    /**
     * Reads the settings columns of a `SELECT *` row.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            notificationsWeb: Row::bool($row, 'settings_notifications_web'),
            notificationsEmail: Row::bool($row, 'settings_notifications_email'),
            notificationsPush: Row::bool($row, 'settings_notifications_push'),
            notificationsNewFollowers: Row::bool($row, 'settings_notifications_newFollowers'),
            notificationsPostLikes: Row::bool($row, 'settings_notifications_postLikes'),
            notificationsComments: Row::bool($row, 'settings_notifications_comments'),
            notificationsNewPost: Row::bool($row, 'settings_notifications_newPost'),
            privacyFollowerApproval: Row::bool($row, 'settings_privacy_followerApproval'),
            privacyShowActivity: Row::string($row, 'settings_privacy_showActivity'),
            interfaceDefaultLanguage: Row::string($row, 'settings_interface_defaultLanguage'),
            interfaceDefaultTheme: Row::string($row, 'settings_interface_defaultTheme'),
            sessionRememberSession: Row::bool($row, 'settings_session_rememberSession')
        );
    }

    /**
     * The columns and values to store.
     *
     * @return array<string, bool|string>
     */
    public function toColumns(): array
    {
        return [
            'settings_notifications_web' => $this->notificationsWeb,
            'settings_notifications_email' => $this->notificationsEmail,
            'settings_notifications_push' => $this->notificationsPush,
            'settings_notifications_newFollowers' => $this->notificationsNewFollowers,
            'settings_notifications_postLikes' => $this->notificationsPostLikes,
            'settings_notifications_comments' => $this->notificationsComments,
            'settings_notifications_newPost' => $this->notificationsNewPost,
            'settings_privacy_followerApproval' => $this->privacyFollowerApproval,
            'settings_privacy_showActivity' => $this->privacyShowActivity,
            'settings_interface_defaultLanguage' => $this->interfaceDefaultLanguage,
            'settings_interface_defaultTheme' => $this->interfaceDefaultTheme,
            'settings_session_rememberSession' => $this->sessionRememberSession,
        ];
    }
}
