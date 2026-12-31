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

final class BorderStyleTest extends PaginationTestCase
{
    public function testTheCoverHasRoomForSevenLettersAndTheSecondSheetHasRoomForTen(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/border-styles-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['ABCDEFG', 48, 30]], [['HIJKLMNOPQ', 12, 30]]], $this->lines($pages));
        self::assertContainsEquals(new Rectangle('ffff00', 48, 12, 84, 25), $pages[0]);
        self::assertContainsEquals(new Rectangle('ffff00', 12, 12, 120, 25), $pages[1]);
        $pdf = Pdf::html($html);
        self::assertSame([92, 128], array_column($pdf->papers, 'printableWidthPx'));
        self::assertSame([28, 28], array_column($pdf->papers, 'printableHeightPx'));
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
    }

    #[TestWith(['border-style:solid', '1px 2px 3px 4px'])]
    #[TestWith(['border-style:none', '0'])]
    #[TestWith(['border-style:hidden', '0'])]
    #[TestWith(['border-style:SOLID none', '1px 0 3px 0'])]
    #[TestWith(['border-style:hidden solid none', '0 2px 0 4px'])]
    #[TestWith(['border-style:hidden solid solid', '0 2px 3px 4px'])]
    #[TestWith(['border-style:solid hidden none solid', '1px 0 0 4px'])]
    #[TestWith(['border-left-style:solid', '0 0 0 4px'])]
    #[TestWith(['border-top-style:solid; border-right-style:solid', '1px 2px 0 0'])]
    #[TestWith(['border-style:solid; border-bottom-style:hidden', '1px 2px 0 4px'])]
    #[TestWith(['border-style:none; border-bottom-style:solid', '0 0 3px 0'])]
    #[TestWith(['border-style:solid none!important; border-right-style:solid', '1px 0 3px 0'])]
    #[TestWith(['border-left-style:none!important; border-style:solid', '1px 2px 3px 0'])]
    public function testAllThreeContextsAgreeWithExplicitWidths(string $rule, string $widths): void
    {
        foreach (['body', 'section', '@page'] as $target) {
            $render = static fn (string $css) => Pdf::html('<style>'.$target.' {border-color:blue;'.$css.'}'
                .'</style><section>A<br>B<br>C</section>', new Paper(100, 58, 6))->output();
            self::assertSame($render('border:solid blue; border-width:'.$widths),
                $render('border-width:1px 2px 3px 4px;'.$rule), $target);
        }
    }

    public function testIndividualSidesKeepTheirOwnSpecificityAndImportance(): void
    {
        $css = '<style>#total {border-left-style:none} p {border:solid 5px red; border-right-style:hidden!important}'
            .'p {border-style:solid; border-bottom-width:2px}</style>';
        $input = $css.'<p id="total" style="border-right-style:solid">Total</p>';
        $expected = '<p style="border:solid red; border-width:5px 0 2px">Total</p>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($input)->output());
    }

    public function testShorthandResetsEarlierStylesAndKeepsTheWinningColor(): void
    {
        $css = '<style>p {color:navy; border-left-style:solid; border:hidden 4px; border-bottom-style:solid}</style>';
        $reference = '<p style="color:navy;border:solid navy; border-width:0 0 4px">A</p>';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($css.'<p>A</p>')->output());
    }

    #[TestWith(['border-style:none solid', 'Note', 0])]
    #[TestWith(['border-style:solid none', 'Cover', 6])]
    #[TestWith(['border-top-style:solid', 'Cover', 3])]
    #[TestWith(['border-top-style:double', 'Cover', 3])]
    #[TestWith(['border-bottom-style:solid; border-bottom-width:0', 'Note', 0])]
    #[TestWith(['border-style:hidden; border-bottom-style:solid; border-bottom-width:6px', 'Cover', 6])]
    public function testOnlyVisibleHorizontalEdgesGiveAnEmptyBlockHeight(string $rule, string $first, int $height): void
    {
        $html = '<style>@page Cover {size:180px 50px; margin:0} @page Note {size:120px 50px; margin:0}'
            .'div {page:Cover;'.$rule.'} p {page:Note}</style><div></div><p>A</p>';
        $flow = Flow::read($html, new Paper());
        self::assertSame($first, $flow->firstPageName);
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertCount($height === 0 ? 1 : 2, $pages);
        if ($height !== 0) {
            self::assertSame($height, max(array_map(
                static fn (Rectangle $line) => $line->topPx + $line->heightPx, $pages[0],
            )));
        }
        self::assertSame(['A'], array_column($pages[array_key_last($pages)], 'text'));
    }

    public function testPageStyleLonghandsOverridePaperDefaultsIndependently(): void
    {
        $defaults = new Paper(140, 70, 5, borderTopPx: 1, borderRightPx: 2, borderBottomPx: 3, borderLeftPx: 4);
        $html = '<style>@page {border-right-style:hidden; border-bottom-style:none}'
            .'@page :left {border-bottom-style:solid; border-left-style:hidden}'
            .'@page :first {border-top-style:none}</style>A<p style="break-before:page">B</p>';
        $pdf = Pdf::html($html, $defaults);
        self::assertEquals([
            new Paper(140, 70, 5, borderLeftPx: 4),
            new Paper(140, 70, 5, borderTopPx: 1, borderBottomPx: 3),
        ], $pdf->papers);
    }

    #[TestWith(['@page'])]
    #[TestWith(['p'])]
    public function testOnlyTheVisibleSidesNeedWholePixelWidths(string $target): void
    {
        $css = 'border-width:2px .1em; border-style:solid hidden';
        $html = '<style>'.$target.' {'.$css.'}</style><p>A</p>';
        self::assertSame(Pdf::html(str_replace('.1em', '0', $html))->output(), Pdf::html($html)->output());
        $this->expectException(InvalidArgumentException::class);
        Pdf::html(str_replace('solid hidden', 'none solid', $html));
    }

    #[TestWith(['@page :first {border-right-style:solid}', true])]
    #[TestWith(['@page :first {border-right-style:double}', true])]
    #[TestWith(['@page {border:solid} @page :first {border-style:double}', false])]
    #[TestWith(['@page :first {border-right-style:solid; border-style:hidden}', false])]
    #[TestWith(['@page {border:solid} @page :left {border-top-style:none}', true])]
    #[TestWith(['@page {border-style:solid none} @page :left {border-left-width:9px}', false])]
    public function testSectionPlanningUsesTheWinningSideStyles(string $rule, bool $expected): void
    {
        $html = '<style>'.$rule.'p {min-height:20px; break-before:page}</style><p>A</p><p>B</p>';
        self::assertSame($expected, Flow::read($html, new Paper())->needsSectionPlan());
    }

    #[TestWith(['p {border-left-style:solid none}'])]
    #[TestWith(['p {border-style:solid dashed}'])]
    #[TestWith(['p {border-style:solid none solid none solid}'])]
    #[TestWith(['p {border:solid hidden}'])]
    #[TestWith(['@page {border-bottom-style:groove}'])]
    #[TestWith(['@page {outline:groove}'])]
    #[TestWith(['@page {outline:hidden}'])]
    #[TestWith(['span {border-top-style:solid}'])]
    #[TestWith(['html {border-style:solid}'])]
    public function testUnsupportedStylesFailEvenInInactiveRules(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {'.$rule.'}</style><p><span>A</span></p>');
    }
}
