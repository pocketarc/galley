<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Pdf;
use PocketArc\Galley\WinAnsi;

final class CombiningAccentsTest extends PaginationTestCase
{
    #[TestWith(['AEIOUaeiou', "\u{0300}", 'ÀÈÌÒÙàèìòù'])]
    #[TestWith(['AEIOUYaeiouy', "\u{0301}", 'ÁÉÍÓÚÝáéíóúý'])]
    #[TestWith(['AEIOUaeiou', "\u{0302}", 'ÂÊÎÔÛâêîôû'])]
    #[TestWith(['ANOano', "\u{0303}", 'ÃÑÕãñõ'])]
    #[TestWith(['AEIOUYaeiouy', "\u{0308}", 'ÄËÏÖÜŸäëïöüÿ'])]
    #[TestWith(['Aa', "\u{030A}", 'Åå'])]
    #[TestWith(['SZsz', "\u{030C}", 'ŠŽšž'])]
    #[TestWith(['Cc', "\u{0327}", 'Çç'])]
    public function testAllSupportedPairsPrintAsOneLetter(string $letters, string $mark, string $expected): void
    {
        $pairs = implode($mark, str_split($letters)).$mark;
        self::assertSame($expected, WinAnsi::compose($pairs));
        foreach (Font::cases() as $font) {
            self::assertSame(Pdf::html('<h2>'.$expected.'</h2>', font: $font)->output(),
                Pdf::html('<h2>'.$pairs.'</h2>', font: $font)->output(), $font->value);
        }
    }

    #[TestWith(['line-break:anywhere'])]
    #[TestWith(['word-break:break-all'])]
    #[TestWith(['overflow-wrap:anywhere'])]
    public function testTheAccentedLetterStaysTogetherAtALineBreak(string $break): void
    {
        [$page] = $this->pages('<p>ae&#x301;b</p>', 'p{font:20px Courier;width:1ch;'.$break.'}', '');
        self::assertSame(['a', "\xe9", 'b'], array_column($page, 'text'));
        self::assertSame('é', $page[1]->sourceText());
    }

    #[TestWith(['uppercase', 'cafe&#x301;', 'CAFÉ', 'café'])]
    #[TestWith(['lowercase', 'S&#x30c;KOLA', 'škola', 'ŠKOLA'])]
    #[TestWith(['capitalize', 'a&#x30A;land', 'Åland', 'åland'])]
    public function testCaseChangesPreserveTheComposedLetterForCopying(string $case, string $input, string $printed, string $source): void
    {
        [[$line]] = $this->pages($input, 'body{text-transform:'.$case.'}', '');
        self::assertSame(WinAnsi::encode($printed), $line->text);
        self::assertSame($source, $line->sourceText());
    }

    #[TestWith(['p::before{content:"cafe\301"}', '<p></p>'])]
    #[TestWith(['p::after{content:var(--v)}body{--v:"cafe\000301"}', '<p></p>'])]
    #[TestWith(['p{quotes:"e\301" "e\301"}', '<p><q>A</q></p>'])]
    #[TestWith(['p{font:20px Courier;width:6ch}p::after{content:leader("e\301")"X"}', '<p>A</p>'])]
    #[TestWith(['@page{@top-left{content:"cafe\301"}}', '<p>A</p>'])]
    public function testEscapedAccentsWorkInGeneratedText(string $css, string $body): void
    {
        $html = '<style>'.$css.'</style>'.$body;
        $expected = str_replace(['e\301', 'e\000301'], 'é', $html);
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($html)->output());
    }

    public function testAccentsInBookmarksAndRunningTitles(): void
    {
        $html = '<style>h2{bookmark-label:content(before) " " content();string-set:t content();text-transform:uppercase}'
            .'h2::before{content:"S\30C"}@page{@top-left{content:string(t)}} </style><h2>cafe&#x301;</h2>';
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('/Title <9720636166e9>', $pdf);
        self::assertStringContainsString('<636166e9> Tj', $pdf);
        self::assertSame(Pdf::html(str_replace(['S\30C', 'e&#x301;'], ['Š', 'é'], $html))->output(), $pdf);
    }

    #[TestWith(['"e\301"'])]
    #[TestWith(['e\301'])]
    public function testCounterPaddingCountsAnAccentedLetterOnce(string $symbol): void
    {
        $css = '@counter-style a{system:cyclic;symbols:'.$symbol.';pad:3 "x"}p::before{content:counter(n,a)}';
        [[$line]] = $this->pages('<p>X</p>', $css, '');
        self::assertSame('xxéX', $line->sourceText());
        foreach ([30, 31] as $number) {
            $css = '@counter-style a{system:symbolic;symbols:'.$symbol.'}p{counter-reset:n '.$number.'}'
                .'p::before{content:counter(n,a)}';
            [[$line]] = $this->pages('<p></p>', $css, '');
            self::assertSame($number === 30 ? str_repeat('é', 30) : '31', $line->sourceText());
        }
    }

    public function testAnAccentInACustomHyphenCountsAsOneLetter(): void
    {
        $css = 'p{font:20px Courier;width:3ch;hyphenate-character:"e\301"}';
        [$page] = $this->pages('<p>ab&shy;cd</p>', $css, '');
        self::assertSame(["ab\xe9", 'cd'], array_column($page, 'text'));
        self::assertSame('ab', $page[0]->sourceText());
    }

    public function testSelectorsStillDistinguishTheOriginalSpellings(): void
    {
        $body = '<p data-key="é">A</p><p data-key="e&#x301;">B</p>';
        [$page] = $this->pages($body, 'p[data-key="e\301"]{text-transform:lowercase}', '');
        self::assertSame(['A', 'b'], array_column($page, 'text'));
    }

    public function testLinkTargetsKeepTheirOriginalSpelling(): void
    {
        $body = '<nav></nav><p id="é">A</p><p id="e&#x301;">B</p>';
        [$page] = $this->pages($body, 'nav::before{content:target-text("#e\301")target-text("#é")}', '');
        self::assertSame(['BA', 'A', 'B'], array_column($page, 'text'));
    }

    #[TestWith(['<p>&#x301;</p>'])]
    #[TestWith(['<p>q&#x301;</p>'])]
    #[TestWith(['<p>e&#x301;&#x301;</p>'])]
    #[TestWith(['<p>e&shy;&#x301;</p>'])]
    #[TestWith(['<p style="white-space-collapse:discard">e &#x301;</p>'])]
    #[TestWith(['<style>p::before{content:"e\304"}</style><p>A</p>'])]
    #[TestWith(['<style>p::before{content:"e" "\301"}</style><p>A</p>'])]
    public function testUnsupportedCombinationsAreRejected(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testThePrintedAccentsMatchTheReference(): void
    {
        $path = __DIR__.'/../proof/fixtures/combining-accents-';
        $test = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($test);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($test)->output());
    }

    #[TestWith(['li::marker{content:"e\301"}'])]
    #[TestWith(['ol{list-style-type:"e\301"}'])]
    #[TestWith(['li{string-set:t "e\301"}@page{@top-left{content:string(t)}}'])]
    public function testAccentsWorkInLabelsAndMarkers(string $css): void
    {
        $html = '<style>'.$css.'</style><ol><li>Item</li></ol>';
        self::assertSame(Pdf::html(str_replace('e\301', 'é', $html))->output(), Pdf::html($html)->output());
    }

    public function testSeparateTextNodesCannotShareAnAccent(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p>e<span>&#x301;</span></p>');
    }

    public function testAccentCompositionDoesNotChangeLiteralSymbols(): void
    {
        $text = 'e´ a¨ c¸ eˆ n˜';
        [[$line]] = $this->pages($text, '', '');
        self::assertSame($text, $line->sourceText());
    }

    public function testPageLabelsUseTheComposedLetter(): void
    {
        $pdf = Pdf::html('<style>@page{@top-left{content:counter(page,symbols(cyclic "S\30C"))}}</style>X')->output();
        self::assertStringContainsString('/P <97>', $pdf);
        self::assertStringContainsString('<8a> Tj', $pdf);
    }

    #[TestWith(['h2::before{content:attr(data-label)}'])]
    #[TestWith(['h2{bookmark-label:attr(data-label)}'])]
    #[TestWith(['h2{string-set:t attr(data-label)}@page{@top-left{content:string(t)}}'])]
    public function testAccentedAttributesCanSupplyPrintedText(string $css): void
    {
        $html = '<style>'.$css.'</style><h2 data-label="cafe&#x301;">X</h2>';
        self::assertSame(Pdf::html(str_replace('e&#x301;', 'é', $html))->output(), Pdf::html($html)->output());
    }

    public function testAnAccentInTheOverflowMarkerUsesOneGlyph(): void
    {
        $css = 'p{font:20px Courier;width:3ch;white-space:nowrap;overflow:hidden;text-overflow:"e\301"}';
        [[$line]] = $this->pages('<p>abcde</p>', $css, '');
        self::assertSame(2, $line->ellipsis?->offset);
        self::assertSame("\xe9", $line->ellipsis->text);
    }

    public function testTheFirstLetterIncludesItsAccent(): void
    {
        $css = 'nav::before{content:target-text("#x",first-letter)}';
        [[$first]] = $this->pages('<nav></nav><p><span id=x>e&#x301;cole</span></p>', $css, '');
        self::assertSame('é', $first->sourceText());
    }
}
