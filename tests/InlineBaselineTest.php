<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InlineBaselineTest extends PaginationTestCase
{
    public function testSubscriptAndSuperscriptExpandOppositeSidesOfTheLine(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/inline-baselines-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['2X3', 0, 32], ['Y', 0, 74]]], $this->lines($pages));
        [[$first, $last]] = $pages;
        self::assertSame(25, $first->fontSizePx);
        self::assertSame([1 => 30, 2 => 25], $first->sizeChanges);
        self::assertSame([-6, 0, 10], $first->riseChanges);
        self::assertSame([], $last->riseChanges);
        $bytes = Pdf::html($html)->output();
        self::assertSame(1, substr_count($bytes, '/S /P '));
        self::assertSame(2, substr_count($bytes, ' Tm '));
        self::assertStringContainsString("-4.50 Ts <32> Tj\n0.00 Ts /F1 22.50 Tf <58> Tj\n"
            ."7.50 Ts /F1 18.75 Tf <33> Tj\n0.00 Ts <20> Tj", $bytes);
    }

    #[TestWith(['small', 'baseline'])]
    #[TestWith(['sub', 'sub'])]
    #[TestWith(['sup', 'super'])]
    public function testElementDefaultsAndAuthorOverrides(string $name, string $alignment): void
    {
        $body = '<p>A<'.$name.'>B</'.$name.'>C</p>';
        $styled = '<p>A<span style="font-size:smaller;vertical-align:'.$alignment.'">B</span>C</p>';
        self::assertSame(Pdf::html($styled)->output(), Pdf::html($body)->output());
        foreach (['baseline', 'initial', 'unset', 'inherit'] as $reset) {
            $css = '<style>'.$name.' {font-size:inherit; vertical-align:'.$reset.'}</style>';
            self::assertSame(Pdf::html('ABC')->output(), Pdf::html($css.$body)->output());
        }
    }

    public function testNestedScriptsMoveRelativeToTheParentAndRestoreEarlierPositions(): void
    {
        $body = '<p>A<sup>B<sub>C</sub>D</sup>E<small>F</small>G</p>';
        [[$line]] = $this->pages($body, 'p {font:30px monospace}', '@page {margin:0}');
        self::assertSame([1 => 10, 2 => 5, 3 => 10, 4 => 0], $line->riseChanges);
        self::assertSame([1 => 25, 2 => 21, 3 => 25, 4 => 30, 5 => 25, 6 => 30], $line->sizeChanges);
        self::assertSame(32, $line->baselinePx);
    }

    #[TestWith(['+10px', 10])]
    #[TestWith(['-0.5em', -10])]
    #[TestWith(['25%', 8])]
    #[TestWith(['-25%', -8])]
    #[TestWith(['.5lh', 16])]
    #[TestWith(['1rem', 16])]
    #[TestWith(['10vw', 20])]
    #[TestWith(['sUpEr', 5])]
    #[TestWith(['sub', -3])]
    public function testVerticalAlignIsIndependentOfFontSize(string $value, int $expected): void
    {
        $css = 'span {font:20px/32px monospace; vertical-align:'.$value.'!important}';
        [[$line]] = $this->pages('A<span style="vertical-align:baseline">B</span>C', $css,
            '@page {size:200px 100px; margin:0}');
        self::assertSame([1 => $expected, 2 => 0], $line->riseChanges);
        self::assertSame([1 => 20, 2 => 16], $line->sizeChanges);
    }

    #[TestWith(['super', 10, 18])]
    #[TestWith(['sub', -6, -11])]
    #[TestWith(['25%', 8, 16])]
    #[TestWith(['-.2em', -5, -10])]
    public function testExplicitInheritanceAppliesTheComputedValueAgain(string $value, int $outer, int $inner): void
    {
        $css = 'p {font:30px Courier} span {font-size:25px; vertical-align:'.$value.'}'
            .'i {font-size:20px; vertical-align:inherit}';
        [[$line]] = $this->pages('<p><span>A<i>B</i><b>C</b></span>D</p>', $css, '@page {margin:0}');
        self::assertSame([0 => $outer, 1 => $inner, 2 => $outer, 3 => 0], $line->riseChanges);
    }

    #[TestWith([40, 54])]
    #[TestWith([-40, 14])]
    public function testTrimmingASpaceKeepsTheHeightOfAShiftedSpan(int $rise, int $baseline): void
    {
        $css = '@page {size:100px 60px; margin:0} p {text-align:right} span {vertical-align:'.$rise.'px}';
        $style = '<style>'.$css.'</style>';
        $empty = Pdf::html($style.'<p>A<span></span><br>B</p>')->output();
        foreach ([' ', " \t  "] as $space) {
            $body = '<p>A<span>'.$space.'</span><br>B</p>';
            $pages = $this->pages($body, $css, '');
            self::assertSame([[['A', 90.4, $baseline]], [['B', 90.4, 14]]], $this->lines($pages));
            self::assertSame([], $pages[0][0]->riseChanges);
            self::assertSame($empty, Pdf::html($style.$body)->output());
        }
    }

    #[TestWith(['green', '008000'])]
    #[TestWith(['navy', '000080'])]
    public function testDecorationsStayWithTheBaselineOfTheElementThatStartedThem(string $color, string $hex): void
    {
        $css = 'p {font:20px Courier; text-decoration:underline navy}'
            .'sup {font-size:inherit; vertical-align:5px; text-decoration:underline '.$color.'}';
        [[$line]] = $this->pages('<p>A<sup>B</sup>C</p>', $css, '@page {margin:0}');
        self::assertEquals([
            new Rectangle('000080', 0, 25, 36, 1),
            new Rectangle($hex, 12, 20, 12, 1),
        ], $line->decorations()['underline']);
    }

    public function testRewrappedScriptsStartEachSheetAtTheRightHeight(): void
    {
        $css = '@page {size:48px 60px; margin:0} @page:first {size:24px 30px}'
            .'span {font:20px monospace; vertical-align:6px} p {font:10px Courier}';
        $body = '<p><span>ABCDEF</span>G</p>';
        $pages = $this->pages($body, $css, '');
        self::assertSame([[['AB', 0, 24]], [['CDEF', 0, 24], ['G', 0, 37]]], $this->lines($pages));
        self::assertSame([0 => 6], $pages[1][0]->riseChanges);
        self::assertSame([], $pages[1][1]->riseChanges);
        self::assertSame(2, substr_count(Pdf::html('<style>'.$css.'</style>'.$body)->output(), "0 Ts\n"));
    }

    public function testShiftedTextKeepsTheOriginalBookmarkAndLanguage(): void
    {
        $html = '<h1 style="text-transform:uppercase">m<sup lang="fr">a</sup></h1><p>b</p>';
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('/Title <6d61>', $pdf);
        self::assertStringContainsString('/XYZ 36.00 756.00 null', $pdf);
        self::assertStringContainsString('/Properties << /L1 << /Lang (fr) >> >>', $pdf);
        self::assertStringContainsString("/Span /L1 BDC\n3.75 Ts /F2 9.75 Tf <41> Tj", $pdf);
        self::assertSame(1, substr_count($pdf, "0 Ts\n"));
    }

    #[TestWith(['<span style="vertical-align:1.5px">X</span>'])]
    #[TestWith(['<span style="vertical-align:top">X</span>'])]
    #[TestWith(['<span style="vertical-align:1">X</span>'])]
    #[TestWith(['<p style="vertical-align:sub">X</p>'])]
    #[TestWith(['<br style="vertical-align:baseline">'])]
    #[TestWith(['<sub style="vertical-align:-1500px">X</sub>'])]
    #[TestWith(['<sup style="vertical-align:1500px">X</sup>'])]
    #[TestWith(['<style>@page {vertical-align:super}</style>X'])]
    public function testInvalidOffsetsUnsupportedContextsAndOverflowFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
