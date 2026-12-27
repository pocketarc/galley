<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Layout\Bullet;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InkClippingTest extends PaginationTestCase
{
    private const string SHEET = '@page {size:160px 120px;margin:10px}';

    public function testFacingPagesUseTheUpstreamReference(): void
    {
        $file = __DIR__.'/../proof/wpt/css/css-page/page-left-right-001-print-ref.html';
        $html = file_get_contents($file);
        self::assertIsString($html);
        $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
        self::assertCount(4, $pdf->papers);
        self::assertSame(2, substr_count($pdf->output(), '0.00 0.00 75.00 75.00 re W n'));
        self::assertSame(2, substr_count($pdf->output(), '375.00 150.00 75.00 75.00 re W n'));
    }

    public function testInkClippingUsesThePaddingEdge(): void
    {
        $css = 'div {padding:4px;border:2px solid;overflow:clip;margin-left:5px}';
        $pages = $this->pages('<div>A</div>', $css, self::SHEET);
        self::assertEquals(new Clip(17, 12, 148, 40), $pages[0][4]->clip);
        self::assertSame([[['A', 21, 30]]], $this->lines($pages));
        $pdf = Pdf::html('<style>'.self::SHEET.$css.'</style><div>A</div>')->output();
        self::assertStringContainsString("12.75 60.00 98.25 21.00 re W n\nBT", $pdf);
        self::assertSame(1, substr_count($pdf, ' re W n'));
    }

    #[TestWith(['overflow:clip visible', 'overflow-y:clip', [10, 17, 150, 37]])]
    #[TestWith(['overflow:visible clip', 'overflow-inline:clip', [17, 10, 143, 44]])]
    #[TestWith(['overflow:clip', 'overflow:clip', [17, 17, 143, 37]])]
    #[TestWith(['overflow:clip', 'overflow:visible', [10, 10, 150, 44]])]
    #[TestWith(['overflow:visible', 'overflow-x:clip!important; overflow:visible', [17, 0, 143, 120]])]
    #[TestWith(['overflow:visible', 'overflow:CLIP;overflow-inline:visible', [0, 17, 160, 37]])]
    #[TestWith(['overflow-block:clip;overflow-y:visible', 'overflow:clip;overflow-block:visible', [17, 0, 143, 120]])]
    public function testAxisCascadeAndNestedClips(string $outer, string $inner, array $expected): void
    {
        $css = 'div {padding:5px;'.$outer.'} p {border:2px solid;'.$inner.'}';
        $pages = $this->pages('<div><p>A</p></div>', $css, self::SHEET);
        self::assertEquals(new Clip(...$expected), $pages[0][4]->clip);
    }

    public function testClipsFollowFragmentsAcrossPages(): void
    {
        $rules = '@page {size:120px 66px;margin:10px}@page :left {margin-left:14px;margin-right:6px}';
        $css = 'div {overflow:clip;border:2px solid}';
        $pages = $this->pages('<div>A<br>B<br>C<br>D</div>', $css, $rules);
        self::assertCount(2, $pages);
        foreach ([3, 4] as $index) {
            self::assertEquals(new Clip(12, 12, 108, 52), $pages[0][$index]->clip);
            self::assertEquals(new Clip(16, 10, 112, 50), $pages[1][$index]->clip);
        }
    }

    public function testClippingPreservesTextAndTags(): void
    {
        $css = 'span {display:block;overflow:clip}';
        $body = '<p>A<span>B</span>C</p>';
        $pdf = Pdf::html('<style>'.self::SHEET.$css.'</style>'.$body)->output();
        self::assertSame(1, substr_count($pdf, '/MCID 0 >> BDC'));
        self::assertSame(3, substr_count($pdf, "\nBT\n"));
        self::assertSame(3, substr_count($pdf, "\nET\n"));
        self::assertStringContainsString("ET\nq\n7.50 52.50 105.00 15.00 re W n\nBT", $pdf);
        self::assertStringContainsString("ET\nQ\nBT", $pdf);
        $this->assertPdfPages(self::SHEET.$css, $body, ['ABC']);
    }

    #[TestWith(['ol'])]
    #[TestWith(['ul'])]
    public function testListMarkersUseTheirOwnClip(string $list): void
    {
        $body = '<'.$list.'><li><p>A</p></li></'.$list.'>';
        $css = $list.' {overflow:clip} p {overflow:clip;margin-left:5px}';
        [$page] = $this->pages($body, $css, self::SHEET);
        $line = $page[array_key_last($page)];
        self::assertEquals(new Clip(55, 10, 150, 30), $line->clip);
        $marker = $page[0] instanceof Bullet ? $page[0] : $line->markers[0];
        self::assertEquals(new Clip(10, 10, 150, 30), $marker->clip);
        $pdf = Pdf::html('<style>'.self::SHEET.$css.'</style>'.$body)->output();
        self::assertStringContainsString('7.50 67.50 105.00 15.00 re W n', $pdf);
        self::assertStringContainsString('41.25 67.50 71.25 15.00 re W n', $pdf);
    }

    public function testClippingFixture(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/ink-clipping-print.html');
        self::assertIsString($html);
        $this->assertPdfPages('', $html, ['FirstSecondThirdFourth']);
        $pdf = Pdf::html($html)->output();
        self::assertStringNotContainsString('7.50 76.50 36.00 1.50 re f', $pdf);
        self::assertStringContainsString('7.50 51.00 43.20 1.50 re f', $pdf);
        self::assertStringNotContainsString('26.25 37.50 4.50 4.50 re f', $pdf);
        self::assertStringContainsString('26.25 22.50 4.50 4.50 re f', $pdf);
        self::assertSame(1, substr_count($pdf, '0.00 82.50 150.00 15.00 re W n'));
        self::assertSame(1, substr_count($pdf, '7.50 0.00 135.00 105.00 re W n'));
        self::assertSame(1, substr_count($pdf, '37.50 31.50 105.00 15.00 re W n'));
    }

    #[TestWith(['background:yellow'])]
    #[TestWith(['text-decoration:underline wavy navy'])]
    #[TestWith(['text-decoration:overline dotted red'])]
    #[TestWith(['text-decoration:line-through double blue'])]
    public function testClipResetsBeforeTheNextLine(string $style): void
    {
        $body = '<div style="overflow:clip"><span style="'.$style.'">A</span></div><p>B</p>';
        $pdf = Pdf::html('<style>'.self::SHEET.'</style>'.$body)->output();
        $patterned = str_contains($style, 'wavy') || str_contains($style, 'dotted');
        self::assertSame($patterned ? 2 : 1, substr_count($pdf, '7.50 67.50 105.00 15.00 re W n'));
        self::assertStringContainsString("/MCID 1 >> BDC\nBT\n", $pdf);
        self::assertSame(substr_count($pdf, "\nq\n"), substr_count($pdf, "\nQ\n"));
    }

    public function testGeneratedBlockClipping(): void
    {
        $css = 'p::before {display:block;content:"A";overflow:clip}';
        [[$a, $b]] = $this->pages('<p>B</p>', $css, self::SHEET);
        self::assertEquals(new Clip(10, 10, 150, 30), $a->clip);
        self::assertNull($b->clip);
    }

    #[TestWith(['html {overflow:clip}'])]
    #[TestWith(['body {overflow-x:visible}'])]
    #[TestWith(['span {overflow-inline:clip}'])]
    #[TestWith(['p {overflow:clip visible clip}'])]
    #[TestWith(['p {overflow:scroll}'])]
    #[TestWith(['p {overflow-block:hidden}'])]
    #[TestWith(['p {overflow-y:clip visible}'])]
    #[TestWith(['@page {overflow:clip}'])]
    public function testOnlySupportedValuesAndTargetsAreAccepted(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>A</span></p>');
    }

    #[TestWith(['height:19px'])]
    #[TestWith(['max-height:19px'])]
    #[TestWith(['width:100%;padding:2px'])]
    #[TestWith(['white-space:nowrap;width:20px'])]
    public function testClippingDoesNotRelaxLayoutLimits(string $style): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<div style="overflow:clip;'.$style.'">Total 42</div>');
    }
}
