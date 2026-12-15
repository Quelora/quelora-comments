<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Comments\Audio;

/**
 * The audio settings that apply to a post (plan specs/audio-comments.md §2.1): the original's `postConfig.audio`
 * block, the site's post defaults with each post's own values over them (decision D19).
 *
 * The site's `save_comment_audio` is the site switch: audio is offered on a post only when it is on and the post's
 * effective value is true, and transcription only when audio is offered, the site's transcription is on and the
 * post's is true. A post can narrow the site's choice, never widen it. Numbers outside the ranges the admin app
 * offers are read as the defaults, so a value imported from elsewhere cannot lift the size bound (§7.2).
 *
 * @immutable
 */
final class AudioSettings
{
    /** Longest recording when none or an invalid one is set, seconds (the original's default). */
    public const DEFAULT_SECONDS = 60;

    /** The longest recording a site may allow, seconds. */
    public const MAX_SECONDS = 300;

    /** The recording bitrate when none or an invalid one is set, bits per second (the original's default). */
    public const DEFAULT_BITRATE = 16000;

    /** The bitrates the settings accept, bits per second. */
    public const MIN_BITRATE = 8000;

    public const MAX_BITRATE = 64000;

    /** Audio comments one member may have waiting for a moderator at a time (filter `quelora_comments_audio_held_limit`). */
    public const HELD_LIMIT = 5;

    /**
     * @param bool $offered       Audio comments are offered (the site switch and the post's own value).
     * @param bool $transcription The browser transcribes the recording.
     * @param int  $maxSeconds    Longest recording, 1–300 seconds.
     * @param int  $bitrate       Recording bitrate, 8000–64000 bits per second.
     */
    public function __construct(
        public bool $offered,
        public bool $transcription,
        public int $maxSeconds,
        public int $bitrate
    ) {
    }

    /**
     * The site's own values, from its post defaults (`SitePostConfigStore::current()`).
     *
     * @param array<mixed> $siteDefaults
     */
    public static function site(array $siteDefaults): self
    {
        $audio = self::block($siteDefaults);
        $offered = true === ($audio['save_comment_audio'] ?? null);

        return new self(
            $offered,
            $offered && true === ($audio['enable_mic_transcription'] ?? null),
            self::seconds($audio['max_recording_seconds'] ?? null),
            self::bitrate($audio['bitrate'] ?? null)
        );
    }

    /**
     * The values for one post: the site's switches and the post's effective configuration (EffectivePostConfig).
     *
     * @param array<mixed> $siteDefaults The site's post defaults.
     * @param array<mixed> $effective    The post's effective configuration.
     */
    public static function forPost(array $siteDefaults, array $effective): self
    {
        $site = self::site($siteDefaults);
        $audio = self::block($effective);
        $offered = $site->offered && true === ($audio['save_comment_audio'] ?? null);

        return new self(
            $offered,
            $offered && $site->transcription && true === ($audio['enable_mic_transcription'] ?? null),
            self::seconds($audio['max_recording_seconds'] ?? null),
            self::bitrate($audio['bitrate'] ?? null)
        );
    }

    /**
     * The `audio` object the widget reads: `/config` adds `show_mic_button` (WidgetConfig), the stats `config` uses
     * it as is (§3).
     *
     * @return array{save_comment_audio: bool, enable_mic_transcription: bool, max_recording_seconds: int, bitrate: int}
     */
    public function forWidget(): array
    {
        return [
            'save_comment_audio' => $this->offered,
            'enable_mic_transcription' => $this->transcription,
            'max_recording_seconds' => $this->maxSeconds,
            'bitrate' => $this->bitrate,
        ];
    }

    /**
     * The longest length a recording may have, with the original's 20% tolerance, seconds.
     */
    public function allowedSeconds(): float
    {
        return $this->maxSeconds * 1.2;
    }

    /**
     * @param array<mixed> $config
     * @return array<mixed>
     */
    private static function block(array $config): array
    {
        $audio = $config['audio'] ?? null;

        return is_array($audio) ? $audio : [];
    }

    private static function seconds(mixed $value): int
    {
        if (!is_int($value) && !is_float($value)) {
            return self::DEFAULT_SECONDS;
        }
        $seconds = (int) floor($value);

        return $seconds >= 1 && $seconds <= self::MAX_SECONDS ? $seconds : self::DEFAULT_SECONDS;
    }

    private static function bitrate(mixed $value): int
    {
        if (!is_int($value) && !is_float($value)) {
            return self::DEFAULT_BITRATE;
        }
        $bitrate = (int) floor($value);

        return $bitrate >= self::MIN_BITRATE && $bitrate <= self::MAX_BITRATE ? $bitrate : self::DEFAULT_BITRATE;
    }

    /**
     * How many audio comments one member may have waiting for a moderator: a recording is up to 2 MiB and is kept
     * until a moderator decides, so a member cannot fill the database with held recordings (security review S-35).
     * At least 1.
     */
    public static function heldLimit(): int
    {
        $limit = apply_filters('quelora_comments_audio_held_limit', self::HELD_LIMIT);

        return is_int($limit) ? max(1, $limit) : self::HELD_LIMIT;
    }
}
