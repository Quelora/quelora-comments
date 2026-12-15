<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Comments\Audio;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Comments\Audio\AudioCheck;
use Quelora\Comments\Domain\Comments\Audio\AudioClip;
use Quelora\Comments\Domain\Comments\Audio\AudioSeal;
use Quelora\Comments\Domain\Comments\Audio\AudioSettings;
use Quelora\Comments\Domain\Comments\Refusal;

/**
 * Covers the checks of an audio comment (plan specs/audio-comments.md §2.1, §4.2, §5, §7.2): the effective settings,
 * the recording's format and size, the seal and the length, each with the original's answers.
 */
final class AudioCheckTest extends TestCase
{
    /**
     * A WebM recording of `$bytes` bytes, base64: the EBML magic and the DocType in the header.
     */
    public static function webm(int $bytes = 2000): string
    {
        $header = "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\x82\x84webm";

        return base64_encode($header . str_repeat("\x00", max(0, $bytes - strlen($header))));
    }

    private static function on(int $seconds = 60, int $bitrate = 16000): AudioSettings
    {
        return new AudioSettings(true, true, $seconds, $bitrate);
    }

    public function testTheSiteSwitchIsOffByDefaultAndAPostCanOnlyNarrowIt(): void
    {
        $this->assertFalse(AudioSettings::site([])->offered);
        $this->assertFalse(AudioSettings::site([])->transcription);
        $this->assertSame(60, AudioSettings::site([])->maxSeconds);
        $this->assertSame(16000, AudioSettings::site([])->bitrate);

        $site = ['audio' => ['save_comment_audio' => true, 'enable_mic_transcription' => false]];
        $post = ['audio' => [
            'save_comment_audio' => true,
            'enable_mic_transcription' => true,
            'max_recording_seconds' => 30,
            'bitrate' => 24000,
        ]];
        $settings = AudioSettings::forPost($site, $post);
        $this->assertTrue($settings->offered);
        // Transcription off for the site is off for every post.
        $this->assertFalse($settings->transcription);
        $this->assertSame(30, $settings->maxSeconds);
        $this->assertSame(24000, $settings->bitrate);

        $this->assertFalse(AudioSettings::forPost(['audio' => ['save_comment_audio' => false]], $post)->offered);
        $this->assertFalse(
            AudioSettings::forPost($site, ['audio' => ['save_comment_audio' => false]])->offered
        );
    }

    public function testValuesOutsideTheSafeRangesAreReadAsTheDefaults(): void
    {
        $settings = AudioSettings::forPost(
            ['audio' => ['save_comment_audio' => true]],
            ['audio' => [
                'save_comment_audio' => true,
                'max_recording_seconds' => 0,
                'bitrate' => 1000000,
            ]]
        );
        $this->assertSame(60, $settings->maxSeconds);
        $this->assertSame(16000, $settings->bitrate);
        $this->assertSame(72.0, $settings->allowedSeconds());
        $this->assertSame(
            [
                'save_comment_audio' => true,
                'enable_mic_transcription' => false,
                'max_recording_seconds' => 60,
                'bitrate' => 16000,
            ],
            $settings->forWidget()
        );
    }

    public function testOnlyStrictBase64WebmUpToTwoMebibytesIsARecording(): void
    {
        $audio = self::webm();
        $clip = AudioClip::parse($audio);
        $this->assertNotNull($clip);
        $this->assertSame(2000, $clip->bytes);
        $this->assertSame($audio, AudioClip::parse('data:audio/webm;codecs=opus;base64,' . $audio)?->base64);

        $this->assertNull(AudioClip::parse(''));
        $this->assertNull(AudioClip::parse(123));
        $this->assertNull(AudioClip::parse('not base64!'));
        $this->assertNull(AudioClip::parse(substr($audio, 0, 10) . "\n" . substr($audio, 10)));
        $this->assertNull(AudioClip::parse(base64_encode('<html><script>alert(1)</script></html>')));
        $this->assertNull(AudioClip::parse(base64_encode("\x1A\x45\xDF\xA3" . str_repeat('x', 100))));
        $this->assertNull(AudioClip::parse('data:text/html;base64,' . $audio));
        $this->assertNull(AudioClip::parse(self::webm(AudioClip::MAX_BYTES + 1)));
        $this->assertNotNull(AudioClip::parse(self::webm(AudioClip::MAX_BYTES)));
    }

    public function testTheSealBindsTheRecordingToTheTextAsSent(): void
    {
        $audio = self::webm();
        $hash = sha1($audio . 'Hello');
        $this->assertSame($hash, AudioSeal::of($audio, 'Hello'));
        $this->assertTrue(AudioSeal::matches($audio, 'Hello', $hash));
        $this->assertTrue(AudioSeal::matches($audio, 'Hello', strtoupper($hash)));
        $this->assertFalse(AudioSeal::matches($audio, 'Hello ', $hash));
        $this->assertFalse(AudioSeal::matches($audio, 'Hello', substr($hash, 1)));
        $this->assertFalse(AudioSeal::matches($audio, 'Hello', ['x']));
    }

    public function testTheChecksAnswerAsTheOriginalInTheirOrder(): void
    {
        $audio = self::webm(16000);
        $hash = sha1($audio . 'Hi');

        $this->assertEquals(
            new Refusal(403, AudioCheck::NOT_ALLOWED),
            AudioCheck::check($audio, $hash, 'Hi', new AudioSettings(false, false, 60, 16000))
        );
        $this->assertEquals(new Refusal(500, AudioCheck::REQUIRED), AudioCheck::check($audio, null, 'Hi', self::on()));
        $this->assertEquals(new Refusal(500, AudioCheck::REQUIRED), AudioCheck::check(['x'], $hash, 'Hi', self::on()));
        $this->assertEquals(new Refusal(400, AudioCheck::INVALID), AudioCheck::check('abc', $hash, 'Hi', self::on()));
        $this->assertEquals(
            new Refusal(500, AudioCheck::SEAL_MISMATCH),
            AudioCheck::check($audio, $hash, 'Hi!', self::on())
        );
        // 16000 bytes at 16 kbit/s are 8 s: allowed up to 1.2 × the maximum.
        $this->assertInstanceOf(AudioClip::class, AudioCheck::check($audio, $hash, 'Hi', self::on(7)));
        $this->assertEquals(
            new Refusal(500, 'Audio duration (8.0s) exceeds maximum allowed.'),
            AudioCheck::check($audio, $hash, 'Hi', self::on(6))
        );

        $clip = AudioCheck::check($audio, strtoupper($hash), 'Hi', self::on());
        $this->assertInstanceOf(AudioClip::class, $clip);
        $this->assertSame($hash, $clip->seal);
        $this->assertTrue(AudioCheck::requested($audio));
        $this->assertFalse(AudioCheck::requested(null));
        $this->assertFalse(AudioCheck::requested(''));
    }
}
