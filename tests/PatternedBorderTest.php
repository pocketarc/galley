<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\BorderSide;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PatternedBorderTest extends PaginationTestCase
{
    public function testDashLengthsMatchTheReference(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/patterned-borders-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(1, $pdf->papers);
        $output = $pdf->output();
        self::assertSame(2, substr_count($output, '3.00 w 0 J [9.00] 0 d'));
        self::assertStringContainsString('9.00 100.50 m 9.00 37.50 l S', $output);
        self::assertStringContainsString('81.00 100.50 m 81.00 37.50 l S', $output);
        self::assertSame(2, substr_count($output, '3.00 w 1 J [0 6.00] 0 d'));
        self::assertSame(2, substr_count($output, '3.00 w 1 J [0 5.40] 0 d'));
        self::assertStringContainsString('9.00 36.00 m 82.50 36.00 l S', $output);
    }

    #[TestWith(['dotted'])]
    #[TestWith(['dashed'])]
    public function testDotsAndDashesUseTheSameSpaceAsSolidBorders(string $style): void
    {
        $page = '@page {size:60px 26px; margin:0}';
        $body = '<p>ABCDEFGHIJ</p>';
        $pages = $this->pages($body, 'p {border:6px '.$style.' navy}', $page);
        self::assertSame([[['ABCDE', 6, 20]], [['FGHIJ', 6, 14]]], $this->lines($pages));
        self::assertSame($this->lines($this->pages($body, 'p {border:6px solid navy}', $page)), $this->lines($pages));
        foreach ($pages as $index => $items) {
            $edges = array_filter($items, static fn ($item) => $item instanceof BorderSide);
            self::assertCount(3, $edges);
            $bounds = [];
            foreach ($edges as $edge) {
                self::assertSame($style, $edge->pattern->style);
                $bounds[] = $edge->bounds;
            }
            self::assertContainsEquals(new Rectangle('000080', 0, $index === 0 ? 0 : 20, 60, 6), $bounds);
            self::assertContainsEquals(new Rectangle('000080', 0, 0, 6, 26), $bounds);
            self::assertContainsEquals(new Rectangle('000080', 54, 0, 6, 26), $bounds);
        }
    }

    public function testThePatternStaysInPlaceWhenAParentClipsTheBorder(): void
    {
        [$edge] = iterator_to_array(BorderSide::shapes(
            array_fill(0, 4, '000080'), [4, 0, 0, 0], 8, 4, 84, 24, ['dashed', 'none', 'none', 'none'],
        ));
        self::assertInstanceOf(BorderSide::class, $edge);
        $visible = $edge->clipped(new Clip(15, 5, 57, 24));
        self::assertNotNull($visible);
        self::assertEquals(new Rectangle('000080', 15, 5, 42, 3), $visible->bounds);
        self::assertSame($edge->pattern, $visible->pattern);
        self::assertEquals(new Rectangle('000080', 8, 4, 84, 4), $visible->pattern->bounds);
        self::assertNull($visible->clipped(new Clip(15, 8, 57, 24)));

        $html = '<div style="padding:0 10px; overflow:clip; overflow-clip-margin:content-box">'
            .'<p style="border-bottom:4px dashed navy; outline:3px dotted red; outline-offset:5px">A</p></div>';
        $paper = new Paper(100, 100, 0);
        self::assertSame(Pdf::html(str_replace('dotted', 'none', $html), $paper)->output(), Pdf::html($html, $paper)->output());
        $output = Pdf::html(str_replace('offset:5px', 'offset:-2px', $html), $paper)->output();
        self::assertStringContainsString('7.50 73.50 60.00 1.50 re W n', $output);
        self::assertSame(4, substr_count($output, '2.25 w 1 J'));
        self::assertStringContainsString('7.875000 74.625000 m 68.25 74.625000 l S', $output);
    }

    public function testPagesAndMarginBoxesKeepTheirOwnPatterns(): void
    {
        $html = '<style>@page {size:160px 160px; margin:36px; border-bottom:4px dashed navy;'
            .'outline:2px dotted maroon; @top-center {content:"A"; border-bottom:3px dotted red;'
            .'outline:2px dashed green}}</style>B';
        $pdf = Pdf::html($html);
        self::assertSame([88, 84], [$pdf->paper->printableWidthPx, $pdf->paper->printableHeightPx]);
        $output = $pdf->output();
        self::assertStringContainsString("3.00 w 0 J [9.428571] 0 d\n27.00 28.50 m 93.00 28.50 l S", $output);
        self::assertSame(4, substr_count($output, '1.50 w 1 J [0 2.934783] 0 d'));
        self::assertStringContainsString("2.25 w 1 J [0 4.553571] 0 d\n28.125000 94.125000 m 93.00 94.125000 l S", $output);
        self::assertSame(3, substr_count($output, '1.50 w 0 J'));
        self::assertSame(2, substr_count($output, '1.50 w 0 J [4.285714] 0 d'));
        self::assertStringContainsString("1.50 w 0 J [4.60] 0 d\n25.50 92.25 m 94.50 92.25 l S", $output);
    }

    #[TestWith(['dotted'])]
    #[TestWith(['dashed'])]
    public function testPatternedOutlinesLeaveTextInPlace(string $style): void
    {
        $body = '<p>ABCDEFGHIJ</p>';
        $page = '@page {size:60px 20px; margin:0}';
        $css = 'p {outline:4px '.$style.' navy; outline-offset:inset}';
        self::assertSame($this->lines($this->pages($body, '', $page)), $this->lines($this->pages($body, $css, $page)));
        $pdf = Pdf::html('<style>'.$page.$css.'</style>'.$body);
        self::assertCount(2, $pdf->papers);
        self::assertSame(8, substr_count($pdf->output(), '3.00 w '));
    }

    #[TestWith(['dotted'])]
    #[TestWith(['dashed'])]
    public function testTheBackgroundShowsThroughGapsInTheBorder(string $style): void
    {
        $page = '@page {size:100px 40px; margin:0}';
        $css = 'div {height:20px; background:yellow; border:4px '.$style.' navy}';
        [$items] = $this->pages('<div></div>', $css, $page);
        self::assertEquals(new Rectangle('ffff00', 0, 0, 100, 28), $items[0]);
        [$items] = $this->pages('<div></div>', $css.'div {background-clip:padding-box}', $page);
        self::assertContainsEquals(new Rectangle('ffff00', 4, 4, 92, 20), $items);
        self::assertNotContainsEquals(new Rectangle('ffff00', 0, 0, 100, 28), $items);
    }

    #[TestWith(['dotted', "1.50 w 1 J [0 3.00] 0 d\n1.50 74.25 m 1.50 73.50 l S"])]
    #[TestWith(['dashed', "3.00 w 0 J [1.50] 0 d\n1.50 75.00 m 1.50 73.50 l S"])]
    public function testShortSidesStillShowOneDotOrDash(string $style, string $path): void
    {
        $html = '<div style="height:2px; border-left:4px '.$style.'"></div>';
        self::assertStringContainsString($path, Pdf::html($html, new Paper(100, 100, 0))->output());
    }

    public function testDifferentStylesMeetAtTheCorner(): void
    {
        [$top, $right] = iterator_to_array(BorderSide::shapes(
            ['0000ff', 'ff0000', '000000', '000000'], [4, 6, 0, 0], 0, 0, 60, 40, ['dashed', 'dotted', 'none', 'none'],
        ));
        self::assertSame([[0, 0], [0, 4], [54, 4], [60, 0]], $top->corners);
        self::assertSame([[60, 0], [54, 4], [54, 40], [60, 40]], $right->corners);
        self::assertFalse($top->vertical);
        self::assertTrue($right->vertical);
        self::assertSame('0000ff', $top->bounds->color);
        self::assertSame('ff0000', $right->bounds->color);
    }

    #[TestWith(['dotted'])]
    #[TestWith(['dashed'])]
    public function testTransparentPatternsKeepTheirWidth(string $style): void
    {
        foreach (['@page', 'body', 'p'] as $target) {
            $html = '<style>'.$target.' {border:6px '.$style.' transparent} p {background:yellow}</style><p>A</p>';
            self::assertSame(Pdf::html(str_replace($style, 'solid', $html))->output(), Pdf::html($html)->output());
        }
    }

    public function testLogicalAndPhysicalPatternsProduceTheSamePdf(): void
    {
        $logical = '<style>p {border-inline:4px dashed red; border-block:2px dotted navy}</style><p>A</p>';
        $physical = '<style>p {border-width:2px 4px; border-style:dotted dashed; border-color:navy red}</style><p>A</p>';
        self::assertSame(Pdf::html($physical)->output(), Pdf::html($logical)->output());
    }
}
