<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Cloud\Admin\AdminSite;
use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\Site\Rules\ThreadRules;
use Quelora\Comments\Infrastructure\Settings\Site\ThreadSettings;

/**
 * WordPress's side of the cloud adapter's settings routes, without WordPress: fixed URLs, a settable right to the
 * settings, the local description rule without tag stripping.
 */
final class FakeAdminSite implements AdminSite
{
    public bool $manage = true;

    public bool $setupDone = false;

    public string $url = 'https://site.example.test';

    /** How many saves the cloud accepted. */
    public int $saves = 0;

    /** @var array{display: string} The local `thread` module. */
    public array $thread = [
        'display' => ThreadSettings::DRAWER,
        'inlineMaxHeight' => ThreadSettings::INLINE_MAX_HEIGHT,
    ];

    /**
     * {@inheritDoc}
     */
    public function siteUrl(): string
    {
        return $this->url;
    }

    /**
     * {@inheritDoc}
     */
    public function loginUrls(): array
    {
        return [
            'loginUrl' => $this->url . '/wp-login.php',
            'logoutUrl' => $this->url . '/wp-login.php?action=logout',
            'registrationUrl' => '',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function canManageSettings(): bool
    {
        return $this->manage;
    }

    /**
     * {@inheritDoc}
     */
    public function description(mixed $description): string
    {
        $clean = is_string($description) ? trim($description) : '';
        if ('' === $clean) {
            throw InvalidSettings::because('Valid description is required');
        }
        if (mb_strlen($clean) > 50) {
            throw InvalidSettings::because('Description cannot exceed 50 characters');
        }

        return $clean;
    }

    /**
     * {@inheritDoc}
     */
    public function text(string $text): string
    {
        return trim(strip_tags($text));
    }

    /**
     * {@inheritDoc}
     */
    public function completeSetup(): void
    {
        $this->setupDone = true;
    }

    /**
     * {@inheritDoc}
     */
    public function cloudSettingsSaved(): void
    {
        ++$this->saves;
    }

    /**
     * {@inheritDoc}
     */
    public function thread(): array
    {
        return $this->thread;
    }

    /**
     * {@inheritDoc}
     */
    public function saveThread(array $module): void
    {
        (new ThreadRules())->check($module);
        $display = $module['display'] ?? null;
        $height = $module['inlineMaxHeight'] ?? null;
        $this->thread = [
            'display' => is_string($display) ? $display : ThreadSettings::DRAWER,
            'inlineMaxHeight' => is_int($height) ? $height : ThreadSettings::INLINE_MAX_HEIGHT,
        ];
    }
}
