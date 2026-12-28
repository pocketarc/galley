<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BorderResetTest extends PaginationTestCase
{
    #[TestWith(['initial'])]
    #[TestWith(['UNSET'])]
    public function testResetExpandsOnlyTheSelectedEdgesAndComponents(string $keyword): void
    {
        $sides = [
            'border' => ['top', 'right', 'bottom', 'left'],
            'border-top' => ['top'], 'border-right' => ['right'],
            'border-bottom' => ['bottom'], 'border-left' => ['left'],
            'border-inline' => ['left', 'right'], 'border-block' => ['top', 'bottom'],
            'border-inline-start' => ['left'], 'border-inline-end' => ['right'],
            'border-block-start' => ['top'], 'border-block-end' => ['bottom'],
        ];
        $defaults = ['width' => '3px', 'style' => 'none', 'color' => 'currentColor'];
        foreach ($sides as $name => $edges) {
            $logical = str_starts_with($name, 'border-inline') || str_starts_with($name, 'border-block');
            foreach (['', 'width', 'style', 'color'] as $component) {
                $reference = '';
                foreach ($defaults as $property => $value) {
                    if ($component === '' || $component === $property) {
                        foreach ($edges as $edge) {
                            $reference .= "border-{$edge}-{$property}:{$value}!important;";
                        }
                    }
                }
                $rule = $name.($component === '' ? '' : '-'.$component).':'.$keyword.'!important';
                foreach ($logical ? [false] : [false, true] as $page) {
                    self::assertEquals(Declarations::parse($reference, $page), Declarations::parse($rule, $page), $rule);
                }
            }
        }
    }

    public function testRestoringTheStyleRevealsTheResetWidthAndFinalColor(): void
    {
        $html = '<style>body {border:5px solid green} p {border:6px solid red; border-inline:unset;'
            .' border-inline-start-style:solid; border-right-width:9px; border-bottom-color:initial!important;'
            .' border-bottom:2px solid teal; color:navy}</style><p>Text</p>';
        $expected = '<body style="border:5px solid green"><p style="color:navy; border-top:6px solid red;'
            .' border-bottom:2px solid navy; border-left:3px solid navy">Text</p></body>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($html)->output());
    }

    public function testPageResetClearsPhpBordersOnlyOnTheMatchingSheet(): void
    {
        $paper = new Paper(96, 60, 0, borderTopPx: 8, borderRightPx: 4, borderBottomPx: 12, borderLeftPx: 6);
        $html = '<style>@page :first {border:unset} @page :left {border-left-width:initial}</style>'
            .'A<br>B<br>C<br>D<br>E<p style="break-before:page">F</p>';
        $pdf = Pdf::html($html, $paper);
        self::assertEquals([new Paper(96, 60, 0),
            new Paper(96, 60, 0, borderTopPx: 8, borderRightPx: 4, borderBottomPx: 12, borderLeftPx: 3),
            $paper], $pdf->papers);
        self::assertSame([96, 89, 86], array_column($pdf->papers, 'printableWidthPx'));
        self::assertSame([60, 40, 40], array_column($pdf->papers, 'printableHeightPx'));
    }

    public function testResettingAnEarlierPageBorderRestoresBothLinesAndAvoidsExtraPlanning(): void
    {
        $css = '@page {size:96px 40px; margin:0; border:4px solid red} @page {border-style:initial}';
        $flow = Flow::read('<style>'.$css.'</style>A<br>B<br>C', new Paper());
        self::assertFalse($flow->needsSectionPlan());
        $this->assertPdfPages($css, 'A<br>B<br>C', ['AB', 'C']);
        $this->assertPdfPages($css.'@page {border-style:solid}', 'A<br>B<br>C', ['A', 'B', 'C']);
    }

    #[TestWith(['p {border:solid initial}'])]
    #[TestWith(['p {border-inline:unset green}'])]
    #[TestWith(['p { border-left: inherit solid }'])]
    #[TestWith(['p {border-style:initial none}'])]
    #[TestWith(['p {border-width:unset 2px}'])]
    #[TestWith(['p {border-inline-color:red unset}'])]
    #[TestWith(['p {border-north:initial}'])]
    #[TestWith(['p {border-image:unset}'])]
    #[TestWith(['span {border:unset}'])]
    #[TestWith(['@page {border-block:initial solid}'])]
    #[TestWith(['@page {border-inline-end-color:unset red}'])]
    public function testResetKeywordsDoNotBypassPropertyOrValueChecks(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$rule.'</style><p><span>Text</span></p>');
    }
}
