<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Extensions\Gamification;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Extensions\Gamification\Content\ReaderLanguage;

/**
 * The language a member reads gamification texts in (specs/gamification.md §5.1, decision D138).
 */
final class ReaderLanguageTest extends TestCase
{
    public function testTheWidgetsLanguageThenTheLocaleThenTheSites(): void
    {
        $this->assertSame('he', ReaderLanguage::pick('he', 'en', 'fr'));
        $this->assertSame('es', ReaderLanguage::pick('es_AR', 'en', 'fr'), 'A region names its language.');
        $this->assertSame('pt', ReaderLanguage::pick('pt-BR', null, 'fr'));
        $this->assertSame('ja', ReaderLanguage::pick('auto', 'ja', 'fr'), '`auto` names no language.');
        $this->assertSame('ja', ReaderLanguage::pick('ko', 'ja_JP', 'fr'), 'A language the widget does not ship.');
        $this->assertSame('fr', ReaderLanguage::pick(null, null, 'fr'));
        $this->assertSame('fr', ReaderLanguage::pick('', 'xx', 'fr'));
        $this->assertSame('en', ReaderLanguage::pick(null, null, 'ko'), 'The widget fallback.');
    }
}
