<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\PageLimitExceeded;
use PocketArc\Galley\Pdf;

final class AlternatingWidthTest extends PaginationTestCase
{
    private const string PAGES = '@page {size:40px 20px;margin:0} @page:right {width:20px}';

    public function testGalleyRewrapsASingleParagraphAtEachWidthChange(): void
    {
        $this->assertPdfPages(self::PAGES.'@page:right {height:40px}', '<p>ABCDEFGHIJKLMNOPQRSTUVWXYZ</p>',
            ['ABCD', 'EFGH', 'IJKL', 'MNOP', 'QRST', 'UVWX', 'YZ']);
    }

    public function testWidthCanChangeForTheFirstTimeOnTheThirdSheet(): void
    {
        $this->assertPdfPages(self::PAGES.'@page:first {width:40px}', 'ABCDEFGHIJKL', ['ABCD', 'EFGH', 'IJ', 'KL']);
    }

    public function testTheFirstPageCanBeNarrowerThanBothFacingPages(): void
    {
        $this->assertPdfPages(self::PAGES.'@page:first {width:10px}', 'ABCDEFGHIJKL', ['A', 'BCDE', 'FG', 'HIJK', 'L']);
    }

    public function testGalleyAppliesBlockWidthAndTextAlignmentForEachSheet(): void
    {
        $pages = $this->pages('<p>ABCDEF</p>', 'p {text-align:right;width:50%;margin-left:auto;background:red}', self::PAGES);
        self::assertSame([
            [['A', 10.4, 14]], [['BC', 20.8, 14]], [['D', 10.4, 14]], [['EF', 20.8, 14]],
        ], $this->lines($pages));
        foreach ($pages as $index => $page) {
            $width = $index % 2 === 0 ? 10 : 20;
            self::assertContainsEquals(new Rectangle('ff0000', $width, 0, $width, 20), $page);
        }
    }

    public function testGalleyDoesNotRepeatTheFirstLineIndentWhenASheetStartsMidWord(): void
    {
        $pages = $this->pages('<p>ABCDEFGHIJKL<br>XYZ</p>', 'p {text-indent:10px each-line}', self::PAGES);
        self::assertSame([
            [['A', 10, 14]], [['BCDE', 0, 14]], [['FG', 0, 14]], [['HIJK', 0, 14]], [['L', 0, 14]], [['XYZ', 10, 14]],
        ], $this->lines($pages));
    }

    public function testRemainingSpaceOnEachSheetReflectsEachParagraphsLineHeight(): void
    {
        $pages = $this->pages('A<p>B</p>CD<br>EF<p>GH</p>IJ', '@page {height:40px} p {line-height:30px}', self::PAGES);
        self::assertSame([
            [['A', 0, 14]], [['B', 0, 19]], [['CD', 0, 14], ['EF', 0, 34]], [['GH', 0, 19]], [['IJ', 0, 14]],
        ], $this->lines($pages));
    }

    public function testGalleyPreservesInlineStylesAndSpacesAcrossRepeatedWidthChanges(): void
    {
        $pages = $this->pages('AB C <span style="color:red">DE FG H IJK</span> L', '', self::PAGES);
        $lines = array_merge(...$pages);
        self::assertSame(['AB', 'C DE', 'FG', 'H', 'IJ', 'K L'], array_column($lines, 'text'));
        self::assertSame([true, true, true, true, false, false], array_column($lines, 'spaceAfter'));
        self::assertSame(['000000', '000000', 'ff0000', 'ff0000', 'ff0000', 'ff0000'], array_column($lines, 'color'));
        self::assertSame([2 => 'ff0000'], $lines[1]->colorChanges);
        self::assertSame([1 => '000000'], $lines[5]->colorChanges);
    }

    public function testOneWordCanBreakAtSoftHyphensOnSuccessiveSheets(): void
    {
        $pages = $this->pages('A&shy;BCD&shy;E&shy;FGH&shy;IJK', '', self::PAGES);
        $lines = array_merge(...$pages);
        self::assertSame(['A-', 'BCD-', 'E-', 'FGH-', 'IJ', 'K'], array_column($lines, 'text'));
        self::assertSame('ABCDEFGHIJK', implode('', array_map(static fn ($line) => $line->sourceText(), $lines)));
    }

    public function testGalleyUsesOneParagraphTagAcrossAutomaticBreaksAtDifferentWidths(): void
    {
        $pdf = Pdf::html('<style>'.self::PAGES.'</style><p>ABCDEFGHIJKL</p>');
        self::assertSame([20, 40, 20, 40], array_column($pdf->papers, 'printableWidthPx'));
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
        self::assertSame(4, substr_count($pdf->output(), '/Type /MCR '));
    }

    public function testGalleyChecksBlockWidthsOnTheSheetWhereTheyAppear(): void
    {
        $this->assertPdfPages(self::PAGES, 'ABCDEFGH<div style="width:30px">X</div>', ['AB', 'CDEF', 'GH', 'X']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block must fit within the available width');
        Pdf::html('<style>'.self::PAGES.'</style>ABCDEF<div style="width:30px">X</div>');
    }

    public function testGalleyDoesNotReadTheNextPageStyleForAShortFinalSheet(): void
    {
        $this->assertPdfPages(self::PAGES.'@page:nth(4) {height:1px}', 'ABCDEFGH', ['AB', 'CDEF', 'GH']);
    }

    #[TestWith(['widows:2'])]
    #[TestWith(['orphans:2'])]
    #[TestWith(['break-inside:avoid'])]
    #[TestWith(['break-after:avoid'])]
    #[TestWith(['min-height:10px'])]
    #[TestWith(['border-top:1px solid'])]
    #[TestWith(['padding-bottom:1px'])]
    #[TestWith(['margin-bottom:1px'])]
    public function testGalleyRejectsLaterWidthChangesForRowsThatRequireBreakPlanning(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        Pdf::html('<style>'.self::PAGES.'@page {height:40px} p {'.$rule.'}</style><p>ABCDEFGHIJKLMNOPQRSTUVWXYZ</p>');
    }

    public function testGalleyUsesTheRegularBreakPlannerWhenInlineHeightVariesWithinARun(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        Pdf::html('<style>'.self::PAGES.'@page {height:40px} span {font-size:20px}</style>'
            .'<p>ABCD<span>EFGH</span>IJKLMNOPQRSTUVWXYZ</p>');
    }

    public function testOffsetsForRepeatedStyleChangesStayTheSameAcrossSheets(): void
    {
        $html = str_repeat('AB<span style="font-family:Times">CD</span>EF', 200);
        $pages = $this->pages($html, '', self::PAGES);
        $text = '';
        $fonts = [];
        foreach (array_merge(...$pages) as $line) {
            $font = $line->font;
            foreach (str_split($line->text) as $index => $character) {
                $font = $line->fontChanges[$index] ?? $font;
                $text .= $character;
                $fonts[] = $font;
            }
        }
        self::assertSame(str_repeat('ABCDEF', 200), $text);
        self::assertSame(array_merge(...array_fill(0, 200, [
            Font::Courier, Font::Courier, Font::TimesRoman, Font::TimesRoman, Font::Courier, Font::Courier,
        ])), $fonts);
    }

    #[TestWith(['auto'])]
    #[TestWith(['stable'])]
    #[TestWith(['balance'])]
    #[TestWith(['pretty'])]
    #[TestWith(['avoid-short-last-line'])]
    public function testLineBreaksAtAlternatingWidthsMatchThoseCalculatedSeparatelyForEachWrappingStyle(string $style): void
    {
        $text = 'one two three four five six seven eight nine ten';
        $css = '@page {size:96px 20px;margin:0} @page:right {width:60px} p {text-wrap-style:'.$style.'}';
        $pages = $this->pages('<p>'.$text.'</p>', '', $css);
        $breaker = new LineBreaker(Font::Courier, 16);
        foreach ($pages as $index => [$line]) {
            $width = $index % 2 === 0 ? 60 : 96;
            [$expected, $space] = $breaker->wrap($text, $width, false, wrapStyle: $style)->current();
            self::assertSame([$expected, $space], [$line->text, $line->spaceAfter]);
            $text = substr($text, strlen($expected) + ($space ? 1 : 0));
        }
        self::assertSame('', $text);
    }

    public function testHangingIndentsAreCalculatedFromTheContentWidthOfEachSheet(): void
    {
        $pages = $this->pages('<p>ABCDEFGH</p>', 'p {text-indent:50% hanging}', self::PAGES);
        self::assertSame([
            [['AB', 0, 14]], [['CD', 20, 14]], [['E', 10, 14]], [['FG', 20, 14]], [['H', 10, 14]],
        ], $this->lines($pages));
    }

    public function testGalleyAppliesThePageLimitAcrossAlternatingWidths(): void
    {
        $html = '<style>'.self::PAGES.'</style>'.str_repeat('ABCDEF', 4095).'AB';
        self::assertCount(8191, Pdf::html($html)->papers);

        $this->expectException(PageLimitExceeded::class);
        Pdf::html($html.'C');
    }
}
