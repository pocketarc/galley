<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Layout\Outline;
use PocketArc\Galley\Pdf;

final class BlockOutlineTest extends PaginationTestCase
{
    private const string SHEET = '@page {size:160px 120px;margin:10px}';

    public function testTheBlockOffsetUsesTheFirstPrintableWidth(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-ui/parsing/outline-offset-valid.html');
        self::assertIsString($html);
        self::assertSame(1, preg_match('/"outline-offset", "(calc\([^)]+\))"/', $html, $match));
        $rules = '@page {size:420px 160px;margin:10px}@page:first {size:220px 160px}';
        $css = 'div {outline:calc(1vw + 2px) solid;outline-offset:'.$match[1].'}div + div {break-before:page}';
        $pages = $this->pages('<div>A</div><div>B</div>', $css, $rules);
        self::assertCount(2, $pages);
        foreach ([200, 400] as $index => $width) {
            self::assertEquals(new Outline(10, 10, $width, 20, '000000', 4, 56, 'solid'), $pages[$index][0]);
        }
    }

    public function testInsetMatchesTheNegativeWidthsFromWebPlatformTests(): void
    {
        $base = __DIR__.'/../proof/wpt/css/css-ui/outline-offset-inset-001';
        $test = file_get_contents($base.'.html');
        $ref = file_get_contents($base.'-ref.html');
        self::assertIsString($test);
        self::assertIsString($ref);
        $test = str_replace('display: inline-block', 'display: block', $test);
        $ref = str_replace('display: inline-block', 'display: block', $ref);
        $pages = $this->pages($test, '', '@page {margin:0}');
        self::assertSame([-3, -8, -12], array_column($pages[0], 'offsetPx'));
        self::assertSame(Pdf::html($ref)->output(), Pdf::html($test)->output());
    }

    public function testCalculatedOutlinesDoNotChangePageBreaks(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/calculated-outlines-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertSame([
            [['Paper', 30, 61], ['Labels', 30, 91]],
            [['Cards', 30, 61], ['Ink', 30, 91]],
        ], $this->lines($pages));
        $this->assertPdfPages('', $html, ['PaperLabelsOrders', 'CardsInkOrders']);
        foreach ($pages as [$outline]) {
            self::assertEquals(new Outline(20, 40, 180, 60, '000080', 6, -6, 'double'), $outline);
        }
    }

    public function testOutlineFramesTheBorderBox(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/block-outlines-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertSame([[['Invoice', 38, 52], ['Total 42', 30, 100]]], $this->lines($pages));
        self::assertEquals(new Outline(30, 30, 160, 36, '000080', 2, 4, 'solid'), $pages[0][0]);
        self::assertEquals(new Outline(30, 86, 160, 20, '008000', 6, 0, 'double'), $pages[0][6]);
    }

    #[TestWith(['outline:solid+.25em;outline-offset:inset', '112233', 4, -4, 'solid'])]
    #[TestWith(['outline:calc(2px +/**/ 2px)solid rgb(0/**/0/**/128);outline-offset:inset', '000080', 4, -4, 'solid'])]
    #[TestWith(['outline-offset:inset;outline:calc(1em / 4) solid', '112233', 4, -4, 'solid'])]
    #[TestWith(['outline:calc(1em - 12px)double rgb(0 128 0);outline-offset:calc(2px - 1rem)', '008000', 4, -14, 'double'])]
    #[TestWith(['outline-width:calc(1lh / 4)!important;outline:2px solid;outline-offset:INSET', '112233', 5, -5, 'solid'])]
    #[TestWith(['outline:solid;outline-width:calc(1em / 3);outline-width:2px', '112233', 2, 0, 'solid'])]
    #[TestWith(['outline:solid', '112233', 3, 0, 'solid'])]
    #[TestWith(['outline-width:thick;outline-style:double;outline-color:red', 'ff0000', 5, 0, 'double'])]
    #[TestWith(['outline:red 2px solid;outline-offset:3px;outline:double', '112233', 3, 3, 'double'])]
    #[TestWith(['outline-style:solid!important;outline:thin green none', '008000', 1, 0, 'solid'])]
    #[TestWith(['outline:thick solid navy;outline-offset:4px;outline-offset:unset', '000080', 5, 0, 'solid'])]
    #[TestWith(['outline:solid 2px red;outline-color:initial;outline-width:unset', '112233', 3, 0, 'solid'])]
    public function testOutlineLonghandsAndShorthand(string $style, string $color, int $width, int $offset, string $kind): void
    {
        [[$outline]] = $this->pages('<p>A</p>', 'p {'.$style.';color:#123}', self::SHEET);
        self::assertEquals(new Outline(10, 10, 140, 20, $color, $width, $offset, $kind), $outline);
    }

    public function testOutlineOffsetsUseTheBlockFontAndFirstSheet(): void
    {
        $css = 'p {font-size:20px;line-height:24px;outline:solid .1em;outline-offset:-.25lh}'
            .'div {break-before:page;outline:solid 2vw;outline-offset:5vh}';
        $rules = '@page {size:220px 120px;margin:10px}@page:first {size:120px 100px}';
        $pages = $this->pages('<p>A</p><div>B</div>', $css, $rules);
        self::assertEquals(new Outline(10, 10, 100, 24, '000000', 2, -6, 'solid'), $pages[0][0]);
        self::assertEquals(new Outline(10, 10, 200, 20, '000000', 2, 4, 'solid'), $pages[1][0]);
    }

    public function testFragmentOutlinesDoNotMoveText(): void
    {
        $rules = '@page {size:120px 60px;margin:10px}@page:left {margin-right:6px;margin-left:14px}';
        $body = '<div>A<br>B<br>C</div>';
        $css = 'div {outline:solid red}';
        $pages = $this->pages($body, $css, $rules);
        self::assertSame($this->lines($this->pages($body, '', $rules)), $this->lines($pages));
        self::assertEquals(new Outline(10, 10, 100, 40, 'ff0000', 3, 0, 'solid'), $pages[0][0]);
        self::assertEquals(new Outline(14, 10, 100, 20, 'ff0000', 3, 0, 'solid'), $pages[1][0]);
        $this->assertPdfPages($rules.$css, $body, ['AB', 'C']);
    }

    public function testClippingAppliesOnlyToDescendantOutlines(): void
    {
        $css = 'div {overflow:clip;outline:2px solid navy}p {outline:solid red}';
        $body = '<div><p>A</p></div>';
        [[$outer, $inner]] = $this->pages($body, $css, self::SHEET);
        self::assertNull($outer->clip);
        self::assertEquals(new Clip(10, 10, 150, 30), $inner->clip);
        $doc = static fn (string $extra) => Pdf::html('<style>'.self::SHEET.$css.$extra.'</style>'.$body)->output();
        self::assertSame($doc('p {outline:none}'), $doc(''));
        self::assertStringContainsString('6.000 82.500 108.000 1.500 re f', $doc(''));
        self::assertStringContainsString('6.750 82.500 106.500 0.750 re f', $doc('div {overflow-clip-margin:1px}'));
    }

    public function testOutlinePaintOrder(): void
    {
        $css = 'div {outline:solid blue}p {outline:solid green;outline-offset:-2px}@page {outline:1px solid red}';
        $pdf = Pdf::html('<style>'.self::SHEET.$css.'</style><div><p>A</p></div>B')->output();
        self::assertMatchesRegularExpression('/<42> Tj.*0\.000000 0\.000000 1\.000000 rg.*'
            .'0\.000000 0\.501961 0\.000000 rg.*1\.000000 0\.000000 0\.000000 rg/s', $pdf);
    }

    #[TestWith(['outline:solid calc(2px - 1em);outline-offset:inset'])]
    #[TestWith(['outline:double calc(1em - 16px)'])]
    #[TestWith(['outline:-0px solid'])]
    #[TestWith(['outline:solid;outline-width:-0.0em'])]
    #[TestWith(['outline:0 solid'])]
    #[TestWith(['outline:transparent double'])]
    #[TestWith(['outline:solid;outline-style:none'])]
    #[TestWith(['outline:solid green;outline:initial'])]
    #[TestWith(['outline-width:2px;outline-color:red'])]
    #[TestWith(['outline-offset:5px'])]
    #[TestWith(['outline-width:calc(19200px + 1px);outline:none;outline-offset:calc(1em / 3);outline-offset:inset'])]
    public function testBlocksWithoutVisibleOutlinesKeepTheSamePdf(string $style): void
    {
        $body = '<div></div><p>A</p>';
        self::assertSame(Pdf::html($body)->output(), Pdf::html('<style>div {outline:solid}p {'.$style.'}</style>'.$body)->output());
    }

    public function testGeneratedBlocksUseTheirOwnColor(): void
    {
        $css = 'p::before {display:block;content:"A";color:green;outline:solid}';
        $pages = $this->pages('<p>B</p>', $css, self::SHEET);
        self::assertEquals(new Outline(10, 10, 140, 20, '008000', 3, 0, 'solid'), $pages[0][0]);
        self::assertCount(3, $pages[0]);
    }

    public function testRootAndBodyOutlines(): void
    {
        $css = 'html {outline:solid 2px red;padding:4px}body {outline:double green 3px}';
        [[$root, $body]] = $this->pages('A', $css, self::SHEET);
        self::assertEquals(new Outline(10, 10, 140, 28, 'ff0000', 2, 0, 'solid'), $root);
        self::assertEquals(new Outline(14, 14, 132, 20, '008000', 3, 0, 'double'), $body);
    }

    public function testNegativeOffsetsStopAtTheCenter(): void
    {
        $css = 'p {width:40px;outline:solid 2px navy;outline-offset:-100px}';
        $pdf = Pdf::html('<style>'.self::SHEET.$css.'</style><p>A</p>')->output();
        self::assertStringContainsString('21.000 73.500 3.000 3.000 re f', $pdf);
        self::assertSame(1, substr_count($pdf, ' re f'));
    }

    public function testThickInsetOutlineExtendsAboveAndBelowAShortBox(): void
    {
        $css = 'div {width:40px;height:10px;outline:8px solid navy;outline-offset:inset}';
        $html = '<style>'.self::SHEET.$css.'</style><div></div>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(Pdf::html(str_replace('inset', '-8px', $html))->output(), $pdf);
        self::assertStringContainsString('7.500 72.750 30.000 12.000 re f', $pdf);
        self::assertSame(1, substr_count($pdf, ' re f'));
    }

    public function testOutlinedBlocksKeepTheirMargins(): void
    {
        $css = 'p {margin:8px 0 12px}';
        $body = '<div><p>A</p><p>B</p></div>C';
        $plain = $this->pages($body, $css, self::SHEET);
        $outlined = $this->pages($body, $css.'div, p {outline:double 6px;outline-offset:10px}', self::SHEET);
        self::assertSame($this->lines($plain), $this->lines($outlined));
    }

    #[TestWith(['span {outline:solid}'])]
    #[TestWith(['p {outline-style:hidden}'])]
    #[TestWith(['html {outline:1px dashed}'])]
    #[TestWith(['body {outline:1% solid}'])]
    #[TestWith(['p {outline:solid calc(2px +/**/1px)}'])]
    #[TestWith(['p {outline:solid calc(2px + 1px) 3px}'])]
    #[TestWith(['p {outline-offset:calc(0 + 2px)}'])]
    #[TestWith(['p {outline-width:calc(19200px + 1px)}', 'calculated length must be between'])]
    #[TestWith(['p {outline:solid;outline-width:calc(1px / 2);outline-width:2px}', 'whole number of pixels'])]
    #[TestWith(['p {outline-offset:calc(1em / 3)}', 'whole number of pixels'])]
    #[TestWith(['p {outline:none calc(1em / 3)}', 'whole number of pixels'])]
    #[TestWith(['p {outline:solid 0;outline-offset:calc(1em / 3)}', 'whole number of pixels'])]
    #[TestWith(['p {outline:solid calc(2px - 1em);outline-offset:calc(1em / 3)}', 'whole number of pixels'])]
    #[TestWith(['p {outline:solid;outline-offset:calc(1em / 3)}', 'whole number of pixels'])]
    #[TestWith(['p {outline:solid calc(19200px + 1px)}', 'calculated length must be between'])]
    #[TestWith(['p {outline:solid;outline-offset:calc(-19200px - 1px)}', 'calculated length must be between'])]
    #[TestWith(['p {outline:solid -1px}'])]
    #[TestWith(['p {outline:solid -0%}'])]
    #[TestWith(['p {outline:solid ++2px}'])]
    #[TestWith(['p {outline-width:-1px}'])]
    #[TestWith(['p {outline:solid;outline-offset:1.5px}', 'whole number of pixels'])]
    #[TestWith(['p {outline:solid #0004}'])]
    #[TestWith(['p {outline:solid double}'])]
    #[TestWith(['p {outline-top:solid}'])]
    public function testUnsupportedBlockOutlines(string $css, ?string $message = null): void
    {
        $this->expectException(InvalidArgumentException::class);
        if ($message !== null) {
            $this->expectExceptionMessage($message);
        }
        Pdf::html('<style>'.$css.'</style><p><span>A</span></p>');
    }
}
