<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Comments\Audio;

use Quelora\Comments\Domain\Comments\Refusal;

/**
 * The checks of a comment sent with a recording (plan specs/audio-comments.md §4.2, items 2–6), in order: audio
 * offered on the post, `hash` present, a WebM recording in base64 within 2 MiB, the seal, then the length. The
 * comment pipeline runs them before the spam filter and the paid providers, so a forged or overlong recording costs
 * no provider call.
 *
 * The messages and statuses of the original's thrown errors are kept (500); the new refusals use the status their
 * meaning calls for (§4.3).
 */
final class AudioCheck
{
    /** The refusal while audio is not offered on the post. */
    public const NOT_ALLOWED = 'Audio comments are not allowed for this post.';

    /** The original's message for a recording without its hash. */
    public const REQUIRED = 'Text, audio, and hash are required.';

    /** A recording that is not base64 WebM within the size limit. */
    public const INVALID = 'Invalid audio.';

    /** The original's message for a seal that does not match. */
    public const SEAL_MISMATCH = 'Invalid hash: Audio and text do not match.';

    /** 429 body when the member already has `AudioSettings::heldLimit()` audio comments waiting (plugin addition). */
    public const TOO_MANY_HELD = 'Too many of your audio comments are waiting for approval. Please try again later.';

    /**
     * The recording to store, or the refusal.
     *
     * @param mixed         $audio    The request's `audio`, not empty.
     * @param mixed         $hash     The request's `hash`.
     * @param mixed         $text     The request's `text`, as sent.
     * @param AudioSettings $settings The post's audio settings.
     */
    public static function check(mixed $audio, mixed $hash, mixed $text, AudioSettings $settings): AudioClip|Refusal
    {
        if (!$settings->offered) {
            return new Refusal(403, self::NOT_ALLOWED);
        }
        if (!is_string($audio) || !is_string($hash) || '' === $hash || !is_string($text)) {
            return new Refusal(500, self::REQUIRED);
        }
        $clip = AudioClip::parse($audio);
        if (null === $clip) {
            return new Refusal(400, self::INVALID);
        }
        if (!AudioSeal::matches($clip->base64, $text, $hash)) {
            return new Refusal(500, self::SEAL_MISMATCH);
        }
        $seconds = $clip->estimatedSeconds($settings->bitrate);
        if ($seconds > $settings->allowedSeconds()) {
            return new Refusal(500, sprintf('Audio duration (%.1fs) exceeds maximum allowed.', $seconds));
        }

        return $clip->sealed($hash);
    }

    /**
     * Whether a request's `audio` asks for an audio comment at all: absent, null and empty are a text comment.
     */
    public static function requested(mixed $audio): bool
    {
        return null !== $audio && '' !== $audio && false !== $audio;
    }
}
