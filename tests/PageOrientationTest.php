<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\PageOrientation;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageOrientationTest extends PaginationTestCase
{
    private static function streams(Pdf $pdf): array
    {
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $matches);
        self::assertCount(count($pdf->papers), $matches[1]);

        return $matches[1];
    }

    public function testBothSheetsHaveIdenticalLayoutBeforeTheViewerTurnsThem(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/page-orientation-print.html');
        self::assertIsString($html);
        $flow = Flow::read($html, new Paper());
        self::assertFalse($flow->needsSectionPlan());
        $page = [new Rectangle('ff0000', 12, 8, 32, 16), new Rectangle('0000ff', 56, 32, 24, 12)];
        self::assertEquals([$page, $page], iterator_to_array(TextLayout::pages($flow)));
        $pdf = Pdf::html($html);
        self::assertSame($pdf->paper, $pdf->papers[0]);
        self::assertSame([PageOrientation::RotateRight, PageOrientation::RotateLeft], array_column($pdf->papers, 'orientation'));
        self::assertSame([96, 96], array_column($pdf->papers, 'widthPx'));
        self::assertSame([64, 64], array_column($pdf->papers, 'heightPx'));
        self::assertSame([64, 64], array_column($pdf->papers, 'displayWidthPx'));
        self::assertSame([96, 96], array_column($pdf->papers, 'displayHeightPx'));
        self::assertSame(1, substr_count($pdf->output(), '/MediaBox [0 0 72.00 48.00]'));
        self::assertStringContainsString('/Rotate 90 /StructParents 0', $pdf->output());
        self::assertStringContainsString('/Rotate 270 /StructParents 1', $pdf->output());
        [$one, $two] = self::streams($pdf);
        self::assertSame($one, $two);
    }

    #[TestWith(['upright'])]
    #[TestWith(['initial'])]
    #[TestWith(['UNSET'])]
    public function testUprightAndResetsCancelAPhpDefault(string $value): void
    {
        $paper = new Paper(120, 80, 4, orientation: PageOrientation::RotateLeft);
        $blank = Pdf::html('', $paper);
        self::assertSame([80, 120], [$blank->paper->displayWidthPx, $blank->paper->displayHeightPx]);
        self::assertStringContainsString('/Rotate 270', $blank->output());
        $html = '<style>@page {page-orientation:'.$value.'}</style>X';
        self::assertSame(Pdf::html('X', new Paper(120, 80, 4))->output(), Pdf::html($html, $paper)->output());
        self::assertSame(PageOrientation::RotateLeft, $paper->orientation);
    }

    public function testTheOrientationOnOneSheetDoesNotAlterTheFollowingPageBreaks(): void
    {
        $base = '@page {size:68px 40px;margin:10px}';
        $rotation = '@page:first {page-orientation:rotate-left} @page:left {page-orientation:ROTATE-RIGHT}';
        $body = '<p>ABCDEFGHIJKLMNOPQRST</p>';
        $expected = Pdf::html('<style>'.$base.'</style>'.$body);
        $pdf = Pdf::html('<style>'.$base.$rotation.'</style>'.$body);
        self::assertSame(self::streams($expected), self::streams($pdf));
        self::assertSame([40, 40, 68, 40], array_column($pdf->papers, 'displayWidthPx'));
        self::assertSame($pdf->papers[1], $pdf->papers[3]);
        self::assertNotSame($pdf->papers[0], $pdf->papers[1]);
        self::assertSame(3, substr_count($pdf->output(), '/Rotate '));
        self::assertPdfPages($base.$rotation, $body, ['ABCDE', 'FGHIJ', 'KLMNO', 'PQRST']);
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
    }

    public function testNamedSheetsAndFacingPagesCanOverrideTheRotationIndependentlyOfSize(): void
    {
        $html = '<style>@page {size:120px 80px; margin:8px; page-orientation:rotate-right}'
            .'@page :first {page-orientation:upright} @page :left {page-orientation:upright!important}'
            .'@page Note {page-orientation:rotate-left; size:80px 120px}'
            .'p {page:Note;break-before:page}</style>A<p>B</p><p>C</p>D';
        $pdf = Pdf::html($html);
        self::assertSame([120, 80, 120, 120], array_column($pdf->papers, 'displayWidthPx'));
        self::assertSame([80, 120, 80, 80], array_column($pdf->papers, 'displayHeightPx'));
        self::assertSame([120, 80, 80, 120], array_column($pdf->papers, 'widthPx'));
        self::assertSame(1, substr_count($pdf->output(), '/Rotate '));
        self::assertStringContainsString('/MediaBox [0 0 60.00 90.00] /Rotate 270 /StructParents 2', $pdf->output());
    }

    public function testRotationKeepsTheSourceWidthForMediaQueriesAndViewportUnits(): void
    {
        $html = '<style>@media (width:120px) {@page {size:200px;page-orientation:rotate-right}}'
            .'@media (orientation:portrait) {p {display:none}} p {background:lime;width:50vw;height:50vh}</style><p>A</p>';
        $paper = new Paper(120, 80, 10);
        $pdf = Pdf::html($html, $paper);
        self::assertSame([120, 80, 80, 120], [$pdf->paper->widthPx, $pdf->paper->heightPx,
            $pdf->paper->displayWidthPx, $pdf->paper->displayHeightPx]);
        self::assertStringContainsString('7.50 30.00 37.50 22.50 re f', $pdf->output());
        self::assertStringContainsString('7.50 42.00 Tm <41> Tj', $pdf->output());
    }

    public function testBookmarksTargetTheDisplayedStartOfEachHeadingAndLabelsTurnWithTheText(): void
    {
        $layout = '@page {size:144px 120px;margin:24px;@top-left {content:counter(page) "/" counter(pages)}}'
            .'h1 {break-before:page}';
        $rotation = '@page {page-orientation:rotate-left} @page:first {page-orientation:rotate-right}';
        $body = '<h1>A<span style="font-size:32px">B</span></h1><h1>C</h1>';
        $pdf = Pdf::html('<style>'.$layout.$rotation.'</style>'.$body);
        $streams = self::streams($pdf);
        self::assertSame(self::streams(Pdf::html('<style>'.$layout.'</style>'.$body)), $streams);
        self::assertStringContainsString('18.00 78.00 Tm <312f32> Tj', $streams[0]);
        self::assertStringContainsString('18.00 78.00 Tm <322f32> Tj', $streams[1]);
        self::assertSame(1, preg_match('~/Kids \[(\d+) 0 R (\d+) 0 R\]~', $pdf->output(), $pages));
        self::assertStringContainsString("/Dest [{$pages[1]} 0 R /XYZ 18.00 42.00 null]", $pdf->output());
        self::assertStringContainsString("/Dest [{$pages[2]} 0 R /XYZ 25.20 72.00 null]", $pdf->output());
    }

    public function testClockwiseRotationTargetsTheLowestTextOnARightAlignedLine(): void
    {
        $html = '<style>@page {size:4000px; margin:20px; page-orientation:rotate-right}'
            .'h1 {line-height:3600px; text-align:right}</style><h1>En<span style="vertical-align:-20px">d</span></h1>';
        $output = Pdf::html($html)->output();
        self::assertStringContainsString('2963.40 1632.00 Tm', $output);
        self::assertStringContainsString('-15.00 Ts <64> Tj', $output);
        self::assertStringContainsString('/XYZ 2963.40 1612.50 null]', $output);
    }

    public function testCounterclockwiseRotationIncludesFontChangesAndSpacingInTheRightEdge(): void
    {
        $html = '<style>@page {size:4000px; margin:20px; page-orientation:rotate-left}'
            .'h1 {line-height:3600px; letter-spacing:1px; word-spacing:2px}</style>'
            .'<h1>A <span style="font-size:24px; font-family:Times">W</span></h1>';
        $output = Pdf::html($html)->output();
        self::assertStringContainsString('15.00 1630.50 Tm', $output);
        self::assertStringContainsString('/XYZ 49.39 1646.25 null]', $output);
    }

    public function testClockwiseRotationKeepsTheDestinationInsideATightPage(): void
    {
        $html = '<style>@page {size:100px 4px; margin:0; page-orientation:rotate-right}'
            .'html {line-height:1px}</style><h1>Start</h1>';
        self::assertStringContainsString('/XYZ 0 0.00 null]', Pdf::html($html)->output());
    }

    #[TestWith(['@page {page-orientation:portrait}'])]
    #[TestWith(['@page {page-orientation:landscape}'])]
    #[TestWith(['@page {page-orientation:left}'])]
    #[TestWith(['@page {page-orientation:rotate-left rotate-right}'])]
    #[TestWith(['@page {page-orientation:90deg}'])]
    #[TestWith(['@page {size:rotate-right}'])]
    #[TestWith(['@page {@top-left {page-orientation:upright}}'])]
    #[TestWith(['p {page-orientation:rotate-left}'])]
    public function testMisplacedOrUnsupportedRotationsFailEvenInInactiveMedia(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {'.$rule.'}</style><p>X</p>');
    }
}
