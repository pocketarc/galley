<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class FractionalLineTest extends PaginationTestCase
{
    public function testFractionalLinesMatchWholePixelReferences(): void
    {
        $base = __DIR__.'/../proof/fixtures/fractional-lines-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(1, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());

        $footer = '<style>@page {size:160px 100px;margin:20px;'
            .'@bottom-center {content:"";border:solid 10.9px}}</style>X';
        self::assertSame(Pdf::html(str_replace('10.9px', '10px', $footer))->output(), Pdf::html($footer)->output());
    }

    #[TestWith(['0.000px', 0])]
    #[TestWith(['.01px', 1])]
    #[TestWith(['.000000000000000000000001px', 1])]
    #[TestWith(['1.999999999999999999999px', 1])]
    #[TestWith(['2.5px', 2])]
    #[TestWith(['1pt', 1])]
    #[TestWith(['2mm', 7])]
    #[TestWith(['.1em', 1])]
    #[TestWith(['.5ch', 4])]
    #[TestWith(['calc(.5px + .5px)', 1])]
    #[TestWith(['calc(.5px - .5px)', 0])]
    #[TestWith(['calc(-.5px)', 0])]
    #[TestWith(['calc(1em / 3)', 5])]
    #[TestWith(['calc(1px / 2)', 1])]
    #[TestWith(['calc(1pt * 3)', 4])]
    #[TestWith(['calc(1lh / 3 - .25rem)', 2])]
    public function testWidthsSnapAfterTheEntireExpressionIsEvaluated(string $length, int $pixels): void
    {
        $render = static function (string $width): string {
            $lines = 'border:solid navy '.$width.';outline:solid green '.$width.';';
            $html = '<style>@page {margin:60px;'.$lines.'@top-center {content:"A";'.$lines.'}}'
                .'p {'.$lines.'}</style><p>B</p>';

            return Pdf::html($html)->output();
        };
        self::assertSame($render($pixels.'px'), $render($length));
    }

    #[TestWith(['-.5px', -1])]
    #[TestWith(['-2.99px', -2])]
    #[TestWith(['+.1px', 1])]
    #[TestWith(['-0.000px', 0])]
    #[TestWith(['calc(-.5px)', -1])]
    #[TestWith(['calc(1px / 3 - 1px / 3)', 0])]
    #[TestWith(['calc(-1em / 3)', -5])]
    #[TestWith(['-19200px', -19200])]
    public function testOffsetsSnapTowardZeroWithAMinimumOfOnePixel(string $length, int $pixels): void
    {
        $html = '<style>@page {outline:solid;outline-offset:'.$length.'}</style>A';
        $flow = Flow::read($html, new Paper());
        self::assertSame(['000000', 3, $pixels, 'solid'], $flow->pageOutlineFor('', 0));
    }

    #[TestWith(['2.9px'])]
    #[TestWith(['5vw'])]
    #[TestWith(['calc(5vw + .1px)'])]
    public function testSnappedEdgesDetermineWrappingOnBothSheets(string $length): void
    {
        $pages = $this->pages('<p>ABCDEFGHIJ</p>', 'p {border-inline:'.$length.' solid navy}',
            '@page {size:52px 20px;margin:0}');
        self::assertSame([[['ABCDE', 2, 14]], [['FGHIJ', 2, 14]]], $this->lines($pages));
    }

    public function testEmptyBlocksCanSelectAPageWithAFractionalBorder(): void
    {
        $paper = new Paper(120, 80, 0);
        $html = '<style>@page Cover:first {size:100px 60px}</style>'
            .'<div style="page:Cover;border-top:solid calc(1px / 3)"></div>A';
        self::assertEquals([new Paper(100, 60, 0), $paper], Pdf::html($html, $paper)->papers);
        $cancelled = str_replace('1px / 3', '.5px - .5px', $html);
        self::assertEquals([$paper], Pdf::html($cancelled, $paper)->papers);
    }

    #[TestWith(['width:.5px'])]
    #[TestWith(['padding:calc(1px / 2)'])]
    #[TestWith(['overflow-clip-margin:1.5px'])]
    #[TestWith(['font-size:16.5px'])]
    #[TestWith(['text-indent:calc(.5px)'])]
    public function testLineSnappingDoesNotChangeOtherLengths(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="border:.5px solid;'.$css.'">A</p>');
    }

    #[TestWith(['border-top-width:19200.00000000001px'])]
    #[TestWith(['outline-offset:-19200.00000000001px'])]
    #[TestWith(['outline-offset:calc(19200px + .01px)'])]
    #[TestWith(['outline-width:calc(1200em + .001px)'])]
    #[TestWith(['outline-width:1200.00001em'])]
    public function testSnappingCannotHideAnOutOfRangeValue(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="outline:solid;border:solid;'.$css.'">A</p>');
    }

    public function testAnInsetOffsetFollowsTheSnappedWidth(): void
    {
        $flow = Flow::read('<style>@page {outline:solid 2.9px navy;outline-offset:inset}</style>A', new Paper());
        self::assertSame(['000080', 2, -2, 'solid'], $flow->pageOutlineFor('', 0));
    }

    public function testClampingUsesTheUnroundedInputs(): void
    {
        $html = '<style>@page {outline:solid calc(clamp(.3px, .5px, .8px) * 6);'
            .'outline-offset:calc(min(-.5px, -.75px) * 4)}</style>A';
        self::assertSame(['000000', 3, -3, 'solid'], Flow::read($html, new Paper())->pageOutlineFor('', 0));
    }

    public function testFractionalBordersAffectTheContentWidthOfTheirChildren(): void
    {
        $html = '<div style="border-inline:2.5px solid"><p style="width:50%;background:yellow">A</p></div>';
        $paper = new Paper(104, 60, 0);
        $reference = str_replace(['2.5px', '50%'], ['2px', '50px'], $html);
        self::assertSame(Pdf::html($reference, $paper)->output(), Pdf::html($html, $paper)->output());
    }
}
