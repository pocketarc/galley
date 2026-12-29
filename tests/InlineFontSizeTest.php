<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InlineFontSizeTest extends PaginationTestCase
{
    public function testMixedSizesFitExactlyAndTheSecondLineReturnsToNormal(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/inline-font-size-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['ABCD', 0, 18], ['EFGHIJ', 0, 34]]], $this->lines($pages));
        [[$first, $second]] = $pages;
        self::assertSame([1 => 20, 3 => 10], $first->sizeChanges);
        self::assertSame([1 => Font::CourierBold, 3 => Font::Courier], $first->fontChanges);
        self::assertSame(10, $second->fontSizePx);
        self::assertSame([], $second->sizeChanges);
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, '/S /P '));
        self::assertSame(2, substr_count($pdf, ' Tm '));
        self::assertStringContainsString('/F3 15.00 Tf <4243> Tj', $pdf);
        self::assertStringContainsString('/F1 7.50 Tf <44> Tj', $pdf);
    }

    #[TestWith(['normal', 18, 25])]
    #[TestWith(['1.5', 21, 30])]
    #[TestWith(['150%', 13, 18])]
    #[TestWith(['1.5em', 13, 18])]
    #[TestWith(['15px', 13, 18])]
    public function testLineHeightUsesTheLargestAscentAndDescent(string $height, int $above, int $heightPx): void
    {
        $css = 'p {font:10px/'.$height.' monospace} span {font-size:2em}';
        [[$first, $next]] = $this->pages('<p><span>A</span><br>B</p>', $css, '@page {margin:0}');
        self::assertSame(20, $first->fontSizePx);
        self::assertSame($above, $first->baselinePx);
        self::assertSame($heightPx, $next->baselinePx - $next->baselineOffsetPx);
    }

    #[TestWith(['<span><i>A</i></span>'])]
    #[TestWith(['A<span></span>'])]
    #[TestWith(['A<wbr><span></span>'])]
    #[TestWith(['<span><br></span>'])]
    #[TestWith(["<span>\n</span>"])]
    public function testAnInlineBoxCanContributeHeightWithoutItsOwnGlyphs(string $body): void
    {
        [[$first, $next]] = $this->pages('<p>'.$body.'</p><p>B</p>',
            'span {font-size:32px;white-space:pre-line} i {font-size:8px}', '@page {margin:0}');
        self::assertSame(28, $first->baselinePx);
        self::assertSame(54, $next->baselinePx);
    }

    #[TestWith(['<p>A<span> </span></p><p>C</p>', false])]
    #[TestWith(['<p>A<span> </span>C</p>', true])]
    #[TestWith(['<p>A<span>   </span><br>C</p>', true])]
    public function testATrimmedSpaceKeepsItsInlineHeight(string $body, bool $spaceAfter): void
    {
        $css = '@page {size:10px 40px; margin:0} span {line-height:40px}';
        $pages = $this->pages($body, $css, '');
        self::assertSame([[['A', 0, 24]], [['C', 0, 14]]], $this->lines($pages));
        self::assertSame($spaceAfter, $pages[0][0]->spaceAfter);
        $this->assertPdfPages($css, $body, ['A', 'C']);
    }

    #[TestWith(['A<span> B</span>'])]
    #[TestWith(['A<span> <span>B</span></span>'])]
    #[TestWith(['A <span> B</span>'])]
    #[TestWith(['A<wbr><span> B</span>'])]
    #[TestWith(["A<span>\t \nB</span>"])]
    public function testAWrappedLeadingSpaceKeepsTheHeightOfItsRun(string $body): void
    {
        foreach (['auto', 'anywhere'] as $mode) {
            $css = '@page {size:10px 60px; margin:0} span {line-height:40px} p {line-break:'.$mode.'}';
            $html = '<p>'.$body.'</p>';
            $pages = $this->pages($html, $css, '');
            self::assertSame([[['A', 0, 24]], [['B', 0, 24]]], $this->lines($pages), $mode);
            self::assertTrue($pages[0][0]->spaceAfter);
            $this->assertPdfPages($css, $html, ['A', 'B']);
        }
    }

    #[TestWith(['A<wbr><span> </span>B'])]
    #[TestWith(['A<span> <span> </span></span>B'])]
    #[TestWith(['A<span> <span><wbr> </span></span>B'])]
    #[TestWith(['A<wbr><span></span> B'])]
    #[TestWith(['A<wbr><span></span><wbr><i></i> B'])]
    #[TestWith(['A<i></i><wbr><span></span> B'])]
    public function testCollapsedSpacesKeepTheirHeightWithOrWithoutSoftBreaks(string $body): void
    {
        foreach (['auto', 'anywhere'] as $mode) {
            $css = '@page {size:10px 60px; margin:0} span {line-height:40px} i {line-height:30px}'
                .'p {line-break:'.$mode.'}';
            $html = '<p>'.$body.'</p>';
            self::assertSame([[['A', 0, 24], ['B', 0, 54]]], $this->lines($this->pages($html, $css, '')), $mode);
            $style = '<style>'.$css.'</style>';
            self::assertSame(Pdf::html($style.'<p>A<span> </span>B</p>')->output(), Pdf::html($style.$html)->output());
        }
    }

    #[TestWith(['', 14, 48])]
    #[TestWith([' ', 28, 58])]
    public function testEmptyBoxesAfterASoftBreakKeepBothVerticalExtents(string $space, int $first, int $second): void
    {
        $css = '@page {size:10px 64px; margin:0} span, i {line-height:40px} i {font-size:32px}';
        $html = '<p>A<wbr><span></span><i></i>'.$space.'B</p>';
        self::assertSame([[['A', 0, $first], ['B', 0, $second]]], $this->lines($this->pages($html, $css, '')));
    }

    #[TestWith(['A<wbr><span><i></i>B</span>', 14, 44])]
    #[TestWith(['A<wbr><span></span>B', 14, 44])]
    #[TestWith(['A<span></span><wbr>B', 24, 54])]
    public function testEmptyBoxesStayOnTheirSideOfASoftBreak(string $body, int $first, int $second): void
    {
        foreach (['auto', 'anywhere'] as $mode) {
            $css = '@page {size:10px 60px; margin:0} span {line-height:40px} p {line-break:'.$mode.'}';
            $pages = $this->pages('<p>'.$body.'</p>', $css, '');
            self::assertSame([[['A', 0, $first], ['B', 0, $second]]], $this->lines($pages), $mode);
        }
    }

    #[TestWith(['A<span></span><wbr><i></i>B'])]
    #[TestWith(['A <i></i><span> </span>B'])]
    public function testEmptyBoxesOnBothSidesOfOneBreakEachContributeHeight(string $body): void
    {
        $css = '@page {size:10px 60px; margin:0} span {line-height:40px} i {line-height:30px}';
        $html = '<p>'.$body.'</p>';
        self::assertSame([[['A', 0, 24]], [['B', 0, 19]]], $this->lines($this->pages($html, $css, '')));
        $this->assertPdfPages($css, $html, ['A', 'B']);
    }

    public function testSmallTextCannotShrinkTheBlockAndHiddenTextTakesNoSpace(): void
    {
        $pages = $this->pages('<p><span>A</span><em hidden style="font-size:100px">X</em><br>B</p>',
            'span {font-size:50%}', '@page {margin:0}');
        self::assertSame([[['A', 0, 14], ['B', 0, 34]]], $this->lines($pages));
        self::assertSame(8, $pages[0][0]->fontSizePx);
    }

    public function testNestedShorthandAndCascadeRestoreTheOuterSize(): void
    {
        $html = '<p>A<span style="font-size:40px">B<i>C</i><b>D</b><code>E</code>F</span>G</p>';
        $css = 'p {font:20px Times} span {font:italic larger/1.5 Helvetica!important}'
            .'i {font:initial} b {font:unset} code {font-size:0.5lh}';
        [[$line]] = $this->pages($html, $css, '@page {margin:0}');
        self::assertSame([1 => 24, 2 => 16, 3 => 24, 4 => 18, 5 => 24, 6 => 20], $line->sizeChanges);
        self::assertSame([1 => Font::HelveticaOblique, 2 => Font::Courier, 3 => Font::HelveticaOblique,
            4 => Font::CourierOblique, 5 => Font::HelveticaOblique, 6 => Font::TimesRoman], $line->fontChanges);
        self::assertSame(24, $line->baselinePx);
    }

    public function testOnlySizeChangesInASingleFontResourceAcrossLanguageAndCaseChanges(): void
    {
        $pdf = Pdf::html('<h1 style="text-transform:uppercase">a<span lang="fr" style="font-size:24px">b</span>c</h1>')->output();
        self::assertSame(1, substr_count($pdf, ' Tm '));
        self::assertSame(1, substr_count($pdf, '/ToUnicode '));
        self::assertStringContainsString('/Title <616263>', $pdf);
        self::assertStringContainsString('/Properties << /L1 << /Lang (fr) >> >>', $pdf);
        self::assertStringContainsString("/F2 12.00 Tf <41> Tj\n/Span /L1 BDC\n"
            ."/F2 18.00 Tf <42> Tj\nEMC\n/F2 12.00 Tf <43> Tj", $pdf);
    }

    public function testAChangeOfSizeDoesNotSplitAnUnderlineOrChangeItsThickness(): void
    {
        $css = 'p {font:20px monospace; text-decoration:underline navy; letter-spacing:2px}'
            .'u {color:green; font-size:50%}';
        [[$line]] = $this->pages('<p>A<u>BC</u>D</p>', $css, '@page {margin:0}');
        self::assertEquals([
            new Rectangle('000080', 0, 20, 42, 1),
            new Rectangle('008000', 14, 19, 14, 0.5),
        ], $line->decorations()['underline']);
    }

    public function testADecoratedBlockStartingWithSmallerTextKeepsBothUnderlineSizes(): void
    {
        $css = 'section {text-decoration:underline} p {font:20px monospace} u {font-size:10px}';
        [[$line]] = $this->pages('<section><p><u>AB</u>C</p></section>', $css, '@page {margin:0}');
        self::assertEquals([
            new Rectangle('000000', 0, 20, 24, 1),
            new Rectangle('000000', 0, 19, 12, 0.5),
        ], $line->decorations()['underline']);
    }

    public function testSpacingAndJustificationAccountForTheSizeOfEachCollapsedSpace(): void
    {
        $css = 'p {font:10px monospace; width:60px; text-align:right; letter-spacing:1px; word-spacing:2px}'
            .'span {font-size:20px} p+p {text-align:justify-all}';
        [[$first, $second]] = $this->pages(str_repeat('<p>A<span>  B </span>  C</p>', 2), $css, '@page {margin:0}');
        self::assertSame('A B C', $first->text);
        self::assertSame(4, $first->leftPx);
        self::assertSame(4.0, $second->wordSpacingPx);
    }

    public function testRewrapRestartsInsideAnEnlargedRunOnAWiderPage(): void
    {
        $css = '@page {size:48px 50px;margin:0} @page:first {size:30px 25px}'
            .'p {font:10px Courier} span {font-size:20px}';
        $body = '<p>A<span>1234567</span>BCDEFG</p>';
        $pages = $this->pages($body, $css, '');
        self::assertSame([[['A12', 0, 18]], [['3456', 0, 18], ['7BCDEFG', 0, 43]]], $this->lines($pages));
        self::assertSame(20, $pages[1][0]->fontSizePx);
        self::assertSame([1 => 10], $pages[1][1]->sizeChanges);
        $this->assertPdfPages($css, $body, ['A12', '34567BCDEFG']);
    }

    public function testCoverBreakKeepsAnEnlargedLetterOffTheShorterSecondPage(): void
    {
        $css = '@page {size:80px 20px; margin:0} @page:first {size:20px 80px} p {break-inside:avoid}';
        $body = 'X<p>AB<span>C</span>DEFG</p>';
        self::assertSame([[['X', 0, 14]], [['ABCDEFG', 0, 14]]], $this->lines($this->pages($body, $css, '')));

        // Only the cover is tall enough for the enlarged letter.
        $css .= ' span {font-size:32px}';
        self::assertSame([
            [['X', 0, 14], ['AB', 0, 34], ['C', 0, 68]],
            [['DEFG', 0, 14]],
        ], $this->lines($this->pages($body, $css, '')));
        $this->assertPdfPages($css, $body, ['XABC', 'DEFG']);
    }

    #[TestWith(['<span style="font-size:1.5px">X</span>'])]
    #[TestWith(['<b style="font:15px/1.5 Times">X</b>'])]
    #[TestWith(['<span style="line-height:1000px">X</span>'])]
    #[TestWith(['<p style="width:10px">A<span style="font-size:20px">X</span></p>'])]
    #[TestWith(['<p style="height:20px"><strong style="font-size:32px">A</strong></p>'])]
    #[TestWith(['<p style="letter-spacing:-3px"><span style="font-size:5px">X</span></p>'])]
    #[TestWith(['<p style="word-spacing:-4px"><span style="font-size:5px">X Y</span></p>'])]
    public function testInvalidSizesSpacingAndOverflowFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
