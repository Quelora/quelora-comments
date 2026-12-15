<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Extensions\Gamification;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Extensions\Gamification\Content\ContentTranslations;

/**
 * The translations of the texts an administrator writes (specs/gamification.md §3.13, decision D138): what a write
 * accepts, what a stored value reads as, and the text a reader of a language sees.
 */
final class ContentTranslationsTest extends TestCase
{
    public function testAWriteIsNormalized(): void
    {
        $this->assertSame(
            [
                'de' => ['title' => 'Erster Kommentar'],
                'es' => ['title' => 'Primer comentario', 'description' => 'Hola'],
            ],
            ContentTranslations::clean(ContentTranslations::QUEST, [
                'es' => ['description' => ' Hola ', 'title' => ' Primer comentario'],
                'fr' => ['title' => '   ', 'description' => ''],
                'it' => [],
                'ja' => null,
                'de' => ['title' => 'Erster Kommentar'],
            ]),
            'Languages in the widget order, fields in the kind order, texts trimmed, empty ones left out.'
        );
        $this->assertSame([], ContentTranslations::clean(ContentTranslations::LEVEL, []));
        $this->assertSame(
            ['zh' => ['name' => '金币', 'singularName' => '金币']],
            ContentTranslations::clean(
                ContentTranslations::CURRENCY,
                ['zh' => ['name' => '金币', 'singularName' => '金币']]
            )
        );
    }

    public function testAWriteWithAnythingUnacceptableIsRefused(): void
    {
        $cases = [
            'not an object' => 'Hola',
            'a list' => [['title' => 'Hola']],
            'an unshipped language' => ['ko' => ['title' => '안녕']],
            'a region' => ['es-AR' => ['title' => 'Hola']],
            'a language in capitals' => ['ES' => ['title' => 'Hola']],
            'texts that are not an object' => ['es' => 'Hola'],
            'an unknown field' => ['es' => ['name' => 'Hola']],
            'a text that is not a string' => ['es' => ['title' => 7]],
            'a text too long' => ['es' => ['title' => str_repeat('a', 101)]],
        ];
        foreach ($cases as $message => $value) {
            $this->assertNull(ContentTranslations::clean(ContentTranslations::QUEST, $value), $message);
        }
        $this->assertNull(ContentTranslations::clean('badge', ['es' => ['name' => 'Hola']]), 'An unknown kind.');
    }

    public function testLengthsCountAsTheBaseFieldsDo(): void
    {
        // 64 UTF-16 units: an emoji outside the BMP counts as two, as in the browser.
        $fits = str_repeat('😀', 32);
        $this->assertSame(
            ['ja' => ['name' => $fits]],
            ContentTranslations::clean(ContentTranslations::LEVEL, ['ja' => ['name' => $fits]])
        );
        $this->assertNull(ContentTranslations::clean(ContentTranslations::LEVEL, ['ja' => ['name' => $fits . 'a']]));
        $this->assertNotNull(ContentTranslations::clean(ContentTranslations::ITEM, [
            'ru' => ['name' => str_repeat('я', 191), 'description' => str_repeat('я', 1000)],
        ]));
        $this->assertNull(ContentTranslations::clean(ContentTranslations::CURRENCY, [
            'ru' => ['singularName' => str_repeat('я', 33)],
        ]));
    }

    public function testAStoredValueKeepsWhatIsAcceptable(): void
    {
        $this->assertSame(
            ['es' => ['name' => 'Semilla']],
            ContentTranslations::read(
                ContentTranslations::LEVEL,
                '{"ko":{"name":"씨앗"},"es":{"name":" Semilla ","perks":"x"},"fr":{"name":""},"de":"Keimling"}'
            )
        );
        $this->assertSame(['pt' => ['name' => 'Moedas']], ContentTranslations::read(
            ContentTranslations::CURRENCY,
            ['pt' => ['name' => 'Moedas', 'singularName' => str_repeat('x', 40)]]
        ));
        foreach ([null, '', 'not json', '[]', 7] as $stored) {
            $this->assertSame([], ContentTranslations::read(ContentTranslations::LEVEL, $stored));
        }
    }

    public function testAReaderSeesTheirLanguageOrTheBase(): void
    {
        $translations = ['es' => ['title' => 'Primer comentario', 'description' => 'Escribe uno']];
        $title = 'Primer comentario';
        $this->assertSame($title, ContentTranslations::text($translations, 'es', 'title', 'First comment'));
        $this->assertSame('First comment', ContentTranslations::text($translations, 'de', 'title', 'First comment'));
        $this->assertSame('First comment', ContentTranslations::text($translations, null, 'title', 'First comment'));

        $document = ['_id' => 'q1', 'title' => 'First comment', 'type' => 'DAILY'];
        $this->assertSame(
            ['_id' => 'q1', 'title' => 'Primer comentario', 'type' => 'DAILY', 'description' => 'Escribe uno'],
            ContentTranslations::localize(ContentTranslations::QUEST, $document, $translations, 'es'),
            'A translated description is added when the base has none.'
        );
        foreach (['de', null] as $language) {
            $this->assertSame(
                $document,
                ContentTranslations::localize(ContentTranslations::QUEST, $document, $translations, $language)
            );
        }
    }

    public function testTheObjectForAnAnswer(): void
    {
        $this->assertSame('{}', json_encode(ContentTranslations::object([])));
        $this->assertSame(
            '{"es":{"name":"Semilla"}}',
            json_encode(ContentTranslations::object(['es' => ['name' => 'Semilla']]))
        );
    }
}
