<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation\Akismet;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Comments\CommentSender;
use Quelora\Comments\Domain\Moderation\Akismet\AkismetSpamFilter;
use Quelora\Comments\Tests\Unit\Doubles\FakeAkismet;

/**
 * Akismet's check of new comments and replies: nothing is asked without the plugin or its key, the request carries
 * what Akismet sends for a native comment, `true` is spam, and anything that is not a verdict fails open with a log
 * line that names no text, author or key.
 */
final class AkismetSpamFilterTest extends TestCase
{
    private const KEY = 'secret-akismet-key';

    private const TEXT = 'Private words of the author';

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        FakeAkismet::reset();
        FakeAkismet::$key = self::KEY;
        FakeAkismet::$answer = [['content-type' => 'text/plain'], 'false'];
    }

    private function filter(bool $testMode = false, string $akismet = FakeAkismet::class): AkismetSpamFilter
    {
        return new AkismetSpamFilter(
            $akismet,
            static fn (int $userId): string => 7 === $userId ? 'Synthetic Writer' : '',
            static fn (): array => [
                'blog' => 'https://example.test',
                'blog_lang' => 'es_ES',
                'blog_charset' => 'UTF-8',
            ],
            static fn (): bool => $testMode,
            function (string $line): void {
                $this->log[] = $line;
            }
        );
    }

    private static function sender(): CommentSender
    {
        return new CommentSender(7, '192.0.2.10', 'Synthetic Browser/1.0', 'https://example.test/a-post/');
    }

    private function check(bool $isReply = false, ?string $permalink = 'https://example.test/a-post/'): bool
    {
        return $this->filter()->isSpam(self::TEXT, $isReply, $permalink, self::sender());
    }

    /**
     * The parameters of the only request sent.
     *
     * @return array<string, mixed>
     */
    private static function sentParameters(): array
    {
        self::assertCount(1, FakeAkismet::$requests);
        self::assertSame('comment-check', FakeAkismet::$requests[0][1]);
        parse_str(FakeAkismet::$requests[0][0], $parameters);

        return $parameters;
    }

    public function testWithoutThePluginNothingIsAsked(): void
    {
        $filter = $this->filter(false, 'Quelora\\Comments\\Tests\\Unit\\Doubles\\MissingAkismet');

        $this->assertFalse($filter->isSpam(self::TEXT, false, null, self::sender()));
        $this->assertSame([], FakeAkismet::$requests);
        $this->assertSame([], $this->log);
    }

    public function testWithoutAKeyNothingIsAsked(): void
    {
        foreach ([null, '', '  ', false] as $key) {
            FakeAkismet::$key = $key;
            $this->assertFalse($this->check());
        }

        $this->assertSame([], FakeAkismet::$requests);
        $this->assertSame([], $this->log);
    }

    public function testTrueIsSpamAndTheRequestCarriesWhatAkismetSendsForANativeComment(): void
    {
        FakeAkismet::$answer = [['content-type' => 'text/plain', 'x-akismet-pro-tip' => 'discard'], 'true'];

        $this->assertTrue($this->check());
        $this->assertSame(
            [
                'blog' => 'https://example.test',
                'user_ip' => '192.0.2.10',
                'user_agent' => 'Synthetic Browser/1.0',
                'referrer' => 'https://example.test/a-post/',
                'permalink' => 'https://example.test/a-post/',
                'comment_type' => 'comment',
                'comment_author' => 'Synthetic Writer',
                'comment_content' => self::TEXT,
                'blog_lang' => 'es_ES',
                'blog_charset' => 'UTF-8',
            ],
            self::sentParameters()
        );
        $this->assertStringNotContainsString(self::KEY, FakeAkismet::$requests[0][0], 'Akismet adds its key.');
        $this->assertSame([], $this->log);
    }

    public function testFalseIsNotSpam(): void
    {
        $this->assertFalse($this->check());
        $this->assertCount(1, FakeAkismet::$requests);
        $this->assertSame([], $this->log);
    }

    public function testAReplyIsSentAsAReplyAndTestModeAddsIsTest(): void
    {
        $this->assertFalse($this->filter(true)->isSpam(self::TEXT, true, null, self::sender()));

        $parameters = self::sentParameters();
        $this->assertSame('reply', $parameters['comment_type']);
        $this->assertSame('true', $parameters['is_test']);
        $this->assertArrayNotHasKey('permalink', $parameters, 'No post address, no permalink.');
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function noVerdicts(): iterable
    {
        yield 'network error (Akismet answers two empty strings)' => [['', ''], 'No answer from Akismet.'];
        yield 'rejected key' => [
            [['x-akismet-debug-help' => 'We were unable to verify your API key.'], 'invalid'],
            'Unexpected answer from Akismet: We were unable to verify your API key.',
        ];
        yield 'answer that is not a verdict' => [[[], self::TEXT], 'Unexpected answer from Akismet.'];
        yield 'not an answer at all' => [null, 'Unexpected answer from Akismet.'];
    }

    /**
     * @dataProvider noVerdicts
     */
    public function testWithoutAVerdictTheTextPassesAndTheFailureIsLogged(mixed $answer, string $failure): void
    {
        FakeAkismet::$answer = $answer;

        $this->assertFalse($this->check());
        $this->assertSame(['Quelora Comments: Akismet gave no verdict, comment accepted. ' . $failure], $this->log);
    }

    public function testAnErrorOfThePluginFailsOpen(): void
    {
        FakeAkismet::$throws = true;

        $this->assertFalse($this->check());
        $this->assertSame(
            [
                'Quelora Comments: Akismet gave no verdict, comment accepted. '
                . 'The Akismet plugin failed (RuntimeException).',
            ],
            $this->log
        );
    }
}
