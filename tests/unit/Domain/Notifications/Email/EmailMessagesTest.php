<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Notifications\Email;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Notifications\Email\EmailMessages;

/**
 * Covers the lookup of specs/services.md §16.1 on the shipped locale files, with the specs' two changes: two-letter
 * languages and escaped HTML with `<strong>` (decision D33).
 */
final class EmailMessagesTest extends TestCase
{
    private EmailMessages $messages;

    protected function setUp(): void
    {
        $this->messages = new EmailMessages(dirname(__DIR__, 5) . '/languages/quelora');
    }

    public function testAKeyInTheLanguage(): void
    {
        $this->assertSame('Nuevo comentario', $this->messages->text('comment.title', 'es'));
        $this->assertSame('Ver respuesta', $this->messages->text('email.action_view_reply', 'es'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function locales(): iterable
    {
        yield 'region with a hyphen' => ['es-AR', 'Nuevo comentario'];
        yield 'WordPress locale' => ['pt_BR', 'Novo comentário'];
        yield 'upper case' => ['FR', 'Nouveau commentaire'];
        yield 'no file' => ['auto', 'New comment'];
        yield 'empty' => ['', 'New comment'];
        yield 'a path is no language' => ['../en', 'New comment'];
    }

    /**
     * @dataProvider locales
     */
    public function testTheLanguageIsTheFirstTwoLettersAndFallsBackToEnglish(
        string $locale,
        string $expected
    ): void {
        $this->assertSame($expected, $this->messages->text('comment.title', $locale));
    }

    public function testAKeyMissingInTheLanguageComesFromEnglishThenIsTheKeyItself(): void
    {
        // The French file lacks `like.message_two` (services.md §16.3).
        $this->assertSame(' liked your post', $this->messages->text('like.message_two', 'fr', []));
        $this->assertSame('ana liked your post', $this->messages->text('like.message_two', 'fr', ['name' => 'ana']));
        $this->assertSame('missing.key', $this->messages->text('missing.key', 'es'));
        $this->assertSame('comment', $this->messages->text('comment', 'en'), 'A key that ends on an object.');
        $this->assertSame('', $this->messages->text('', 'en'));
    }

    public function testHtmlPutsBoldValuesInStrongAndEscapesEveryValue(): void
    {
        $this->assertSame(
            '<strong>a &amp; &lt;b&gt;</strong> commented on your post: &quot;x&quot; &#039;y&#039;',
            $this->messages->html('comment.message', 'en', ['name' => 'a & <b>', 'comment' => '"x" \'y\''])
        );
    }

    public function testTextKeepsValuesAsWritten(): void
    {
        $this->assertSame(
            'a & <b> commented on your post: "x"',
            $this->messages->text('comment.message', 'en', ['name' => 'a & <b>', 'comment' => '"x"'])
        );
    }

    public function testAValueIsNeverReadAsAPlaceholder(): void
    {
        $this->assertSame(
            '<strong>{comment}</strong> commented on your post: {name|bold}',
            $this->messages->html('comment.message', 'en', ['name' => '{comment}', 'comment' => '{name|bold}'])
        );
    }

    public function testUnknownVariablesStayAndUnknownBoldOnesAreEmptied(): void
    {
        $this->assertSame(' commented on your post: {comment}', $this->messages->html('comment.message', 'en'));
    }

    public function testTheMarkupOfTheLocaleStringIsKept(): void
    {
        $this->assertStringStartsWith(
            '<h3>Welcome, a&lt;i&gt;!</h3>',
            $this->messages->html('verification.message', 'en', ['name' => 'a<i>', 'verificationCode' => '123456'])
        );
    }

    public function testKnownLanguagesAreThoseWithAFile(): void
    {
        $this->assertTrue($this->messages->knows('de_DE'));
        $this->assertTrue($this->messages->knows('zh'));
        $this->assertFalse($this->messages->knows('auto'));
        $this->assertFalse($this->messages->knows('nl_NL'));
    }
}
