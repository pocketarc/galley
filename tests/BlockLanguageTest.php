<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BlockLanguageTest extends TestCase
{
    private static function tags(string $pdf): array
    {
        preg_match_all('~^(\d+) 0 obj\n\(([a-zA-Z0-9-]*)\)\nendobj$~m', $pdf, $strings);
        $languages = array_combine($strings[1], $strings[2]);
        preg_match_all('~/Type /StructElem /S /(H[1-6]|P) /P \d+ 0 R(?: /Lang (?:\(([^()]*)\)|(\d+) 0 R))? /K ~',
            $pdf, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        return array_map(static fn (array $tag) => [$tag[1], $tag[3] === null ? $tag[2] : $languages[$tag[3]]], $matches);
    }

    public function testASectionChangesThePrintedLettersAndTaggedLanguageAcrossPages(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/block-languages-print.html');
        self::assertIsString($html);
        $flow = Flow::read($html, new Paper());
        self::assertSame('en', $flow->language);
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertCount(2, $pages);
        self::assertSame(['Ijs', 'IJs', 'Ijzer'], array_column($pages[0], 'text'));
        self::assertSame(['IJzer', 'Ijs', 'Ijzer'], array_column($pages[1], 'text'));
        self::assertSame(['ijs', 'ijs', 'ijzer'], array_column($pages[0], 'original'));
        self::assertSame(['ijzer', 'ijs', 'ijzer'], array_column($pages[1], 'original'));

        $pdf = Pdf::html($html)->output();
        self::assertMatchesRegularExpression('~/Type /Catalog [^\n]*?/Lang \(en\)~', $pdf);
        self::assertSame([
            ['P', null], ['H2', 'nl-NL'], ['P', ''], ['P', 'nl-NL'], ['P', null], ['P', null],
        ], self::tags($pdf));
        self::assertStringContainsString('/Title <'.bin2hex('ijs').'>', $pdf);
    }

    public function testLanguageSelectorsPreserveTheDocumentAndBlockLanguages(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/language-selectors-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html)->output();

        self::assertMatchesRegularExpression('~/Type /Catalog [^\n]*?/Lang \(en\)~', $pdf);
        self::assertSame([
            ['H1', null], ['P', 'fr-Latn-CA'], ['P', ''], ['P', 'nl-NL'], ['P', null],
        ], self::tags($pdf));
    }

    public function testBodyLanguageDoesNotSetTheDocumentDefault(): void
    {
        $html = '<body LANG="fr&#45;CA">Bonjour<h1 lang=en>Orders</h1><p>Bonjour</p></body>';
        $pdf = Pdf::html($html)->output();
        self::assertDoesNotMatchRegularExpression('~/Type /Catalog [^\n]*?/Lang~', $pdf);
        self::assertSame([['P', 'fr-CA'], ['H1', 'en'], ['P', 'fr-CA']], self::tags($pdf));
    }

    public function testNestedBlocksRestoreTheSurroundingLanguageForAnonymousParagraphs(): void
    {
        $html = '<html lang=en><body lang=fr><main>Bonjour<article lang=nl>ijs'
            .'<div lang="">Ink<section lang=EN>Books</section>Paper</div>ijzer</article>Bonjour</main></body>';
        self::assertSame([
            ['P', 'fr'], ['P', 'nl'], ['P', ''], ['P', null], ['P', ''], ['P', 'nl'], ['P', 'fr'],
        ], self::tags(Pdf::html($html)->output()));
    }

    public function testOnlyOneLanguageEntryIsNeededForAParagraphThatSpansThreeSheets(): void
    {
        $html = '<html lang=en><style>@page {size:140px 40px; margin:10px}</style>'
            .'<section lang=fr><p>Bonjour<br>Bonjour<br>Bonjour</p></section>';
        $pdf = Pdf::html($html);
        self::assertCount(3, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame([['P', 'fr']], self::tags($bytes));
        self::assertSame(1, substr_count($bytes, '/Lang (fr)'));
        self::assertSame(3, substr_count($bytes, '/Type /MCR'));
    }

    public function testEquivalentDefaultsDoNotChangeThePdf(): void
    {
        $plain = '<html lang="en-GB"><body><p>Books</p></body>';
        $redundant = '<html lang="en-GB"><body lang="EN-gb"><p lang="en-gb">Books</p></body>';
        self::assertSame(Pdf::html($plain)->output(), Pdf::html($redundant)->output());
        self::assertSame(Pdf::html('<p>Paper</p>')->output(), Pdf::html('<p lang="">Paper</p>')->output());
    }

    public function testAnExplicitLanguageCanAllowAnAsciiCaseChangeInATurkishDocument(): void
    {
        $html = '<html lang=tr><body style="text-transform:capitalize"><p lang=en>ijs</p><p lang="">ijs</p></body>';
        [$page] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['Ijs', 'Ijs'], array_column($page, 'text'));
        self::assertSame([['P', 'en'], ['P', '']], self::tags(Pdf::html($html)->output()));
    }

    #[TestWith(['<section lang=tr><p style="text-transform:uppercase">izmir</p></section>'])]
    #[TestWith(['<body lang=az><h1 style="text-transform:lowercase">Ink</h1></body>'])]
    #[TestWith(['<body lang=en_US>Books</body>'])]
    #[TestWith(['<p lang="fr&#41;">Bonjour</p>'])]
    #[TestWith(['<h1 lang="en-">Orders</h1>'])]
    #[TestWith(['<section lang="en--GB"></section>'])]
    #[TestWith(['<div hidden><p lang="en_US">Books</p></div>'])]
    #[TestWith(['<p style="display:none" lang="a">Books</p>'])]
    #[TestWith(['<span hidden lang=nl_NL>ijs</span>'])]
    #[TestWith(['<br lang=en>'])]
    public function testInvalidLanguagesUnsupportedElementsAndNonAsciiChangesFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testBlockLanguageTagsMustFitInOnePdfString(): void
    {
        $tag = 'eng'.str_repeat('-a', 32766);
        $pdf = Pdf::html('<p lang="'.$tag.'">Ink</p>')->output();
        self::assertSame([['P', $tag]], self::tags($pdf));
        self::assertStringContainsString('/Lang ('.$tag.')', $pdf);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<div hidden lang="'.$tag.'a"></div>');
    }

    public function testParagraphsAcrossPagesShareOneLongInheritedLanguageString(): void
    {
        $tag = 'eng'.str_repeat('-a', 32766);
        $html = '<body lang="'.$tag.'">'.str_repeat('<p>Text</p>', 100);
        $document = Pdf::html($html);
        self::assertGreaterThan(1, count($document->papers));
        $pdf = $document->output();

        self::assertLessThan(2 * strlen($tag), strlen($pdf));
        self::assertSame(1, substr_count($pdf, $tag));
        self::assertSame(array_fill(0, 100, ['P', $tag]), self::tags($pdf));
    }

    public function testShortLanguageTagsStayInlineEvenWhenManyParagraphsShareThem(): void
    {
        $pdf = Pdf::html('<body lang=fr>'.str_repeat('<p>Text</p>', 100))->output();
        self::assertSame(100, substr_count($pdf, '/Lang (fr)'));
    }

    public function testSharedLanguageStringsRespectOverridesAndExplicitClearing(): void
    {
        $first = 'nl'.str_repeat('-a', 50);
        $second = 'fr'.str_repeat('-b', 50);
        $html = '<html lang=en><body lang="'.$first.'"><h1>Orders</h1>'
            .'<section lang="'.$second.'"><p>One</p><p lang="">Two</p><p>Three</p></section>'
            .'<p lang=EN>Four</p><p>Five</p></body>';
        $pdf = Pdf::html($html)->output();

        self::assertSame(1, substr_count($pdf, $first));
        self::assertSame(1, substr_count($pdf, $second));
        self::assertSame([
            ['H1', $first], ['P', $second], ['P', ''], ['P', $second], ['P', null], ['P', $first],
        ], self::tags($pdf));
    }

    public function testLayoutRetryPreservesTheLanguageOfEachBlock(): void
    {
        $html = '<html lang=en><body lang=nl><section style="break-inside:avoid; text-transform:capitalize">'
            .'<p>ijs</p><p lang=en>ijs</p></section>';
        $retry = Flow::read($html, new Paper())->withoutAvoidance();
        self::assertNotNull($retry);
        [$page] = iterator_to_array(TextLayout::pages($retry));
        self::assertSame(['IJs', 'Ijs'], array_column($page, 'text'));
        self::assertSame('nl', $page[0]->language?->tag);
        self::assertSame('en', $page[1]->language?->tag);
    }
}
